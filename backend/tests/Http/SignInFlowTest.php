<?php

declare(strict_types=1);

namespace Tarot\Tests\Http;

use PHPUnit\Framework\Attributes\CoversClass;
use Routes\Internal\UserController;
use Tarot\Service\AuthService;
use Tarot\Utility\DbSessionHandler;
use Tarot\Utility\Session;

/**
 * The real account lifecycle over HTTP, sessions included: register, activate,
 * sign in, see yourself, sign out. With no SMTP configured outside production,
 * the activation link comes back in the response, as it does in dev.
 */
#[CoversClass(UserController::class)]
#[CoversClass(Session::class)]
#[CoversClass(DbSessionHandler::class)]
final class SignInFlowTest extends HttpTestCase
{
    private const string EMAIL = 'reader@example.test';

    private string $password;

    protected function setUp(): void
    {
        parent::setUp();
        $this->password = 'test-only-' . bin2hex(random_bytes(8));
    }

    public function testRegisterActivateSignInAndOut(): void
    {
        $registered = $this->assertJsonResponse(201, $this->post('/auth/register', [
            'email' => self::EMAIL, 'display_name' => 'Reader',
        ]));
        $this->assertIsString($registered['activation_link']);
        $this->assertProblem(401, $this->signIn($this->password));

        parse_str((string) parse_url($registered['activation_link'], PHP_URL_QUERY), $query);
        $this->assertJsonResponse(200, $this->post('/auth/activate', ['token' => $query['token'] ?? '', 'password' => $this->password]));

        $this->assertSame(
            'Invalid email or password.',
            $this->assertProblem(401, $this->signIn('not-' . $this->password))
        );

        $signedIn = $this->assertJsonResponse(200, $this->signIn($this->password));
        $this->assertTrue($signedIn['success']);
        $this->assertIsArray($signedIn['user']);
        $this->assertSame(self::EMAIL, $signedIn['user']['email']);
        $this->assertArrayNotHasKey('password_hash', $signedIn['user']);

        $me = $this->assertJsonResponse(200, $this->get('/auth/me'));
        $this->assertIsArray($me['user']);
        $this->assertSame('Reader', $me['user']['display_name']);

        $this->assertJsonResponse(200, $this->post('/auth/logout'));
        $this->assertSame('Not authenticated', $this->assertProblem(401, $this->get('/auth/me')));
    }

    public function testSigningInIssuesANewSessionId(): void
    {
        $this->signUpAndActivate();

        // A visitor's session from before signing in, e.g. one an attacker planted.
        $this->assertProblem(401, $this->get('/auth/me'));
        $before = $this->sessionCookie();
        $this->assertNotNull($before);

        $this->assertJsonResponse(200, $this->signIn($this->password));
        $this->assertNotSame($before, $this->sessionCookie());

        // The old id was deleted, not promoted.
        $this->useSessionCookie($before);
        $this->assertProblem(401, $this->get('/auth/me'));
    }

    public function testADuplicateAccountIsRefusedForItsDisplayNameOnly(): void
    {
        $account = ['email' => self::EMAIL, 'display_name' => 'Reader'];
        $this->assertJsonResponse(201, $this->post('/auth/register', $account));

        $again = $this->post('/auth/register', $account);

        // Not that the email has an account: anyone could ask that (AuthRegistrationTest).
        $this->assertStringStartsWith('That display name is already taken.', $this->assertProblem(409, $again));
        $this->assertSame(1, $this->rowCount('users'));
    }

    public function testEachSessionRowRecordsWhoIsSignedIn(): void
    {
        $this->signUpAndActivate();
        $this->assertProblem(401, $this->get('/auth/me'));
        // PHP 8.5 stores a row for a session with nothing in it, and 8.6 doesn't: neither may name a user.
        $this->assertSame([], $this->rows('SELECT user_id FROM sessions WHERE user_id IS NOT NULL'));

        $this->assertJsonResponse(200, $this->signIn($this->password));
        $userId = $this->rows('SELECT user_id FROM users')[0]['user_id'] ?? null;
        $this->assertIsInt($userId);
        $this->assertSame([['user_id' => $userId]], $this->rows('SELECT user_id FROM sessions'));

        // An unchanged session only has its expiry refreshed, and still says whose it is.
        $this->assertJsonResponse(200, $this->get('/auth/me'));
        $this->assertSame([['user_id' => $userId]], $this->rows('SELECT user_id FROM sessions'));

        $this->assertJsonResponse(200, $this->post('/auth/logout'));
        $this->assertSame([], $this->rows('SELECT user_id FROM sessions WHERE user_id IS NOT NULL'));
    }

    private function signUpAndActivate(): void
    {
        $registered = $this->service(AuthService::class)->register(self::EMAIL, 'Reader');
        parse_str((string) parse_url($registered['activation_link'] ?? '', PHP_URL_QUERY), $query);
        $this->assertJsonResponse(200, $this->post('/auth/activate', ['token' => $query['token'] ?? '', 'password' => $this->password]));
        $this->useSessionCookie(null);
    }

    private function signIn(string $password): \Psr\Http\Message\ResponseInterface
    {
        return $this->post('/auth/login', ['email' => self::EMAIL, 'password' => $password]);
    }
}
