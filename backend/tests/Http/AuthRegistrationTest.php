<?php

declare(strict_types=1);

namespace Tarot\Tests\Http;

use ArrayObject;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Http\Message\ResponseInterface;
use Routes\Internal\UserController;
use Tarot\Service\AuthService;
use Tarot\Service\Mailer;
use Tarot\Data\UserData;
use Tarot\Utility\AfterResponse;

/**
 * Sign-up's refusals, what a new account starts as, and an email that already
 * has an account (answered like a new one). SignInFlowTest covers a sign-up
 * that goes through and an exact duplicate.
 */
#[CoversClass(UserController::class)]
#[CoversClass(AuthService::class)]
#[CoversClass(Mailer::class)]
#[CoversClass(UserData::class)]
#[CoversClass(AfterResponse::class)]
final class AuthRegistrationTest extends HttpTestCase
{
    private const string NAME_TAKEN = 'That display name is already taken.'
        . ' If you chose it in an earlier sign-up with this email, check your inbox for a link.';

    public function testEveryProblemWithTheFormIsReportedAtOnce(): void
    {
        $refused = $this->post('/auth/register', [
            'email' => 'not-an-email', 'display_name' => 'ab',
        ]);

        $errors = [
            'body.email'        => 'Please enter a valid email address.',
            'body.display_name' => 'Display name must be between 3 and 30 characters.',
        ];
        $this->assertSame(implode(' ', $errors), $this->assertDocumentedProblem('post', '/auth/register', 422, $refused));
        $this->assertSame($errors, $this->problemErrors($refused));
        $this->assertSame(0, $this->rowCount('users'));
    }

    public function testAMissingFieldIsAProblemWithTheFormNotAnError(): void
    {
        $refused = $this->post('/auth/register', []);

        $this->assertProblem(422, $refused);
        $this->assertSame(['body.email', 'body.display_name'], array_keys($this->problemErrors($refused)));
    }

    public function testAFieldThatIsNotTextIsAMissingOne(): void
    {
        // PHP would turn a list into the text "Array", a name like any other.
        $refused = $this->post('/auth/register', ['email' => 'reader@example.test', 'display_name' => ['Reader']]);

        $this->assertProblem(422, $refused);
        $this->assertSame(['body.display_name'], array_keys($this->problemErrors($refused)));
        $this->assertSame(0, $this->rowCount('users'));
    }

    public function testADisplayNameIsLettersNumbersSpacesAndDotsDashesUnderscores(): void
    {
        $refused = $this->register('reader@example.test', 'Reader<script>');
        $this->assertSame(
            ['body.display_name' => 'Display name may only contain letters, numbers, spaces, and . _ -'],
            $this->problemErrors($refused)
        );

        // Letters from any alphabet count.
        $this->assertJsonResponse(201, $this->register('zoe@example.test', 'Zoë_the.Reader-2'));
    }

    public function testCaseVariantsOfATakenDisplayNameAreTaken(): void
    {
        $this->assertJsonResponse(201, $this->register('  Reader@Example.TEST ', 'Reader'));
        $this->assertSame([['email' => 'reader@example.test']], $this->rows('SELECT email FROM users'));

        // Names are public, so saying one is taken gives nothing away.
        $this->assertSame(self::NAME_TAKEN, $this->assertDocumentedProblem('post', '/auth/register', 409, $this->register('someone@example.test', 'READER')));
        // The account's own email gets the same answer: anything else would say whose name it is.
        $this->assertSame(self::NAME_TAKEN, $this->assertProblem(409, $this->register('READER@example.test', 'reader')));
        $this->assertSame(1, $this->rowCount('users'));
    }

    public function testATakenEmailIsAnsweredLikeANewAccountAndItsOwnerIsTold(): void
    {
        $this->setEnv('APP_ENV', 'production');
        $notices = $this->recordSignUpEmails();
        $this->assertJsonResponse(201, $this->register('reader@example.test', 'Reader'));
        $this->db->exec('UPDATE users SET is_active = 1');
        $before = $this->rows('SELECT * FROM users');
        $tokens = $this->rowCount('user_tokens');

        $fresh = $this->assertJsonResponse(201, $this->register('newcomer@example.test', 'Newcomer'));
        $taken = $this->assertJsonResponse(201, $this->register('  READER@example.test', 'Someone Else'));

        $this->assertDocumented('post', '/auth/register', 201, $taken);
        $this->assertSame($fresh, $taken);
        $this->assertSame($before, $this->rows("SELECT * FROM users WHERE email = 'reader@example.test'"));
        $this->assertSame([], $this->rows("SELECT 1 FROM users WHERE display_name = 'Someone Else'"));
        $this->assertSame($tokens + 1, $this->rowCount('user_tokens'), "only the newcomer's activation link");
        $this->assertSame(
            ['activation to reader@example.test', 'activation to newcomer@example.test', 'notice to reader@example.test: https://tarotgen.io/login or https://tarotgen.io/forgot-password'],
            $notices->getArrayCopy()
        );
    }

    public function testSigningUpAgainBeforeActivatingIsAnsweredLikeANewAccountAndResendsTheLink(): void
    {
        $this->setEnv('APP_ENV', 'production');
        $emails = $this->recordSignUpEmails();
        $fresh = $this->assertJsonResponse(201, $this->register('reader@example.test', 'Reader'));
        $before = $this->rows('SELECT * FROM users');
        $lost = $this->rows('SELECT token_hash FROM user_tokens');

        $again = $this->assertJsonResponse(201, $this->register('reader@example.test', 'Someone Else'));

        $this->assertSame($fresh, $again);
        $this->assertSame($before, $this->rows('SELECT * FROM users'), 'nothing the second sign-up said is kept');
        $this->assertSame(['activation to reader@example.test', 'activation to reader@example.test'], $emails->getArrayCopy());
        // One live link: the new one.
        $this->assertSame(1, $this->rowCount('user_tokens'));
        $this->assertNotSame($lost, $this->rows('SELECT token_hash FROM user_tokens'));
    }

    public function testTheSameDetailsAgainGetTheEmailThoughTheNameIsTaken(): void
    {
        $emails = $this->recordSignUpEmails();
        $this->assertJsonResponse(201, $this->register('reader@example.test', 'Reader'));

        $this->assertSame(self::NAME_TAKEN, $this->assertProblem(409, $this->register('reader@example.test', 'reader')));
        // Someone else after the same name: the same answer, and no email to anyone.
        $this->assertSame(self::NAME_TAKEN, $this->assertProblem(409, $this->register('someone@example.test', 'Reader')));
        $this->assertSame(['activation to reader@example.test', 'activation to reader@example.test'], $emails->getArrayCopy());

        $this->db->exec('UPDATE users SET is_active = 1');
        $this->assertSame(self::NAME_TAKEN, $this->assertProblem(409, $this->register('reader@example.test', 'Reader')));
        $this->assertStringStartsWith('notice to reader@example.test', $emails[2] ?? '');
    }

    public function testADoubleSubmitMakesOneAccount(): void
    {
        $service = $this->service(AuthService::class);
        $this->interleave('users', function () use ($service): void {
            $this->assertTrue($service->register('reader@example.test', 'Reader')['ok']);
        });
        $this->assertSame(self::NAME_TAKEN, $this->assertProblem(409, $this->register('reader@example.test', 'Reader')));
        $this->assertInterleaved();

        $this->interleave('users', function () use ($service): void {
            $this->assertTrue($service->register('other@example.test', 'Other')['ok']);
        });
        $this->assertJsonResponse(201, $this->register('other@example.test', 'Another'));
        $this->assertInterleaved();

        $this->assertSame([['display_name' => 'Reader'], ['display_name' => 'Other']], $this->rows('SELECT display_name FROM users ORDER BY user_id'));
    }

    public function testASignUpThatFailsPartwayLeavesNoAccount(): void
    {
        $this->db->exec("CREATE TRIGGER no_tokens BEFORE INSERT ON user_tokens BEGIN SELECT RAISE(ABORT, 'the disk is full'); END");

        $this->assertProblem(500, $this->register('reader@example.test', 'Reader'));

        // An account without a link would hold the name and the email for nobody.
        $this->assertSame(0, $this->rowCount('users'));
    }

    public function testOutsideProductionAnActiveAccountsEmailHasNoActivationLinkToShow(): void
    {
        $this->assertJsonResponse(201, $this->register('reader@example.test', 'Reader'));
        $this->db->exec('UPDATE users SET is_active = 1');

        $taken = $this->assertJsonResponse(201, $this->register('reader@example.test', 'Someone Else'));

        $this->assertSame([
            'success' => true,
            'message' => 'Account created. Check your email for a link to choose your password and finish signing up.',
        ], $taken);
    }

    public function testAPasswordSentWithASignUpIsNotTheAccounts(): void
    {
        // Someone signs up with an address that isn't theirs, and keeps a password
        // ready for when its real owner activates the account.
        $planted = 'planted-' . bin2hex(random_bytes(8));
        $registered = $this->assertJsonResponse(201, $this->post('/auth/register', [
            'email' => 'owner@example.test', 'display_name' => 'Owner', 'password' => $planted,
        ]));
        $this->assertSame([['password_hash' => '']], $this->rows('SELECT password_hash FROM users'));

        $this->assertIsString($registered['activation_link']);
        parse_str((string) parse_url($registered['activation_link'], PHP_URL_QUERY), $query);
        $chosen = 'chosen-' . bin2hex(random_bytes(8));
        $this->assertJsonResponse(200, $this->post('/auth/activate', ['token' => $query['token'] ?? '', 'password' => $chosen]));

        $this->assertProblem(401, $this->post('/auth/login', ['email' => 'owner@example.test', 'password' => $planted]));
        $this->assertJsonResponse(200, $this->post('/auth/login', ['email' => 'owner@example.test', 'password' => $chosen]));
    }

    public function testSigningUpLeavesTheAccountInactiveAndSignedOut(): void
    {
        $this->assertJsonResponse(201, $this->register('reader@example.test', 'Reader'));

        $this->assertSame([['is_active' => 0, 'is_admin' => 0]], $this->rows('SELECT is_active, is_admin FROM users'));
        $this->assertProblem(401, $this->get('/auth/me'));
    }

    public function testTheActivationLinkPointsAtTheConfiguredSite(): void
    {
        $this->setEnv('APP_URL', 'https://staging.tarotgen.test/');

        $registered = $this->assertJsonResponse(201, $this->register('reader@example.test', 'Reader'));

        $this->assertDocumented('post', '/auth/register', 201, $registered);
        $this->assertIsString($registered['activation_link']);
        $this->assertStringStartsWith('https://staging.tarotgen.test/activate?token=', $registered['activation_link']);
    }

    public function testProductionNeverPutsTheActivationLinkInTheResponse(): void
    {
        $this->setEnv('APP_ENV', 'production');

        $registered = $this->assertJsonResponse(201, $this->register('reader@example.test', 'Reader'));

        $this->assertDocumented('post', '/auth/register', 201, $registered);
        $this->assertSame([
            'success' => true,
            'message' => 'Account created. Check your email for a link to choose your password and finish signing up.',
        ], $registered);
    }

    public function testOutsideProductionTheLinkIsShownOnlyWhenItCouldNotBeEmailed(): void
    {
        $this->replaceService(Mailer::class, new class extends Mailer {
            #[\Override]
            public function sendActivation(string $toEmail, string $toName, string $activationLink): bool
            {
                return true;
            }
        });

        $registered = $this->assertJsonResponse(201, $this->register('reader@example.test', 'Reader'));

        $this->assertArrayNotHasKey('activation_link', $registered);
    }

    public function testUnderPhpFpmBothSignUpEmailsGoOutOnlyAfterTheAnswer(): void
    {
        $this->createUser('taken@example.test');
        /** @var ArrayObject<int,string> $steps */
        $steps = new ArrayObject();
        $this->replaceService(AfterResponse::class, new AfterResponse(static function () use ($steps): void {
            $steps->append('answered');
        }));
        $this->replaceService(Mailer::class, new class ($steps) extends Mailer {
            /** @param ArrayObject<int,string> $steps */
            public function __construct(private readonly ArrayObject $steps) {}

            #[\Override]
            public function isConfigured(): bool
            {
                return true;
            }

            #[\Override]
            public function sendActivation(string $toEmail, string $toName, string $activationLink): bool
            {
                $this->steps->append("activation to {$toEmail}");
                return true;
            }

            #[\Override]
            public function sendRegistrationAttempt(string $toEmail, string $toName, string $signInLink, string $resetLink): bool
            {
                $this->steps->append("attempt notice to {$toEmail}");
                return true;
            }
        });
        $after = $this->service(AfterResponse::class);

        // A new address and a taken one: the same answer, neither waiting on SMTP.
        $new = $this->assertJsonResponse(201, $this->register('reader@example.test', 'Reader'));
        $this->assertSame([], $steps->getArrayCopy());
        $after->run();
        $taken = $this->assertJsonResponse(201, $this->register('taken@example.test', 'Someone'));
        $this->assertSame(['answered', 'activation to reader@example.test'], $steps->getArrayCopy());
        $after->run();

        $this->assertSame($new, $taken);
        // Sent, as far as anyone can tell: so not shown outside production either.
        $this->assertArrayNotHasKey('activation_link', $new);
        $this->assertSame(
            ['answered', 'activation to reader@example.test', 'answered', 'attempt notice to taken@example.test'],
            $steps->getArrayCopy()
        );
    }

    public function testOneAddressCanSignUpFiveTimesAnHour(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->assertJsonResponse(201, $this->register("reader{$i}@example.test", "Reader {$i}"));
        }

        $this->assertSame(
            'Too many sign-up attempts. Please try again later.',
            $this->assertProblem(429, $this->register('reader6@example.test', 'Reader 6'))
        );
        $this->assertSame(5, $this->rowCount('users'));
    }

    public function testRefusedSignUpsCountTowardsTheLimitToo(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->assertProblem(422, $this->post('/auth/register', ['email' => 'not-an-email']));
        }

        $this->assertProblem(429, $this->register('reader@example.test', 'Reader'));
        $this->assertSame(0, $this->rowCount('users'));
    }

    private function register(string $email, string $displayName): ResponseInterface
    {
        return $this->post('/auth/register', ['email' => $email, 'display_name' => $displayName]);
    }

    /**
     * Stand in for SMTP: each sign-up email "sent" lands in the list returned.
     *
     * @return ArrayObject<int,string>
     */
    private function recordSignUpEmails(): ArrayObject
    {
        /** @var ArrayObject<int,string> $sent */
        $sent = new ArrayObject();
        $this->replaceService(Mailer::class, new class ($sent) extends Mailer {
            /** @param ArrayObject<int,string> $sent */
            public function __construct(private readonly ArrayObject $sent) {}

            #[\Override]
            public function sendActivation(string $toEmail, string $toName, string $activationLink): bool
            {
                $this->sent->append("activation to {$toEmail}");
                return true;
            }

            #[\Override]
            public function sendRegistrationAttempt(string $toEmail, string $toName, string $signInLink, string $resetLink): bool
            {
                $this->sent->append("notice to {$toEmail}: {$signInLink} or {$resetLink}");
                return true;
            }
        });

        return $sent;
    }
}
