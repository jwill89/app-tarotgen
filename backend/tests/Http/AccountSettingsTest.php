<?php

declare(strict_types=1);

namespace Tarot\Tests\Http;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Routes\Internal\AccountController;
use Tarot\Data\DeckData;
use Tarot\Data\DeckSystemData;
use Tarot\Data\SpreadData;
use Tarot\Repository\FavoriteDeckRepository;
use Tarot\Repository\FavoriteSpreadRepository;
use Tarot\Repository\UserRepository;
use Tarot\Repository\UserSpreadRepository;
use Tarot\Service\AccountProtection;
use Tarot\Service\PluginTokenService;
use Tarot\Utility\DbSessionHandler;
use Tarot\Utility\Session;

/**
 * The account itself: renaming it, changing its password (which signs its other
 * sessions out), and deleting it — which takes the user's readings, spreads,
 * favorites and linked plugins with it and signs it out everywhere, but leaves
 * everyone else's data alone.
 */
#[CoversClass(AccountController::class)]
#[CoversClass(AccountProtection::class)]
#[CoversClass(DbSessionHandler::class)]
#[CoversClass(Session::class)]
final class AccountSettingsTest extends HttpTestCase
{
    private const string PASSWORD = 'current passphrase 1';

    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->userId = $this->createUser('reader@example.test')->user_id;
        // Cheap to hash; the account only needs a password it can be asked for.
        $this->service(UserRepository::class)->updatePasswordHash($this->userId, password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
        $this->signInAs($this->userId);
    }

    public function testThePasswordCanBeChanged(): void
    {
        $response = $this->post('/account/change-password', ['current_password' => self::PASSWORD, 'new_password' => 'a brand new passphrase']);

        $changed = $this->assertJsonResponse(200, $response);
        $this->assertDocumented('post', '/account/change-password', 200, $changed);
        $this->assertSame(['success' => true, 'message' => 'Your password has been updated.'], $changed);
        $hash = $this->passwordHash();
        $this->assertTrue(password_verify('a brand new passphrase', $hash));
        $this->assertFalse(password_verify(self::PASSWORD, $hash));
        // The browser that changed it stays signed in.
        $this->assertJsonResponse(200, $this->get('/account/spreads'));
    }

    public function testChangingThePasswordSignsOutEveryOtherSessionButThisOne(): void
    {
        $here = $this->sessionCookie();
        $plugin = $this->service(PluginTokenService::class)->issueToken($this->userId);
        // The same account on another device, and someone else entirely.
        $this->useSessionCookie(null);
        $this->signInAs($this->userId);
        $otherDevice = $this->sessionCookie();
        $this->useSessionCookie(null);
        $this->signInAs($this->createUser('other@example.test')->user_id);
        $someoneElse = $this->sessionCookie();
        $this->useSessionCookie($here);

        $this->assertJsonResponse(200, $this->post('/account/change-password', ['current_password' => self::PASSWORD, 'new_password' => 'a brand new passphrase']));

        // This browser carries on, under a new id.
        $this->assertNotSame($here, $this->sessionCookie());
        $this->assertJsonResponse(200, $this->get('/auth/me'));
        // A copy of its old cookie and the other device are signed out.
        foreach ([$here, $otherDevice] as $cookie) {
            $this->useSessionCookie($cookie);
            $this->assertProblem(401, $this->get('/auth/me'));
        }
        $this->useSessionCookie($someoneElse);
        $this->assertJsonResponse(200, $this->get('/auth/me'));
        // Every linked plugin's token is revoked with the old password.
        $this->useSessionCookie(null);
        $this->assertProblem(401, $this->get('/account/readings', ['Authorization' => "Bearer {$plugin}"]));
        $this->assertSame(
            [],
            $this->rows("SELECT id FROM plugin_tokens WHERE user_id = {$this->userId} AND revoked_at IS NULL"),
        );
    }

    public function testARememberedSessionStaysRememberedThroughThePasswordChange(): void
    {
        $this->post('/auth/logout');
        $this->assertJsonResponse(200, $this->post('/auth/login', ['email' => 'reader@example.test', 'password' => self::PASSWORD, 'remember_me' => true]));

        $response = $this->post('/account/change-password', ['current_password' => self::PASSWORD, 'new_password' => 'a brand new passphrase']);

        $this->assertJsonResponse(200, $response);
        $cookie = $this->sessionCookie();
        $this->assertNotNull($cookie);
        $expires = $this->rows("SELECT expires FROM sessions WHERE id = '" . hash('sha256', $cookie) . "'");
        $this->assertCount(1, $expires);
        $this->assertGreaterThan(time() + Session::REMEMBER_ME_LIFETIME - 60, (int) $expires[0]['expires']);
    }

    public function testAChangeThatLosesToAResetDoesNotUndoIt(): void
    {
        $fresh = password_hash('set by the reset', PASSWORD_BCRYPT, ['cost' => 4]);
        $this->interleave('users', function () use ($fresh): void {
            $this->service(UserRepository::class)->updatePasswordHash($this->userId, $fresh);
        });

        $late = $this->post('/account/change-password', ['current_password' => self::PASSWORD, 'new_password' => 'a brand new passphrase']);

        $this->assertInterleaved();
        $this->assertSame('Your current password is incorrect.', $this->assertProblem(403, $late));
        $this->assertSame($fresh, $this->passwordHash());
    }

    public function testAPasswordChangeOrADeletionThatFailsPartwayChangesNothing(): void
    {
        $before = $this->passwordHash();
        $this->db->exec("CREATE TRIGGER no_ending BEFORE DELETE ON sessions BEGIN SELECT RAISE(ABORT, 'the disk is full'); END");
        $this->db->exec("INSERT INTO sessions (id, expires, user_id) VALUES ('other-device', 9999999999, {$this->userId})");

        $this->assertProblem(500, $this->post('/account/change-password', ['current_password' => self::PASSWORD, 'new_password' => 'a brand new passphrase']));
        $this->assertSame($before, $this->passwordHash());

        $this->assertProblem(500, $this->request('DELETE', '/account', ['password' => self::PASSWORD]));
        $this->assertSame(1, $this->rowCount('users'));
    }

    public function testARequestUnderWayWhenItsSessionEndsDoesNotBringItBack(): void
    {
        // The request writes to its session (the ceremony's challenge) after "sign
        // out of other devices", or a reset, has ended it.
        $this->interleave('sessions', function (): void {
            $this->service(DbSessionHandler::class)->destroyForUser($this->userId);
        });

        $this->assertJsonResponse(200, $this->post('/auth/passkeys/register/options'));

        $this->assertInterleaved();
        $this->assertSame(0, $this->rowCount('sessions'));
        $this->assertProblem(401, $this->get('/auth/me'));
    }

    public function testThePasswordChangeNeedsTheCurrentPassword(): void
    {
        $before = $this->passwordHash();
        $incorrect = 'Your current password is incorrect.';

        // Signed in but not allowed: a wrong current password is a 403.
        $wrong = $this->post('/account/change-password', ['current_password' => 'not it', 'new_password' => 'a brand new passphrase']);
        $this->assertSame($incorrect, $this->assertDocumentedProblem('post', '/account/change-password', 403, $wrong));
        $missing = $this->post('/account/change-password', ['new_password' => 'a brand new passphrase']);
        $this->assertSame($incorrect, $this->assertProblem(403, $missing));

        $this->assertSame($before, $this->passwordHash());
    }

    public function testTheNewPasswordMustMeetThePolicy(): void
    {
        $before = $this->passwordHash();

        $response = $this->post('/account/change-password', ['current_password' => self::PASSWORD, 'new_password' => 'short']);

        $weak = 'Password must be at least 12 characters long. A memorable passphrase works well.';
        $this->assertSame($weak, $this->assertDocumentedProblem('post', '/account/change-password', 422, $response));
        $this->assertSame(['body.new_password' => $weak], $this->problemErrors($response));
        $this->assertSame($before, $this->passwordHash());
    }

    public function testTheDisplayNameCanBeChanged(): void
    {
        $response = $this->request('PATCH', '/account', ['display_name' => '  Moon Reader  ']);
        $updated = $this->assertJsonResponse(200, $response);

        $this->assertDocumented('patch', '/account', 200, $updated);
        $this->assertTrue($updated['success']);
        $this->assertIsArray($updated['user']);
        $this->assertSame('Moon Reader', $updated['user']['display_name']);
        $this->assertSame([['display_name' => 'Moon Reader']], $this->rows("SELECT display_name FROM users WHERE user_id = {$this->userId}"));
    }

    public function testKeepingTheSameNameInADifferentCaseIsAllowed(): void
    {
        $updated = $this->assertJsonResponse(200, $this->request('PATCH', '/account', ['display_name' => 'READER']));

        $this->assertIsArray($updated['user']);
        $this->assertSame('READER', $updated['user']['display_name']);
    }

    public function testAPatchWithoutADisplayNameChangesNothing(): void
    {
        $updated = $this->assertJsonResponse(200, $this->request('PATCH', '/account', []));

        $this->assertIsArray($updated['user']);
        $this->assertSame('reader', $updated['user']['display_name']);
    }

    /**
     * @return iterable<string,array{string,string}>
     */
    public static function refusedDisplayNames(): iterable
    {
        yield 'too short' => ['ab', 'Display name must be between 3 and 30 characters.'];
        yield 'too long' => [str_repeat('a', 31), 'Display name must be between 3 and 30 characters.'];
        yield 'markup' => ['<b>Reader</b>', 'Display name may only contain letters, numbers, spaces, and . _ -'];
    }

    #[DataProvider('refusedDisplayNames')]
    public function testADisplayNameMustBeValid(string $name, string $error): void
    {
        $response = $this->request('PATCH', '/account', ['display_name' => $name]);

        $this->assertSame($error, $this->assertDocumentedProblem('patch', '/account', 422, $response));
        $this->assertSame(['body.display_name' => $error], $this->problemErrors($response));
        $this->assertSame([['display_name' => 'reader']], $this->rows("SELECT display_name FROM users WHERE user_id = {$this->userId}"));
    }

    public function testADisplayNameAnotherAccountHasInAnyCaseIsAConflict(): void
    {
        $this->service(UserRepository::class)->updateDisplayName($this->createUser('other@example.test')->user_id, 'Taken Name');

        $response = $this->request('PATCH', '/account', ['display_name' => 'TAKEN NAME']);

        $this->assertSame('That display name is already taken.', $this->assertDocumentedProblem('patch', '/account', 409, $response));
        $this->assertSame([['display_name' => 'reader']], $this->rows("SELECT display_name FROM users WHERE user_id = {$this->userId}"));
    }

    public function testANameTakenInTheOtherCaseOfAnAccentIsAConflictNotAnError(): void
    {
        // The unique index folds only ASCII case, so these are two names to it, and
        // the second is someone else's.
        $users = $this->service(UserRepository::class);
        $users->updateDisplayName($this->userId, 'élan');
        $users->updateDisplayName($this->createUser('other@example.test')->user_id, 'Élan');

        $this->assertSame(
            'That display name is already taken.',
            $this->assertProblem(409, $this->request('PATCH', '/account', ['display_name' => 'Élan']))
        );
    }

    public function testANameTakenAtTheSameMomentIsAConflictNotAnError(): void
    {
        $other = $this->createUser('other@example.test')->user_id;
        $this->interleave('users', function () use ($other): void {
            $this->service(UserRepository::class)->updateDisplayName($other, 'Moon Reader');
        });

        $this->assertSame(
            'That display name is already taken.',
            $this->assertProblem(409, $this->request('PATCH', '/account', ['display_name' => 'Moon Reader']))
        );
        $this->assertInterleaved();
    }

    public function testDeletingTheAccountTakesItsDataWithIt(): void
    {
        $other = $this->createUser('other@example.test');
        $this->insertReading('mine000001', $this->userId);
        $this->insertReading('theirs0002', $other->user_id);
        $this->insertReading('guest00003', null);
        $spread = $this->service(UserSpreadRepository::class)->create($this->userId, ['name' => 'Mine', 'positions' => [['order' => 1]]]);
        $this->assertNotNull($spread);
        $this->assertJsonResponse(201, $this->post("/account/spreads/{$spread->user_spread_id}/submit"));
        $public = $this->service(SpreadData::class)->store(['name' => 'Three Card', 'positions' => [['order' => 1]]]);
        $this->service(FavoriteSpreadRepository::class)->add($this->userId, 'public', $public->spread_id);
        $this->service(FavoriteSpreadRepository::class)->add($other->user_id, 'public', $public->spread_id);
        $this->service(FavoriteDeckRepository::class)->add($this->userId, $this->deck());
        $tokens = $this->service(PluginTokenService::class);
        $token = $tokens->issueToken($this->userId);
        $tokens->createAuthorizationCode($this->userId, 'challenge');
        $this->assertJsonResponse(201, $this->post('/contacts', ['name' => 'Me', 'email' => 'me@example.test', 'message' => 'Hello']));
        $this->assertSame([['user_id' => $this->userId]], $this->rows('SELECT user_id FROM contacts'));

        $response = $this->request('DELETE', '/account', ['password' => self::PASSWORD]);

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame([], $this->rows("SELECT user_id FROM users WHERE user_id = {$this->userId}"));
        $this->assertSame([['reading_id' => 'guest00003'], ['reading_id' => 'theirs0002']], $this->rows('SELECT reading_id FROM readings ORDER BY reading_id'));
        $this->assertSame(0, $this->rowCount('user_spreads'));
        $this->assertSame([['user_id' => $other->user_id]], $this->rows('SELECT user_id FROM user_favorite_spreads'));
        $this->assertSame(0, $this->rowCount('user_favorite_decks'));
        $this->assertSame(0, $this->rowCount('plugin_tokens'));
        $this->assertSame(0, $this->rowCount('plugin_auth_codes'));
        $this->assertSame(0, $this->rowCount('contacts'));
        // A spread already sent for review stays in the queue, no longer credited.
        $this->assertSame([['name' => 'Mine', 'user_id' => null]], $this->rows('SELECT name, user_id FROM pending_spreads'));

        $this->assertProblem(401, $this->get('/account/readings'));
        $this->assertProblem(401, $this->get('/account/readings', ['Authorization' => "Bearer {$token}"]));
    }

    public function testDeletingTheAccountSignsTheBrowserOut(): void
    {
        $before = $this->sessionCookie();

        $this->assertSame(204, $this->request('DELETE', '/account', ['password' => self::PASSWORD])->getStatusCode());

        $this->assertNotSame($before, $this->sessionCookie());
        $this->assertSame('Not authenticated', $this->assertProblem(401, $this->get('/auth/me')));
    }

    public function testDeletingTheAccountSignsItOutEverywhere(): void
    {
        $here = $this->sessionCookie();
        $this->useSessionCookie(null);
        $this->signInAs($this->userId);
        $otherDevice = $this->sessionCookie();
        $this->useSessionCookie(null);
        $other = $this->createUser('other@example.test');
        $this->signInAs($other->user_id);
        $this->useSessionCookie($here);

        $this->assertSame(204, $this->request('DELETE', '/account', ['password' => self::PASSWORD])->getStatusCode());

        $this->assertSame([], $this->rows("SELECT 1 FROM sessions WHERE user_id = {$this->userId}"));
        $this->useSessionCookie($otherDevice);
        $this->assertProblem(401, $this->get('/auth/me'));
        $this->assertSame([['user_id' => $other->user_id]], $this->rows('SELECT user_id FROM sessions WHERE user_id IS NOT NULL'));
    }

    public function testAProtectedAccountCanChangeItsPasswordButNotDeleteItself(): void
    {
        $this->setEnv('PROTECTED_ADMIN_EMAILS', 'READER@example.test');

        $this->assertSame(
            "This account is protected and can't be deleted.",
            $this->assertProblem(403, $this->request('DELETE', '/account', ['password' => self::PASSWORD]))
        );
        $this->assertSame(1, $this->rowCount('users'));

        $this->assertJsonResponse(200, $this->post('/account/change-password', ['current_password' => self::PASSWORD, 'new_password' => 'a brand new passphrase']));
        $this->assertTrue(password_verify('a brand new passphrase', $this->passwordHash()));
    }

    public function testConfirmingWhoYouAreTakesThePasswordOrARecentSignIn(): void
    {
        $this->assertSame(204, $this->post('/account/confirm-identity')->getStatusCode(), 'signed in a moment ago');

        $this->signInAs($this->userId, justNow: false);
        $this->assertSame("Confirm it's you to go on.", $this->assertDocumentedProblem('post', '/account/confirm-identity', 403, $this->post('/account/confirm-identity')));
        $this->assertSame('Password is incorrect.', $this->assertProblem(403, $this->post('/account/confirm-identity', ['password' => 'not it'])));
        $this->assertProblem(403, $this->post('/account/confirm-identity'));

        $this->assertSame(204, $this->post('/account/confirm-identity', ['password' => self::PASSWORD])->getStatusCode());
        $this->assertSame(204, $this->post('/account/confirm-identity')->getStatusCode(), 'good for ten minutes');
    }

    public function testAPasswordThatNoLongerSignsInDoesNotConfirmEither(): void
    {
        $this->service(UserRepository::class)->setPasswordLoginDisabled($this->userId, true);
        $this->signInAs($this->userId, justNow: false);

        $this->assertSame(
            'Password login is off for this account. Sign in again with your passkey or Google instead.',
            $this->assertProblem(403, $this->post('/account/confirm-identity', ['password' => self::PASSWORD]))
        );
        $this->assertProblem(403, $this->post('/account/confirm-identity'));
    }

    public function testACopiedSessionGetsOnlyAFewGuessesAtThePassword(): void
    {
        // Counted together: each asks for the same password.
        for ($i = 0; $i < 4; $i++) {
            $this->assertProblem(403, $this->post('/account/confirm-identity', ['password' => "guess {$i}"]));
            $this->assertProblem(403, $this->post('/account/change-password', ['current_password' => "guess {$i}", 'new_password' => 'a brand new passphrase']));
        }
        $this->assertProblem(403, $this->request('DELETE', '/account', ['password' => 'guess 4']));
        $this->assertProblem(403, $this->request('DELETE', '/account', ['password' => 'guess 5']));

        $tooMany = 'Too many attempts. Please try again later.';
        $this->assertSame($tooMany, $this->assertDocumentedProblem('post', '/account/confirm-identity', 429, $this->post('/account/confirm-identity', ['password' => self::PASSWORD])));
        $this->assertSame($tooMany, $this->assertDocumentedProblem('post', '/account/change-password', 429, $this->post('/account/change-password', ['current_password' => self::PASSWORD, 'new_password' => 'a brand new passphrase'])));
        $this->assertSame($tooMany, $this->assertDocumentedProblem('delete', '/account', 429, $this->request('DELETE', '/account', ['password' => self::PASSWORD])));
        $this->assertSame(1, $this->rowCount('users'));
    }

    public function testDeletingTheAccountNeedsItsPassword(): void
    {
        $incorrect = 'Password is incorrect.';
        $this->insertReading('mine000001', $this->userId);

        $this->assertSame($incorrect, $this->assertProblem(403, $this->request('DELETE', '/account', ['password' => 'not it'])));
        $this->assertSame($incorrect, $this->assertProblem(403, $this->request('DELETE', '/account')));

        $this->assertSame(1, $this->rowCount('users'));
        $this->assertSame(1, $this->rowCount('readings'));
        $this->assertJsonResponse(200, $this->get('/account/readings'));
    }

    private function passwordHash(): string
    {
        $hash = $this->service(UserRepository::class)->getPasswordHash($this->userId);
        $this->assertNotNull($hash);
        return $hash;
    }

    private function insertReading(string $id, ?int $userId): void
    {
        $this->db->prepare('INSERT INTO readings (reading_id, reading_info, user_id) VALUES (?, ?, ?)')
            ->execute([$id, '{"deck_id":1,"draw":[]}', $userId]);
    }

    private function deck(): int
    {
        $system = $this->service(DeckSystemData::class)->store(['name' => 'Rider-Waite-Smith', 'short_name' => 'RWS']);
        $this->assertNotNull($system);
        $deck = $this->service(DeckData::class)->store(['name' => 'Test Deck', 'deck_system_id' => $system->deck_system_id]);
        $this->assertNotNull($deck);
        return $deck->deck_id;
    }
}
