<?php

declare(strict_types=1);

namespace Tarot\Tests\Unit\Service;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tarot\Data\PluginAuthCodeData;
use Tarot\Data\PluginTokenData;
use Tarot\Database\Transaction;
use Tarot\Repository\PluginAuthCodeRepository;
use Tarot\Repository\PluginTokenRepository;
use Tarot\Service\PluginTokenService;
use Tarot\Utility\Clock;

/**
 * Exercises the plugin account-linking engine against an in-memory SQLite DB:
 * the PKCE authorization-code → token exchange, Bearer resolution, single-use +
 * expiry semantics, and revocation.
 */
#[CoversClass(PluginTokenService::class)]
#[CoversClass(PluginTokenData::class)]
#[CoversClass(PluginAuthCodeData::class)]
final class PluginTokenServiceTest extends TestCase
{
    private PDO $pdo;
    private PluginTokenService $service;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $this->pdo->exec(
            "CREATE TABLE plugin_tokens (
                id           INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id      INTEGER NOT NULL,
                token_hash   TEXT    NOT NULL UNIQUE,
                label        TEXT    NOT NULL DEFAULT 'TarotGen plugin',
                scope        TEXT    NOT NULL DEFAULT 'account',
                created_at   TEXT    NOT NULL,
                last_used_at TEXT    DEFAULT NULL,
                expires_at   TEXT    DEFAULT NULL,
                revoked_at   TEXT    DEFAULT NULL
            )"
        );
        $this->pdo->exec(
            "CREATE TABLE plugin_auth_codes (
                id             INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id        INTEGER NOT NULL,
                code_hash      TEXT    NOT NULL UNIQUE,
                code_challenge TEXT    NOT NULL,
                scope          TEXT    NOT NULL DEFAULT 'account',
                created_at     TEXT    NOT NULL,
                expires_at     TEXT    NOT NULL,
                used_at        TEXT    DEFAULT NULL
            )"
        );

        $this->service = new PluginTokenService(
            new PluginTokenRepository(new PluginTokenData($this->pdo)),
            new PluginAuthCodeRepository(new PluginAuthCodeData($this->pdo)),
            new Transaction($this->pdo),
        );
    }

    /** S256 challenge for a verifier, matching RFC 7636. */
    private function challengeFor(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    public function testFullPkceFlowIssuesAndResolvesToken(): void
    {
        $verifier = 'verifier-' . str_repeat('a', 43);
        $code = $this->service->createAuthorizationCode(7, $this->challengeFor($verifier));

        $token = $this->service->exchangeCode($code, $verifier);

        $this->assertNotNull($token);
        $this->assertStringStartsWith('tg_pat_', $token);
        $this->assertSame(7, $this->service->resolveBearer('Bearer ' . $token));
    }

    public function testExchangeFailsWithWrongVerifier(): void
    {
        $code = $this->service->createAuthorizationCode(1, $this->challengeFor('the-real-verifier'));

        $this->assertNull($this->service->exchangeCode($code, 'a-different-verifier'));
    }

    public function testAuthorizationCodeIsSingleUse(): void
    {
        $verifier = 'single-use-verifier';
        $code = $this->service->createAuthorizationCode(1, $this->challengeFor($verifier));

        $this->assertNotNull($this->service->exchangeCode($code, $verifier));
        // Second exchange of the same code must fail (code was burned).
        $this->assertNull($this->service->exchangeCode($code, $verifier));
    }

    public function testExpiredAuthorizationCodeIsRejected(): void
    {
        // Insert a code that expired in the past, then try to exchange it.
        $verifier = 'expired-verifier';
        $code = 'expired-code-value';
        $this->pdo->prepare(
            "INSERT INTO plugin_auth_codes (user_id, code_hash, code_challenge, scope, created_at, expires_at)
             VALUES (1, :hash, :challenge, 'account', :now, :past)"
        )->execute([
            ':hash'      => hash('sha256', $code),
            ':challenge' => $this->challengeFor($verifier),
            // In the code's own clock (UTC) — date() would follow PHP's zone.
            ':now'       => Clock::in(-600),
            ':past'      => Clock::in(-60),
        ]);

        $this->assertNull($this->service->exchangeCode($code, $verifier));
    }

    public function testResolveBearerRejectsUnknownToken(): void
    {
        $this->assertNull($this->service->resolveBearer('Bearer tg_pat_deadbeef'));
    }

    public function testResolveBearerRejectsMalformedHeaders(): void
    {
        $this->assertNull($this->service->resolveBearer(''));
        $this->assertNull($this->service->resolveBearer('Basic abc123'));
        $this->assertNull($this->service->resolveBearer('Bearer'));
    }

    public function testRevokeInvalidatesToken(): void
    {
        $verifier = 'revoke-verifier';
        $code = $this->service->createAuthorizationCode(42, $this->challengeFor($verifier));
        $token = $this->service->exchangeCode($code, $verifier);
        $this->assertNotNull($token);

        $tokens = $this->service->listForUser(42);
        $this->assertCount(1, $tokens);
        $this->assertNull($tokens[0]->revoked_at);

        $this->assertTrue($this->service->revoke(42, $tokens[0]->id));
        $this->assertNull($this->service->resolveBearer('Bearer ' . $token));

        // A second revoke is a no-op (already revoked).
        $this->assertFalse($this->service->revoke(42, $tokens[0]->id));
    }

    public function testATokenUnusedFor180DaysStopsWorkingAndTheListSaysItEnded(): void
    {
        $token = $this->service->issueToken(42);
        $header = "Bearer {$token}";

        // A day short of it, whether it was last used then or never since it was made.
        foreach (["last_used_at = '" . Clock::in(-179 * 86400) . "', created_at = '" . Clock::in(-900 * 86400) . "'",
            "last_used_at = NULL, created_at = '" . Clock::in(-179 * 86400) . "'"] as $times) {
            $this->pdo->exec("UPDATE plugin_tokens SET {$times}");
            $this->assertGreaterThan(Clock::now(), $this->service->listForUser(42)[0]->expires_at);
            $this->assertSame(42, $this->service->resolveBearer($header));
            // That use starts the 180 days again.
            $this->assertGreaterThan(Clock::in(179 * 86400), $this->service->listForUser(42)[0]->expires_at);
        }

        foreach (["last_used_at = '" . Clock::in(-181 * 86400) . "'",
            "last_used_at = NULL, created_at = '" . Clock::in(-181 * 86400) . "'"] as $times) {
            $this->pdo->exec("UPDATE plugin_tokens SET {$times}");
            $this->assertNull($this->service->resolveBearer($header));
            $this->assertNull($this->service->ownerOf($token));
            $listed = $this->service->listForUser(42)[0];
            $this->assertLessThan(Clock::now(), $listed->expires_at);
            $this->assertNull($listed->revoked_at);
        }
        // Trying an ended token isn't a use: it stays ended.
        $this->assertNull($this->service->listForUser(42)[0]->last_used_at);
    }

    public function testATokensOwnExpiryStillEndsItSooner(): void
    {
        $token = $this->service->issueToken(42);
        $this->pdo->exec("UPDATE plugin_tokens SET expires_at = '" . Clock::in(60) . "'");
        $this->assertSame(42, $this->service->resolveBearer("Bearer {$token}"));

        $past = Clock::in(-60);
        $this->pdo->exec("UPDATE plugin_tokens SET expires_at = '{$past}'");
        $this->assertNull($this->service->resolveBearer("Bearer {$token}"));
        $this->assertSame($past, $this->service->listForUser(42)[0]->expires_at);
    }

    public function testRevokeIsScopedToTheOwningUser(): void
    {
        $verifier = 'owner-verifier';
        $code = $this->service->createAuthorizationCode(1, $this->challengeFor($verifier));
        $token = $this->service->exchangeCode($code, $verifier);
        $this->assertNotNull($token);
        $tokenId = $this->service->listForUser(1)[0]->id;

        // A different user cannot revoke it, and it keeps working.
        $this->assertFalse($this->service->revoke(999, $tokenId));
        $this->assertSame(1, $this->service->resolveBearer('Bearer ' . $token));
    }

    public function testListReturnsOnlyTheUsersTokens(): void
    {
        $this->service->issueToken(1);
        $this->service->issueToken(1);
        $this->service->issueToken(2);

        $this->assertCount(2, $this->service->listForUser(1));
        $this->assertCount(1, $this->service->listForUser(2));
    }
}
