<?php

namespace Routes\Internal;

use Psr\Http\Message\ResponseInterface;
use Routes\Problem;
use Slim\Http\ServerRequest as Request;
use Slim\Http\Response;
use Tarot\Config\Env;
use Tarot\Repository\UserRepository;
use Tarot\Service\AuthService;
use Tarot\Service\PasswordPolicy;
use Tarot\Service\TurnstileService;
use Tarot\Utility\RateLimiter;
use Tarot\Utility\Input;
use Tarot\Utility\Session;
use OpenApi\Spec as OAS;

/**
 * Public account endpoints: register, activate, forgotten password, login,
 * logout, and "me". A session is signed in by $_SESSION['user_id'].
 */
class UserController extends AbstractController
{
    // Registration: max 5 per IP per hour (spam/abuse guard).
    private const int REGISTER_MAX    = 5;
    private const int REGISTER_WINDOW = 3600;

    // Login: max 10 failed attempts per IP per 15 minutes.
    private const int LOGIN_MAX    = 10;
    private const int LOGIN_WINDOW = 900;

    // And 50 per account per hour, from every address together: more than one
    // address gets through on its own (40), so no single visitor can keep an
    // account's owner out. Passkeys, Google and a reset link aren't held up.
    private const int LOGIN_ACCOUNT_MAX    = 50;
    private const int LOGIN_ACCOUNT_WINDOW = 3600;

    // Forgot-password requests: max 5 per IP per hour (anti email-bombing).
    private const int FORGOT_MAX    = 5;
    private const int FORGOT_WINDOW = 3600;

    public function __construct(
        private readonly AuthService $auth,
        private readonly UserRepository $users,
        private readonly TurnstileService $turnstile,
    ) {}

    #[OAS\Operation\Post(
        path: '/auth/register',
        summary: 'Create an account (inactive until email activation). Rate-limited: 5/IP/hour.',
        description: 'An email that already has an account gets the same 201 and message as a new one (no account enumeration): nothing is created or changed, and that address is emailed a new activation link if the account was never activated, or else a notice that someone tried to sign up with it. A display name that is taken is still refused (names are public), the account\'s own included, with the email sent all the same. The password is chosen when the emailed link is opened (POST /auth/activate), so nobody can set one on an address that isn\'t theirs.',
        tags: ['Authentication'],
        requestBody: new OAS\RequestBody(
            required: true,
            content: new OAS\MediaType\Json(
                required: ['email', 'display_name'],
                properties: [
                    new OAS\Property(property: 'email', schema: new OAS\Schema(type: 'string', format: 'email')),
                    new OAS\Property(property: 'display_name', schema: new OAS\Schema(type: 'string', maxLength: 30, minLength: 3)),
                ]
            )
        ),
        responses: [
            new OAS\Response(
                response: 201,
                description: 'Account created (or, for an email that already has one, answered as if it had been)',
                content: new OAS\MediaType\Json(
                    required: ['success', 'message'],
                    properties: [
                        new OAS\Property(property: 'success', schema: new OAS\Schema(type: 'boolean')),
                        new OAS\Property(property: 'message', schema: new OAS\Schema(description: 'What to do next, to show the user.', type: 'string')),
                        new OAS\Property(property: 'activation_link', schema: new OAS\Schema(description: 'The link that activates the account. Sent only outside production, only for an account not active yet, and only when the activation email could not be sent.', type: 'string')),
                    ]
                )
            ),
            new OAS\Response(response: 409, description: 'The display name is taken'),
            new OAS\Response(response: 422, description: 'Validation failure: each field the rules refuse is listed in `errors`'),
            new OAS\Response(response: 429, description: 'Rate limit exceeded: 5 sign-ups/IP/hour'),
        ]
    )]
    public function register(Request $request, Response $response): Response|ResponseInterface
    {
        $limiter = new RateLimiter('user_register', self::REGISTER_MAX, self::REGISTER_WINDOW);
        $ip      = $this->clientIp($request);

        // Every sign-up counts, refused ones too.
        if (!$limiter->take($ip)) {
            return Problem::tooManyRequests($response, 'Too many sign-up attempts. Please try again later.', $limiter->retryAfter($ip));
        }

        $params      = $this->parsedBody($request);
        $email       = Input::string($params['email'] ?? null, 'body.email');
        $displayName = Input::string($params['display_name'] ?? null, 'body.display_name');

        $result = $this->auth->register($email, $displayName);

        if (!$result['ok']) {
            $errors = $result['errors'] ?? [];
            // Each message is a sentence, so together they say everything that's wrong.
            $detail = $errors === [] ? 'Registration failed.' : implode(' ', $errors);

            return match ($result['reason'] ?? null) {
                'taken' => Problem::respond($response, 409, $detail),
                default => Problem::respond($response, 422, $detail, self::bodyLocations($errors)),
            };
        }

        $payload = [
            'success' => true,
            'message' => 'Account created. Check your email for a link to choose your password and finish signing up.',
        ];

        // In non-production, when no SMTP is configured the email can't be sent,
        // so surface the activation link directly to keep dev/testing usable. (An
        // email whose account is active has no link to show.)
        if (!Env::isProduction() && isset($result['activation_link']) && !($result['emailed'] ?? false)) {
            $payload['activation_link'] = $result['activation_link'];
            $payload['message'] .= ' (Email is not configured in this environment — use the activation link below.)';
        }

        return $response->withJson($payload, 201);
    }

    #[OAS\Operation\Post(
        path: '/auth/activate',
        summary: 'Activate an account from the emailed token, setting its password',
        description: 'The password is chosen here, by whoever has the inbox. A password that is refused leaves the link working.',
        tags: ['Authentication'],
        requestBody: new OAS\RequestBody(
            required: true,
            content: new OAS\MediaType\Json(
                required: ['token', 'password'],
                properties: [
                    new OAS\Property(property: 'token', schema: new OAS\Schema(type: 'string')),
                    new OAS\Property(property: 'password', schema: new OAS\Schema(type: 'string', format: 'password', maxLength: PasswordPolicy::MAX_LENGTH, minLength: PasswordPolicy::MIN_LENGTH)),
                ]
            )
        ),
        responses: [
            new OAS\Response(
                response: 200,
                description: 'Account activated, by this request or (the link opened twice) an earlier one, whose password stays; the message says which',
                content: new OAS\MediaType\Json(
                    required: ['success', 'message'],
                    properties: [
                        new OAS\Property(property: 'success', schema: new OAS\Schema(type: 'boolean')),
                        new OAS\Property(property: 'message', schema: new OAS\Schema(description: 'A confirmation to show the user.', type: 'string')),
                    ]
                )
            ),
            new OAS\Response(response: 422, description: 'Invalid/expired token, or a used one whose account is not active (body.token); or a password too weak (body.password, the token is then not consumed)'),
        ]
    )]
    public function activate(Request $request, Response $response): Response|ResponseInterface
    {
        $params   = $this->parsedBody($request);
        $token    = Input::string($params['token'] ?? null, 'body.token');
        $password = Input::string($params['password'] ?? null, 'body.password');

        $result = $this->auth->activate($token, $password);

        return match ($result['status']) {
            'activated' => $response->withJson([
                'success' => true,
                'message' => 'Your account is now active. You can log in.',
            ]),
            'already_active' => $response->withJson([
                'success' => true,
                'message' => 'Your account is already active, with the password you chose before. If you have forgotten it, use Forgot Password.',
            ]),
            'weak' => Problem::invalid($response, 'body.password', $result['error'] ?? 'Password is too weak.'),
            'invalid' => Problem::invalid($response, 'body.token', 'This activation link is invalid or has expired.'),
        };
    }

    #[OAS\Operation\Post(
        path: '/auth/forgot-password',
        summary: 'Begin a password reset (the same answer whether or not the account exists). Rate-limited: 5/IP/hour.',
        tags: ['Authentication'],
        requestBody: new OAS\RequestBody(
            required: true,
            content: new OAS\MediaType\Json(required: ['email'], properties: [new OAS\Property(property: 'email', schema: new OAS\Schema(type: 'string', format: 'email'))])
        ),
        responses: [
            new OAS\Response(
                response: 200,
                description: 'Identical response whether or not the account exists',
                content: new OAS\MediaType\Json(
                    required: ['success', 'message'],
                    properties: [
                        new OAS\Property(property: 'success', schema: new OAS\Schema(type: 'boolean')),
                        new OAS\Property(property: 'message', schema: new OAS\Schema(description: 'The same wording either way, to show the user.', type: 'string')),
                        new OAS\Property(property: 'reset_link', schema: new OAS\Schema(description: 'The password-reset link. Sent only outside production, only for an account that exists, and only when the email could not be sent.', type: 'string')),
                    ]
                )
            ),
            new OAS\Response(response: 422, description: 'Not an email address'),
            new OAS\Response(response: 429, description: 'Rate limit exceeded: 5 requests/IP/hour'),
        ]
    )]
    public function forgotPassword(Request $request, Response $response): Response|ResponseInterface
    {
        $limiter = new RateLimiter('user_forgot', self::FORGOT_MAX, self::FORGOT_WINDOW);
        $ip      = $this->clientIp($request);

        if (!$limiter->take($ip)) {
            return Problem::tooManyRequests($response, 'Too many requests. Please try again later.', $limiter->retryAfter($ip));
        }

        $params = $this->parsedBody($request);
        $email  = trim(Input::string($params['email'] ?? null, 'body.email'));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return Problem::invalid($response, 'body.email', 'Please enter a valid email address.');
        }

        $result = $this->auth->requestPasswordReset($email);

        // Identical response whether or not the account exists (no enumeration).
        $payload = [
            'success' => true,
            'message' => 'If an account exists for that email, a password-reset link has been sent.',
        ];

        // Dev convenience only: surface the link when the account exists but no
        // SMTP is configured, so resets are testable without email.
        if (
            !Env::isProduction()
            && $result['exists']
            && !($result['emailed'] ?? false)
        ) {
            $payload['reset_link'] = $result['reset_link'] ?? null;
        }

        return $response->withJson($payload);
    }

    #[OAS\Operation\Post(
        path: '/auth/reset-password',
        summary: 'Complete a password reset',
        description: "Sets the new password, turns password login back on if it was off, marks the account active, and ends every session of the account, so whoever knew the old password is signed out everywhere. Every linked plugin's token is revoked too: link the plugin again afterwards. With `remove_other_sign_ins` the account's passkeys and linked Google account are removed as well, leaving the new password as the only way in.",
        tags: ['Authentication'],
        requestBody: new OAS\RequestBody(
            required: true,
            content: new OAS\MediaType\Json(
                required: ['token', 'password'],
                properties: [
                    new OAS\Property(property: 'token', schema: new OAS\Schema(type: 'string')),
                    new OAS\Property(property: 'password', schema: new OAS\Schema(type: 'string', format: 'password', maxLength: PasswordPolicy::MAX_LENGTH, minLength: PasswordPolicy::MIN_LENGTH)),
                    new OAS\Property(property: 'remove_other_sign_ins', schema: new OAS\Schema(description: 'Also remove every passkey and unlink Google, for an owner who thinks someone else got into the account.', type: 'boolean', default: false, nullable: true)),
                ]
            )
        ),
        responses: [
            new OAS\Response(
                response: 200,
                description: 'Password updated; account marked active; its sessions ended',
                content: new OAS\MediaType\Json(
                    required: ['success', 'message'],
                    properties: [
                        new OAS\Property(property: 'success', schema: new OAS\Schema(type: 'boolean')),
                        new OAS\Property(property: 'message', schema: new OAS\Schema(description: 'A confirmation to show the user.', type: 'string')),
                    ]
                )
            ),
            new OAS\Response(response: 422, description: 'Invalid/expired token, or a new password too weak (the token is then not consumed)'),
        ]
    )]
    public function resetPassword(Request $request, Response $response): Response|ResponseInterface
    {
        $params   = $this->parsedBody($request);
        $token    = Input::string($params['token'] ?? null, 'body.token');
        $password = Input::string($params['password'] ?? null, 'body.password');

        $result = $this->auth->resetPassword($token, $password, Input::bool($params['remove_other_sign_ins'] ?? null, 'body.remove_other_sign_ins'));

        if ($result['status'] === 'weak') {
            return Problem::invalid($response, 'body.password', $result['error'] ?? 'Password is too weak.');
        }

        if ($result['status'] !== 'ok') {
            return Problem::invalid($response, 'body.token', 'This reset link is invalid or has expired.');
        }

        return $response->withJson([
            'success' => true,
            'message' => 'Your password has been updated. You can now log in.',
        ]);
    }

    #[OAS\Operation\Post(
        path: '/auth/login',
        summary: 'Password sign-in. Rate-limited: 10 failed attempts/IP/15 min, and 50/account/hour.',
        tags: ['Authentication'],
        requestBody: new OAS\RequestBody(
            required: true,
            content: new OAS\MediaType\Json(
                required: ['email', 'password'],
                properties: [
                    new OAS\Property(property: 'email', schema: new OAS\Schema(type: 'string', format: 'email')),
                    new OAS\Property(property: 'password', schema: new OAS\Schema(type: 'string', format: 'password')),
                    new OAS\Property(property: 'remember_me', schema: new OAS\Schema(type: 'boolean', nullable: true)),
                    new OAS\Property(property: 'turnstile_token', schema: new OAS\Schema(type: 'string', description: 'Required when Turnstile is configured', nullable: true)),
                ]
            )
        ),
        responses: [
            new OAS\Response(
                response: 200,
                description: 'Signed in; sets the session cookie',
                content: new OAS\MediaType\Json(required: ['success', 'user'], properties: [
                    new OAS\Property(property: 'success', schema: new OAS\Schema(type: 'boolean')),
                    new OAS\Property(property: 'user', schema: new OAS\Schema(ref: '#/components/schemas/User')),
                ])
            ),
            new OAS\Response(response: 401, description: 'Invalid credentials (an unknown email, or an account without a password, takes as long to answer as a wrong password)'),
            new OAS\Response(response: 403, description: 'Inactive or password-login disabled'),
            new OAS\Response(response: 422, description: 'Captcha failed'),
            new OAS\Response(response: 429, description: 'Rate limit exceeded: 10 failed attempts/IP/15 minutes, or 50 an hour against one account (whether or not the email has one)'),
        ]
    )]
    public function login(Request $request, Response $response): Response|ResponseInterface
    {
        $perIp = new RateLimiter('user_login', self::LOGIN_MAX, self::LOGIN_WINDOW);
        $ip    = $this->clientIp($request);

        // Counted before the password is checked, and given back only by a sign-in
        // that works. It isn't wiped then: someone guessing at one account could
        // start afresh by signing in to their own.
        if (!$perIp->take($ip)) {
            return Problem::tooManyRequests($response, 'Too many attempts. Please try again later.', $perIp->retryAfter($ip));
        }

        $params     = $this->parsedBody($request);
        $email      = Input::string($params['email'] ?? null, 'body.email');
        $password   = Input::string($params['password'] ?? null, 'body.password');
        $rememberMe = Input::bool($params['remember_me'] ?? null, 'body.remember_me');

        // Bot/abuse guard: when Turnstile is configured, a valid challenge token
        // is required before we even check credentials.
        $token = Input::string($params['turnstile_token'] ?? null, 'body.turnstile_token');
        if ($this->turnstile->isConfigured() && !$this->turnstile->verify($token, $ip)) {
            return Problem::invalid($response, 'body.turnstile_token', 'Captcha verification failed. Please try again.');
        }

        // An email nobody has counts the same, so the limit doesn't say who has
        // an account; hashed, since the counts sit in the server's temp folder.
        $perAccount = new RateLimiter('user_login_account', self::LOGIN_ACCOUNT_MAX, self::LOGIN_ACCOUNT_WINDOW);
        $account    = hash('sha256', strtolower(trim($email)));
        if (!$perAccount->take($account)) {
            return Problem::tooManyRequests($response, 'Too many attempts. Please try again later.', $perAccount->retryAfter($account));
        }

        $result = $this->auth->authenticate($email, $password);

        if ($result['status'] === 'inactive') {
            return Problem::respond($response, 403, 'Your account is not activated yet. Use the activation link we emailed you, or Forgot Password: setting a new password activates it too.');
        }

        if ($result['status'] === 'password_disabled') {
            return Problem::respond($response, 403, 'Password login is disabled for this account. Please sign in with your passkey or Google.');
        }

        if ($result['status'] !== 'ok' || !isset($result['user'])) {
            return Problem::respond($response, 401, 'Invalid email or password.');
        }

        $perIp->giveBack($ip);
        $perAccount->giveBack($account);

        $this->startSessionWithPersistence();
        // Rotate the session ID on privilege change to prevent fixation.
        Session::regenerate(persistent: $rememberMe);
        $_SESSION['user_id'] = $result['user']->user_id;
        Session::confirmIdentity();

        // Extend session cookie lifetime when "Remember Me" is checked.
        if ($rememberMe) {
            $this->persistSession();
        }

        return $response->withJson(['success' => true, 'user' => $result['user']]);
    }

    #[OAS\Operation\Post(
        path: '/auth/logout',
        summary: 'Clear the session',
        tags: ['Authentication'],
        responses: [
            new OAS\Response(
                response: 200,
                description: 'Signed out (also when there was no session)',
                content: new OAS\MediaType\Json(required: ['success'], properties: [new OAS\Property(property: 'success', schema: new OAS\Schema(type: 'boolean'))])
            ),
        ]
    )]
    public function logout(Request $request, Response $response): Response|ResponseInterface
    {
        $this->startSessionWithPersistence();

        Session::clearUser();
        Session::regenerate();

        return $response->withJson(['success' => true]);
    }

    #[OAS\Operation\Get(
        path: '/auth/me',
        summary: 'The current signed-in user',
        tags: ['Authentication'],
        security: [new OAS\Security\Requirement(scheme: 'sessionCookie')],
        responses: [
            new OAS\Response(
                response: 200,
                description: 'The current user',
                content: new OAS\MediaType\Json(required: ['user'], properties: [new OAS\Property(property: 'user', schema: new OAS\Schema(ref: '#/components/schemas/User'))])
            ),
            new OAS\Response(response: 401, description: 'Not authenticated'),
        ]
    )]
    public function me(Request $request, Response $response): Response|ResponseInterface
    {
        $this->startSessionWithPersistence();

        $userId = Session::userId();
        if ($userId === null) {
            return Problem::respond($response, 401, 'Not authenticated');
        }

        $user = $this->users->findById($userId);
        if ($user === null) {
            // Stale session (account removed) — clear it.
            Session::clearUser();
            return Problem::respond($response, 401, 'Not authenticated');
        }

        return $response->withJson(['user' => $user]);
    }

    /**
     * Each field's message, keyed by where the field was sent.
     *
     * @param array<string,string> $errors Keyed by field name.
     * @return array<string,string>
     */
    private static function bodyLocations(array $errors): array
    {
        $located = [];
        foreach ($errors as $field => $message) {
            $located["body.{$field}"] = $message;
        }

        return $located;
    }
}
