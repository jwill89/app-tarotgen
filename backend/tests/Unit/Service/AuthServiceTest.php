<?php

declare(strict_types=1);

namespace Tarot\Tests\Unit\Service;

use ArrayObject;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tarot\Data\PasskeyData;
use Tarot\Data\PluginAuthCodeData;
use Tarot\Data\PluginTokenData;
use Tarot\Data\UserData;
use Tarot\Data\UserTokenData;
use Tarot\Database\Transaction;
use Tarot\Repository\PasskeyRepository;
use Tarot\Repository\PluginAuthCodeRepository;
use Tarot\Repository\PluginTokenRepository;
use Tarot\Repository\UserRepository;
use Tarot\Repository\UserTokenRepository;
use Tarot\Service\AccountProtection;
use Tarot\Service\AuthService;
use Tarot\Service\Mailer;
use Tarot\Service\PluginTokenService;
use Tarot\Service\SignInMethods;
use Tarot\Utility\AfterResponse;
use Tarot\Structure\User;
use Tarot\Utility\DbSessionHandler;

#[CoversClass(AuthService::class)]
#[CoversClass(UserData::class)]
#[CoversClass(UserTokenData::class)]
#[CoversClass(UserRepository::class)]
#[CoversClass(UserTokenRepository::class)]
final class AuthServiceTest extends TestCase
{
    private const string NAME_TAKEN = 'That display name is already taken.'
        . ' If you chose it in an earlier sign-up with this email, check your inbox for a link.';

    private const string PASSWORD = 'correct horse battery staple';

    private PDO $pdo;
    private AuthService $auth;
    private UserRepository $userRepo;
    private PasskeyRepository $passkeys;

    /** @var ArrayObject<int,array{string,string}> Each sign-up attempt notice sent, as [to, sign-in link]. */
    private ArrayObject $attemptNotices;

    private ?string $savedProtected = null;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        // The committed schema, as the app's own database has it.
        $this->pdo->exec((string) file_get_contents(dirname(__DIR__, 3) . '/db/schema.sql'));
        $this->pdo->exec('PRAGMA foreign_keys = ON');

        $this->savedProtected = $_ENV['PROTECTED_ADMIN_EMAILS'] ?? null;
        $_ENV['PROTECTED_ADMIN_EMAILS'] = '';

        $this->attemptNotices = new ArrayObject();
        $mailer = new class ($this->attemptNotices) extends Mailer {
            /** @param ArrayObject<int,array{string,string}> $notices */
            public function __construct(private readonly ArrayObject $notices) {}

            #[\Override]
            public function sendRegistrationAttempt(string $toEmail, string $toName, string $signInLink, string $resetLink): bool
            {
                $this->notices->append([$toEmail, $signInLink]);
                return true;
            }
        };

        $this->userRepo = new UserRepository(new UserData($this->pdo));
        $this->passkeys = new PasskeyRepository(new PasskeyData($this->pdo));
        $tokens = new UserTokenRepository(new UserTokenData($this->pdo));
        $transaction = new Transaction($this->pdo);
        $pluginTokens = new PluginTokenService(
            new PluginTokenRepository(new PluginTokenData($this->pdo)),
            new PluginAuthCodeRepository(new PluginAuthCodeData($this->pdo)),
            $transaction,
        );
        $this->auth = new AuthService($this->userRepo, $tokens, $pluginTokens, $mailer, new DbSessionHandler($this->pdo), new AccountProtection(), new AfterResponse(), $transaction, new SignInMethods($this->userRepo, $this->passkeys, $transaction));
    }

    protected function tearDown(): void
    {
        if ($this->savedProtected === null) {
            unset($_ENV['PROTECTED_ADMIN_EMAILS']);
        } else {
            $_ENV['PROTECTED_ADMIN_EMAILS'] = $this->savedProtected;
        }
    }

    /** A stored session row for $userId (null: signed out). */
    private function addSession(string $id, ?int $userId): void
    {
        $this->pdo->prepare('INSERT INTO sessions (id, data, expires, user_id) VALUES (:id, :data, :exp, :user)')
            ->execute([':id' => hash('sha256', $id), ':data' => '', ':exp' => time() + 3600, ':user' => $userId]);
    }

    /** @return list<int|null> Whose stored sessions remain, oldest first. */
    private function sessionOwners(): array
    {
        $owners = $this->pdo->query('SELECT user_id FROM sessions ORDER BY rowid');
        $this->assertNotFalse($owners);

        return array_values(array_map(static fn(mixed $id): ?int => $id === null ? null : (int) $id, $owners->fetchAll(PDO::FETCH_COLUMN)));
    }

    private function tokenFromLink(string $link): string
    {
        $query = parse_url($link, PHP_URL_QUERY);
        $this->assertIsString($query, "No query string in {$link}");
        parse_str($query, $q);
        $this->assertArrayHasKey('token', $q, "No token in {$link}");
        $this->assertIsString($q['token']);

        return $q['token'];
    }

    /**
     * Register an account the test builds on, failing the test if registration
     * itself doesn't succeed.
     *
     * @return array{user: User, activation_link: string}
     */
    private function registered(string $email, string $displayName): array
    {
        $result = $this->auth->register($email, $displayName);
        $this->assertTrue($result['ok'], implode(' ', $result['errors'] ?? []));
        $this->assertArrayHasKey('user', $result);
        $this->assertArrayHasKey('activation_link', $result);

        return ['user' => $result['user'], 'activation_link' => $result['activation_link']];
    }

    /**
     * Register an account and open its link, as someone with the inbox would.
     *
     * @return array{user: User, activation_link: string}
     */
    private function activated(string $email, string $displayName, string $password = self::PASSWORD): array
    {
        $reg = $this->registered($email, $displayName);
        $this->assertSame('activated', $this->auth->activate($this->tokenFromLink($reg['activation_link']), $password)['status']);

        return ['user' => $this->storedUser($reg['user']->user_id)] + $reg;
    }

    private function storedUser(int $userId): User
    {
        $user = $this->userRepo->findById($userId);
        $this->assertNotNull($user, "No user #{$userId}");

        return $user;
    }

    private function resetLinkFor(string $email): string
    {
        $request = $this->auth->requestPasswordReset($email);
        $this->assertArrayHasKey('reset_link', $request, "No reset link issued for {$email}");

        return $request['reset_link'];
    }

    public function testRegisterCreatesInactiveUserWithActivationLink(): void
    {
        $result = $this->auth->register('Person@Example.com', 'Seeker');

        $this->assertTrue($result['ok']);
        $this->assertArrayHasKey('user', $result);
        $this->assertFalse($result['user']->is_active);
        $this->assertFalse($result['user']->is_admin);
        // Email is normalized to lowercase.
        $this->assertSame('person@example.com', $result['user']->email);
        $this->assertArrayHasKey('activation_link', $result);
        $this->assertStringContainsString('/activate?token=', $result['activation_link']);
    }

    public function testATakenDisplayNameIsRejectedCaseInsensitively(): void
    {
        $this->auth->register('dupe@example.com', 'Mystic');

        $dupeName = $this->auth->register('other@example.com', 'mystic');
        $this->assertSame(['ok' => false, 'reason' => 'taken', 'errors' => ['display_name' => self::NAME_TAKEN]], $dupeName);
        $this->assertCount(1, $this->userRepo->getAll());
    }

    public function testATakenEmailLooksAcceptedCreatesNothingAndTellsItsOwner(): void
    {
        $this->activated('dupe@example.com', 'Mystic');

        $again = $this->auth->register('  DUPE@example.com ', 'Different');

        // ok, with no account or activation link to show for it.
        $this->assertSame(['ok' => true, 'emailed' => true], $again);
        $this->assertCount(1, $this->userRepo->getAll());
        $this->assertSame([['dupe@example.com', 'https://tarotgen.io/login']], $this->attemptNotices->getArrayCopy());
        // The account itself is untouched: its own password is still the one.
        $this->assertSame('ok', $this->auth->authenticate('dupe@example.com', 'correct horse battery staple')['status']);
    }

    public function testSigningUpAgainBeforeActivatingSendsANewLinkAndChangesNothingElse(): void
    {
        $reg = $this->registered('lost@example.com', 'Mystic');

        $again = $this->auth->register('lost@example.com', 'Different');

        $this->assertTrue($again['ok']);
        $this->assertArrayNotHasKey('user', $again, 'no account was made');
        $this->assertSame([], $this->attemptNotices->getArrayCopy(), 'the link is the email they get');
        $this->assertSame('invalid', $this->auth->activate($this->tokenFromLink($reg['activation_link']), self::PASSWORD)['status']);
        $this->assertArrayHasKey('activation_link', $again);
        $this->assertSame('activated', $this->auth->activate($this->tokenFromLink($again['activation_link']), self::PASSWORD)['status']);
        // The first sign-up's name: the second was anybody's.
        $this->assertSame('Mystic', $this->storedUser($reg['user']->user_id)->display_name);
    }

    public function testAWeakPasswordIsRefusedWithoutUsingUpTheLink(): void
    {
        $token = $this->tokenFromLink($this->registered('weak@example.com', 'Weakling')['activation_link']);

        $refused = $this->auth->activate($token, 'short');

        $this->assertSame('weak', $refused['status']);
        $this->assertNotSame('', $refused['error'] ?? '');
        $this->assertSame('activated', $this->auth->activate($token, self::PASSWORD)['status']);
    }

    public function testALinkStillUnusedCannotChangeAPasswordSetSince(): void
    {
        $reg = $this->registered('both@example.com', 'Both');
        $this->assertSame('ok', $this->auth->resetPassword($this->tokenFromLink($this->resetLinkFor('both@example.com')), self::PASSWORD)['status']);

        $this->assertSame('already_active', $this->auth->activate($this->tokenFromLink($reg['activation_link']), 'another long passphrase')['status']);
        $this->assertSame('ok', $this->auth->authenticate('both@example.com', self::PASSWORD)['status']);
    }

    public function testAnAccountAnAdminActivatedByHandStillGetsItsPasswordFromTheLink(): void
    {
        $reg = $this->registered('byhand@example.com', 'ByHand');
        $this->userRepo->activate($reg['user']->user_id);

        $this->assertSame('activated', $this->auth->activate($this->tokenFromLink($reg['activation_link']), self::PASSWORD)['status']);
        $this->assertSame('ok', $this->auth->authenticate('byhand@example.com', self::PASSWORD)['status']);
    }

    public function testLoginFailsBeforeActivationThenSucceedsAfter(): void
    {
        $password = self::PASSWORD;
        $reg = $this->registered('flow@example.com', 'Flowy');

        // Nobody can sign in to it yet: there is no password.
        $this->assertFalse($reg['user']->has_password);
        $this->assertSame('invalid', $this->auth->authenticate('flow@example.com', $password)['status']);
        $this->assertSame('invalid', $this->auth->authenticate('flow@example.com', '')['status']);

        // The emailed link sets one and activates it.
        $this->assertSame('activated', $this->auth->activate($this->tokenFromLink($reg['activation_link']), self::PASSWORD)['status']);

        // Once activated, login works (case-insensitive email), wrong password fails.
        $ok = $this->auth->authenticate('FLOW@example.com', $password);
        $this->assertSame('ok', $ok['status']);
        $this->assertArrayHasKey('user', $ok);
        $this->assertTrue($ok['user']->is_active);

        $this->assertSame('invalid', $this->auth->authenticate('flow@example.com', 'wrong password here')['status']);
    }

    public function testLoginIsBlockedWhenPasswordLoginIsDisabled(): void
    {
        $password = 'correct horse battery staple';
        $reg = $this->activated('nopw@example.com', 'NoPass', $password);

        // Simulate the user disabling password login (passkey-only), as the
        // account settings / passkey flow does.
        $this->pdo->exec(
            'UPDATE users SET password_login_disabled = 1 WHERE user_id = '
            . $reg['user']->user_id
        );

        // Correct credentials are still refused — login must go via passkey/Google.
        $this->assertSame('password_disabled', $this->auth->authenticate('nopw@example.com', $password)['status']);
        // A wrong password is reported as invalid, not as disabled (no enumeration of the toggle).
        $this->assertSame('invalid', $this->auth->authenticate('nopw@example.com', 'wrong password here')['status']);
    }

    public function testTheStandInHashCostsWhatARealOneDoes(): void
    {
        $this->assertFalse(password_needs_rehash(AuthService::standInHash(), AuthService::passwordAlgo()));
    }

    public function testASignInWithNoPasswordToCheckTakesAsLongAsAWrongPassword(): void
    {
        $password = 'correct horse battery staple';
        $this->activated('timed@example.com', 'Timed', $password);
        // An account made through Google has no password.
        $this->userRepo->createFromGoogle('google@example.com', 'Googler', 'google-sub');

        $wrong = $this->fastest(fn(): array => $this->auth->authenticate('timed@example.com', 'wrong password here'));
        $unknown = $this->fastest(fn(): array => $this->auth->authenticate('nobody@example.com', 'wrong password here'));
        $googleOnly = $this->fastest(fn(): array => $this->auth->authenticate('google@example.com', ''));

        // Without the stand-in check these answer in well under a percent of the time.
        $this->assertGreaterThan($wrong * 0.4, $unknown);
        $this->assertGreaterThan($wrong * 0.4, $googleOnly);
    }

    /**
     * The quickest of a few runs of $signIn, in seconds; each must be refused.
     *
     * @param callable(): array{status:string} $signIn
     */
    private function fastest(callable $signIn): float
    {
        $best = PHP_FLOAT_MAX;
        for ($i = 0; $i < 3; $i++) {
            $start = hrtime(true);
            $result = $signIn();
            $best = min($best, (hrtime(true) - $start) / 1e9);
            $this->assertSame('invalid', $result['status']);
        }

        return $best;
    }

    public function testActivationTokenIsSingleUse(): void
    {
        $reg = $this->registered('once@example.com', 'Once');
        $token = $this->tokenFromLink($reg['activation_link']);

        $this->assertSame('activated', $this->auth->activate($token, self::PASSWORD)['status']);
        // Opened again, it changes nothing and says so.
        $this->assertSame('already_active', $this->auth->activate($token, self::PASSWORD)['status']);
        // It answers only for an account it did activate.
        $this->pdo->exec('UPDATE users SET is_active = 0');
        $this->assertSame('invalid', $this->auth->activate($token, self::PASSWORD)['status']);
        $this->assertFalse($this->storedUser($reg['user']->user_id)->is_active);
    }

    public function testUnknownTokenIsRejected(): void
    {
        $this->assertSame('invalid', $this->auth->activate('deadbeef', self::PASSWORD)['status']);
        $this->assertSame('invalid', $this->auth->activate('  ', self::PASSWORD)['status']);
    }

    public function testResendActivationReissuesAWorkingTokenForInactiveUser(): void
    {
        $reg = $this->registered('resend@example.com', 'Resender');
        $userId = $reg['user']->user_id;

        $resent = $this->auth->resendActivation($userId);
        $this->assertTrue($resent['ok']);
        $this->assertArrayHasKey('activation_link', $resent);

        // The original token is invalidated; the freshly issued one activates.
        $this->assertSame('invalid', $this->auth->activate($this->tokenFromLink($reg['activation_link']), self::PASSWORD)['status']);
        $this->assertSame('activated', $this->auth->activate($this->tokenFromLink($resent['activation_link']), self::PASSWORD)['status']);
    }

    public function testResendActivationFailsForActiveOrMissingUser(): void
    {
        $reg = $this->activated('active@example.com', 'Active');

        $this->assertFalse($this->auth->resendActivation($reg['user']->user_id)['ok']);
        $this->assertFalse($this->auth->resendActivation(99999)['ok']);
    }

    public function testPasswordResetFlowChangesThePassword(): void
    {
        $old = 'correct horse battery staple';
        $new = 'a different long passphrase';
        $this->activated('reset@example.com', 'Resetter', $old);

        $req = $this->auth->requestPasswordReset('RESET@example.com'); // case-insensitive
        $this->assertTrue($req['ok']);
        $this->assertTrue($req['exists']);
        $this->assertArrayHasKey('reset_link', $req);
        $this->assertStringContainsString('/reset-password?token=', $req['reset_link']);

        $token = $this->tokenFromLink($req['reset_link']);
        $this->assertSame('ok', $this->auth->resetPassword($token, $new)['status']);

        // New password works; old one no longer does.
        $this->assertSame('ok', $this->auth->authenticate('reset@example.com', $new)['status']);
        $this->assertSame('invalid', $this->auth->authenticate('reset@example.com', $old)['status']);
    }

    public function testAPasswordResetEndsEverySessionOfThatAccount(): void
    {
        $reg = $this->registered('reset-out@example.com', 'ResetOut');
        $other = $this->registered('stays@example.com', 'Stays');
        $this->addSession('laptop', $reg['user']->user_id);
        $this->addSession('phone', $reg['user']->user_id);
        $this->addSession('elsewhere', $other['user']->user_id);
        $this->addSession('signed-out', null);
        $token = $this->tokenFromLink($this->resetLinkFor('reset-out@example.com'));

        $this->assertSame('weak', $this->auth->resetPassword($token, 'short')['status']);
        $this->assertCount(4, $this->sessionOwners(), 'a refused reset ends nothing');

        $this->assertSame('ok', $this->auth->resetPassword($token, 'a different long passphrase')['status']);
        $this->assertSame([$other['user']->user_id, null], $this->sessionOwners());
    }

    public function testAResetLeavesTheOtherWaysToSignInUnlessAskedToRemoveThem(): void
    {
        $id = $this->activated('taken-over@example.com', 'TakenOver')['user']->user_id;
        $other = $this->activated('bystander@example.com', 'Bystander')['user']->user_id;
        foreach ([$id, $other] as $userId) {
            $this->passkeys->create($userId, "credential-{$userId}", 'pem', 'Laptop', 0);
            $this->userRepo->setGoogleId($userId, "google-{$userId}");
        }

        $this->assertSame('ok', $this->auth->resetPassword($this->tokenFromLink($this->resetLinkFor('taken-over@example.com')), 'a different long passphrase')['status']);
        $this->assertTrue($this->storedUser($id)->has_passkeys);
        $this->assertTrue($this->storedUser($id)->google_linked);

        $this->assertSame('ok', $this->auth->resetPassword($this->tokenFromLink($this->resetLinkFor('taken-over@example.com')), 'yet another passphrase', removeOtherSignIns: true)['status']);
        $this->assertFalse($this->storedUser($id)->has_passkeys);
        $this->assertFalse($this->storedUser($id)->google_linked);
        $this->assertTrue($this->storedUser($other)->has_passkeys);
        $this->assertTrue($this->storedUser($other)->google_linked);
    }

    public function testResetTokenIsSingleUse(): void
    {
        $this->activated('once-reset@example.com', 'OnceReset');
        $token = $this->tokenFromLink($this->resetLinkFor('once-reset@example.com'));

        $this->assertSame('ok', $this->auth->resetPassword($token, 'a different long passphrase')['status']);
        $this->assertSame('invalid', $this->auth->resetPassword($token, 'yet another passphrase')['status']);
    }

    public function testWeakNewPasswordIsRejectedWithoutConsumingTheToken(): void
    {
        $this->activated('weakreset@example.com', 'WeakReset');
        $token = $this->tokenFromLink($this->resetLinkFor('weakreset@example.com'));

        // Weak password rejected...
        $this->assertSame('weak', $this->auth->resetPassword($token, 'short')['status']);
        // ...and the same token still works with a strong one.
        $this->assertSame('ok', $this->auth->resetPassword($token, 'a strong enough passphrase')['status']);
    }

    public function testRequestResetForUnknownEmailReportsNoExistenceButStillOk(): void
    {
        $res = $this->auth->requestPasswordReset('nobody@example.com');
        $this->assertTrue($res['ok']);
        $this->assertFalse($res['exists']);
    }

    public function testActivationTokenCannotBeUsedAsResetToken(): void
    {
        $reg = $this->registered('mix@example.com', 'Mixer');
        // The activation token is not valid for a password reset.
        $this->assertSame('invalid', $this->auth->resetPassword($this->tokenFromLink($reg['activation_link']), 'a brand new passphrase')['status']);
    }

    public function testGetAllAndDelete(): void
    {
        $a = $this->registered('one@example.com', 'One');
        $this->auth->register('two@example.com', 'Two');

        $this->assertCount(2, $this->userRepo->getAll());

        $this->assertTrue($this->userRepo->delete($a['user']->user_id));
        $this->assertCount(1, $this->userRepo->getAll());
        $this->assertNull($this->userRepo->findById($a['user']->user_id));
    }

    public function testSetAdminFlag(): void
    {
        $reg = $this->registered('boss@example.com', 'Boss');
        $userId = $reg['user']->user_id;

        $this->assertFalse($this->storedUser($userId)->is_admin);

        $this->userRepo->setAdmin($userId, true);
        $this->assertTrue($this->storedUser($userId)->is_admin);

        $this->userRepo->setAdmin($userId, false);
        $this->assertFalse($this->storedUser($userId)->is_admin);
    }

    public function testChangeDisplayName(): void
    {
        $a = $this->registered('a@example.com', 'Alpha');
        $this->auth->register('b@example.com', 'Bravo');

        // Taken name is rejected (case-insensitive).
        $this->assertFalse($this->auth->changeDisplayName($a['user']->user_id, 'bravo')['ok']);
        // Invalid characters rejected.
        $this->assertFalse($this->auth->changeDisplayName($a['user']->user_id, 'no@good')['ok']);
        // A free name succeeds.
        $this->assertTrue($this->auth->changeDisplayName($a['user']->user_id, 'Alphonse')['ok']);
        $this->assertSame('Alphonse', $this->storedUser($a['user']->user_id)->display_name);
    }

    public function testChangePassword(): void
    {
        $reg = $this->activated('pw@example.com', 'Pwuser');
        $id = $reg['user']->user_id;

        $this->assertFalse($this->auth->changePassword($id, 'wrong-current', 'a new long passphrase')['ok']);
        $this->assertFalse($this->auth->changePassword($id, 'correct horse battery staple', 'short')['ok']);
        $this->assertTrue($this->auth->changePassword($id, 'correct horse battery staple', 'a new long passphrase')['ok']);

        $this->assertSame('ok', $this->auth->authenticate('pw@example.com', 'a new long passphrase')['status']);
    }

    public function testChangingThePasswordEndsTheOtherSessionsButNotTheOneKept(): void
    {
        $reg = $this->activated('pw-out@example.com', 'PwOut');
        $other = $this->registered('stays@example.com', 'Stays');
        $id = $reg['user']->user_id;
        $this->addSession('this-browser', $id);
        $this->addSession('old-laptop', $id);
        $this->addSession('elsewhere', $other['user']->user_id);

        $this->assertFalse($this->auth->changePassword($id, 'wrong-current', 'a new long passphrase', 'this-browser')['ok']);
        $this->assertSame([$id, $id, $other['user']->user_id], $this->sessionOwners(), 'a refused change ends nothing');

        $this->assertTrue($this->auth->changePassword($id, 'correct horse battery staple', 'a new long passphrase', 'this-browser')['ok']);
        $this->assertSame([$id, $other['user']->user_id], $this->sessionOwners());
        $kept = $this->pdo->prepare('SELECT id FROM sessions WHERE user_id = :id');
        $kept->execute([':id' => $id]);
        $this->assertSame([hash('sha256', 'this-browser')], $kept->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testEndingTheOtherSessionsKeepsThisOneAndCountsTheRest(): void
    {
        $reg = $this->registered('out@example.com', 'Outer');
        $other = $this->registered('else@example.com', 'Elsewhere');
        $id = $reg['user']->user_id;
        $this->addSession('this-browser', $id);
        $this->addSession('phone', $id);
        $this->addSession('laptop', $id);
        $this->addSession('theirs', $other['user']->user_id);

        $this->assertSame(2, $this->auth->endOtherSessions($id, 'this-browser'));
        $this->assertSame([$id, $other['user']->user_id], $this->sessionOwners());
        $this->assertSame(0, $this->auth->endOtherSessions($id, 'this-browser'));
    }

    public function testDeleteAccountRequiresCorrectPassword(): void
    {
        $reg = $this->activated('del@example.com', 'Deleter');
        $id = $reg['user']->user_id;

        $this->assertFalse($this->auth->deleteAccount($id, 'nope nope nope')['ok']);
        $this->assertNotNull($this->userRepo->findById($id));

        $this->assertTrue($this->auth->deleteAccount($id, 'correct horse battery staple')['ok']);
        $this->assertNull($this->userRepo->findById($id));
    }

    public function testDeletingAnAccountEndsItsSessions(): void
    {
        $reg = $this->activated('gone@example.com', 'Gone');
        $other = $this->registered('stays@example.com', 'Stays');
        $this->addSession('laptop', $reg['user']->user_id);
        $this->addSession('elsewhere', $other['user']->user_id);

        $this->assertTrue($this->auth->deleteAccount($reg['user']->user_id, 'correct horse battery staple')['ok']);
        $this->assertSame([$other['user']->user_id], $this->sessionOwners());

        $this->auth->removeAccount($other['user']->user_id);
        $this->assertSame([], $this->sessionOwners());
        $this->assertSame([], $this->userRepo->getAll());
    }

    public function testAProtectedAccountCannotDeleteItself(): void
    {
        $reg = $this->registered('owner@example.com', 'Owner');
        $_ENV['PROTECTED_ADMIN_EMAILS'] = 'someone@example.com, OWNER@example.com';

        $this->assertSame(
            ['ok' => false, 'error' => "This account is protected and can't be deleted."],
            $this->auth->deleteAccount($reg['user']->user_id, 'correct horse battery staple')
        );
        $this->assertNotNull($this->userRepo->findById($reg['user']->user_id));
    }
}
