<?php

namespace Tarot\Service;

use Random\RandomException;
use Tarot\Database\Transaction;
use Tarot\Repository\PluginAuthCodeRepository;
use Tarot\Repository\PluginTokenRepository;
use Tarot\Structure\PluginToken;
use Tarot\Utility\BearerToken;
use Tarot\Utility\Clock;
use Tarot\Utility\Pkce;

/**
 * The plugin account-linking engine (OAuth-style, PKCE public client).
 *
 * TarotGen.io is its own identity provider, so the flow is:
 *   1. The browser consent step calls {@see createAuthorizationCode()} with the
 *      plugin's PKCE `code_challenge`, and redirects the code back to the plugin's
 *      loopback listener.
 *   2. The plugin calls {@see exchangeCode()} with the code + its `code_verifier`;
 *      on a valid PKCE match we mint a Bearer token (returned once), which works
 *      until it is revoked or goes unused for BearerToken::UNUSED_DAYS days.
 *   3. Every authenticated request resolves via {@see resolveBearer()}.
 *
 * Only hashes are persisted; raw codes/tokens live only in transit. Revocation is
 * immediate (the token row is checked on every request).
 */
class PluginTokenService
{
    /** Human-visible prefix so a leaked token is greppable/identifiable. */
    private const string TOKEN_PREFIX = 'tg_pat_';

    /** Authorization codes are single-use and short-lived. */
    private const int AUTH_CODE_TTL_SECONDS = 300;

    private const string DEFAULT_SCOPE = 'account';

    public function __construct(
        private readonly PluginTokenRepository $tokens,
        private readonly PluginAuthCodeRepository $codes,
        private readonly Transaction $transaction,
    ) {}

    /**
     * Mint a short-lived authorization code for a consenting, logged-in user,
     * bound to the plugin's PKCE challenge. Returns the raw code (shown to the
     * plugin via the loopback redirect).
     *
     * @throws RandomException
     */
    public function createAuthorizationCode(
        int $userId,
        string $codeChallenge,
        string $scope = self::DEFAULT_SCOPE,
    ): string {
        $code = bin2hex(random_bytes(32));
        $this->codes->store(
            $userId,
            $this->hash($code),
            $codeChallenge,
            $scope,
            $this->expiresIn(self::AUTH_CODE_TTL_SECONDS)
        );

        return $code;
    }

    /**
     * Exchange an authorization code + PKCE verifier for a Bearer token. Returns
     * the raw token once, or null on any failure (unknown/expired/used code, or a
     * PKCE mismatch). The code is burned on a successful PKCE match so it can
     * never be replayed.
     *
     * @throws RandomException
     */
    public function exchangeCode(string $code, string $codeVerifier, string $label = 'TarotGen plugin'): ?string
    {
        if ($code === '' || $codeVerifier === '') {
            return null;
        }

        $authCode = $this->codes->findActive($this->hash($code));
        if ($authCode === null) {
            return null;
        }

        if (!Pkce::verifies($codeVerifier, $authCode->code_challenge)) {
            return null;
        }

        // Single-use: only the request that burns the code gets a token for it,
        // and a token that can't be issued leaves the code good for another try.
        return $this->transaction->run(fn(): ?string => $this->codes->markUsed($authCode->id)
            ? $this->issueToken($authCode->user_id, $authCode->scope, $label)
            : null);
    }

    /**
     * Mint and persist a Bearer token for a user. Returns the raw token once.
     *
     * @throws RandomException
     */
    public function issueToken(
        int $userId,
        string $scope = self::DEFAULT_SCOPE,
        string $label = 'TarotGen plugin',
    ): string {
        $token = self::TOKEN_PREFIX . bin2hex(random_bytes(32));
        $this->tokens->store($userId, $this->hash($token), $label, $scope, null);

        return $token;
    }

    /**
     * Resolve an `Authorization: Bearer …` header to a user id, or null when the
     * header is absent/malformed or the token is unknown/revoked/expired. Bumps
     * the token's last-used timestamp on every success, so a plugin in use keeps
     * its link.
     */
    public function resolveBearer(string $authorizationHeader): ?int
    {
        $token = BearerToken::from($authorizationHeader);
        if ($token === null) {
            return null;
        }

        $stored = $this->tokens->findActive($this->hash($token));
        if ($stored === null) {
            return null;
        }

        $this->tokens->touchLastUsed($stored->id);

        return $stored->user_id;
    }

    /**
     * The user an active raw token belongs to, or null. Unlike resolveBearer() it
     * doesn't count as a use: the token just issued reads "never used" until the
     * plugin first sends it.
     */
    public function ownerOf(string $token): ?int
    {
        return $this->tokens->findActive($this->hash($token))?->user_id;
    }

    /**
     * A user's linked plugin tokens (for the "Connected Apps" list).
     *
     * @return list<PluginToken>
     */
    public function listForUser(int $userId): array
    {
        return $this->tokens->listForUser($userId);
    }

    /** Revoke one of a user's tokens. True only when a live token was revoked. */
    public function revoke(int $userId, int $tokenId): bool
    {
        return $this->tokens->revoke($tokenId, $userId);
    }

    /**
     * Unlink every plugin of a user: their tokens stop working, and so does a code
     * handed out but not exchanged yet, which would become a token afterwards.
     */
    public function revokeAllForUser(int $userId): void
    {
        $this->transaction->run(function () use ($userId): void {
            $this->codes->voidForUser($userId);
            $this->tokens->revokeAllForUser($userId);
        });
    }

    private function hash(string $value): string
    {
        return hash('sha256', $value);
    }

    private function expiresIn(int $seconds): string
    {
        return Clock::in($seconds);
    }
}
