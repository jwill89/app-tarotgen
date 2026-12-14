<?php

declare(strict_types=1);

namespace Tarot\Tests\Http;

use PHPUnit\Framework\Attributes\CoversClass;
use Routes\Internal\UserController;
use Tarot\Service\AuthService;

/**
 * The emailed activation link: it works before it expires, for activation only,
 * says so kindly when it is opened a second time, and the database never holds a
 * usable copy of it.
 */
#[CoversClass(UserController::class)]
#[CoversClass(AuthService::class)]
final class ActivationTest extends HttpTestCase
{
    private const string REFUSED = 'This activation link is invalid or has expired.';

    public function testAnActivationLinkActivatesAndOpenedAgainSaysSo(): void
    {
        $token = $this->signUp();

        $activated = $this->assertJsonResponse(200, $this->post('/auth/activate', ['token' => $token]));
        $this->assertDocumented('post', '/auth/activate', 200, $activated);
        $this->assertSame(['success' => true, 'message' => 'Your account is now active. You can log in.'], $activated);
        $this->assertSame([['is_active' => 1]], $this->rows('SELECT is_active FROM users'));

        // Opened again, or first by a mail scanner, and even long after.
        $this->db->exec("UPDATE user_tokens SET expires_at = '2000-01-01T00:00:00Z'");
        $again = $this->assertJsonResponse(200, $this->post('/auth/activate', ['token' => $token]));
        $this->assertDocumented('post', '/auth/activate', 200, $again);
        $this->assertSame(['success' => true, 'message' => 'Your account is already active. You can log in.'], $again);
    }

    public function testTwoTabsOpeningTheLinkAtOnceBothSucceed(): void
    {
        $token = $this->signUp();
        $this->interleave('users', function () use ($token): void {
            $this->assertSame('activated', $this->service(AuthService::class)->activate($token));
        });

        $this->assertSame(
            'Your account is already active. You can log in.',
            $this->assertJsonResponse(200, $this->post('/auth/activate', ['token' => $token]))['message']
        );
        $this->assertInterleaved();
    }

    public function testALinkIsNotUsedUpByAnActivationThatFails(): void
    {
        $token = $this->signUp();
        $this->db->exec("CREATE TRIGGER no_activation BEFORE UPDATE OF is_active ON users BEGIN SELECT RAISE(ABORT, 'the disk is full'); END");
        $this->assertProblem(500, $this->post('/auth/activate', ['token' => $token]));

        $this->db->exec('DROP TRIGGER no_activation');
        $this->assertJsonResponse(200, $this->post('/auth/activate', ['token' => $token]));
        $this->assertSame([['is_active' => 1]], $this->rows('SELECT is_active FROM users'));
    }

    public function testActivatingDoesNotSignYouIn(): void
    {
        $this->assertJsonResponse(200, $this->post('/auth/activate', ['token' => $this->signUp()]));

        $this->assertProblem(401, $this->get('/auth/me'));
    }

    public function testAMissingOrMadeUpTokenIsRefused(): void
    {
        $this->signUp();

        $this->assertSame(self::REFUSED, $this->assertProblem(422, $this->post('/auth/activate')));
        $this->assertSame(self::REFUSED, $this->assertProblem(422, $this->post('/auth/activate', ['token' => '   '])));
        $this->assertSame(self::REFUSED, $this->assertProblem(422, $this->post('/auth/activate', ['token' => str_repeat('ab', 32)])));
        $this->assertSame([['is_active' => 0]], $this->rows('SELECT is_active FROM users'));
    }

    public function testAnExpiredLinkLeavesTheAccountInactive(): void
    {
        $token = $this->signUp();
        $this->db->exec("UPDATE user_tokens SET expires_at = '2000-01-01T00:00:00Z'");

        $this->assertSame(self::REFUSED, $this->assertProblem(422, $this->post('/auth/activate', ['token' => $token])));
        $this->assertSame([['is_active' => 0]], $this->rows('SELECT is_active FROM users'));
    }

    public function testAPasswordResetLinkCannotActivateAnAccount(): void
    {
        $this->signUp();
        $forgot = $this->assertJsonResponse(200, $this->post('/auth/forgot-password', ['email' => 'reader@example.test']));

        $resetToken = $this->tokenFrom($forgot['reset_link'] ?? null);
        $this->assertSame(self::REFUSED, $this->assertProblem(422, $this->post('/auth/activate', ['token' => $resetToken])));
        $this->assertSame([['is_active' => 0]], $this->rows('SELECT is_active FROM users'));
    }

    public function testTheDatabaseHoldsOnlyAHashOfTheToken(): void
    {
        $token = $this->signUp();

        $stored = $this->rows('SELECT type, token_hash FROM user_tokens');

        // A leaked database can't be turned into working activation links.
        $this->assertSame([['type' => 'activation', 'token_hash' => hash('sha256', $token)]], $stored);
    }

    /** Sign up as reader@example.test; returns the token from the activation link. */
    private function signUp(): string
    {
        $registered = $this->assertJsonResponse(201, $this->post('/auth/register', [
            'email' => 'reader@example.test', 'display_name' => 'Reader', 'password' => 'test-only-' . bin2hex(random_bytes(8)),
        ]));

        return $this->tokenFrom($registered['activation_link'] ?? null);
    }

    private function tokenFrom(mixed $link): string
    {
        $this->assertIsString($link);
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
        $this->assertIsString($query['token'] ?? null);
        return $query['token'];
    }
}
