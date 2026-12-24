<?php

namespace Routes\Internal;

use Psr\Http\Message\ResponseInterface;
use Routes\Problem;
use Slim\Http\ServerRequest as Request;
use Slim\Http\Response;
use Tarot\Exception\ApiException;
use Tarot\Repository\UserRepository;
use Tarot\Service\GoogleAccounts;
use Tarot\Service\GoogleOAuthService;
use Tarot\Service\SignInMethods;
use Tarot\Structure\User;
use Tarot\Utility\Session;
use OpenApi\Spec as OAS;

/**
 * Google OAuth2 endpoints:
 *  - GET  /auth/google          → Redirect user to Google consent screen
 *  - GET  /auth/google/callback → Handle OAuth callback (login / register / link)
 *  - POST /auth/google/unlink   → Unlink Google from account (requires session)
 *
 * The flow uses session state to determine the intent (login, register, or link):
 *   $_SESSION['google_oauth_intent']  — 'login' | 'register' | 'link'
 *   $_SESSION['google_oauth_state']   — CSRF token
 *   $_SESSION['google_oauth_return']  — the page of ours to go back to once signed in
 */
class GoogleAuthController extends AbstractController
{
    /**
     * A page of this site to go back to: a path (with its query) in the characters
     * a URL is written in. Starting with `//` or `/\`, a browser would read it as
     * another site's address.
     */
    private const string RETURN_PATH = '~^/(?![/\\\\])[\x21-\x7E]{0,2000}$~D';

    public function __construct(
        private readonly GoogleOAuthService $google,
        private readonly GoogleAccounts $accounts,
        private readonly UserRepository $users,
        private readonly SignInMethods $signInMethods,
    ) {}

    #[OAS\Operation\Get(
        path: '/auth/google',
        summary: "Redirect to Google's consent screen",
        tags: ['Authentication'],
        parameters: [
            new OAS\Parameter(
                name: 'intent',
                in: 'query',
                required: false,
                description: '`login`, `register` or `link`. Anything else counts as `login`.',
                schema: new OAS\Schema(type: 'string')
            ),
            new OAS\Parameter(
                name: 'redirect',
                description: 'For `login` and `register`: the page of this site to go to once signed in, as a path starting with one `/`, of at most 2,000 characters after it. Anything else counts as the home page.',
                in: 'query',
                required: false,
                schema: new OAS\Schema(type: 'string')
            ),
        ],
        responses: [
            new OAS\Response(
                response: 302,
                description: "To Google's consent screen; or, when the flow can't start (Google OAuth isn't configured, or linking without a session), back to the page the intent came from (/login, /register or /account/settings) with the reason in `oauth_error` and, signing in or up, the same `redirect`",
                headers: [new OAS\Header(header: 'Location', description: 'Where the browser goes next.', schema: new OAS\Schema(type: 'string'))]
            ),
        ]
    )]
    /**
     * Initiate the OAuth flow. Accepts an optional ?intent query param
     * ('login', 'register', or 'link') so the callback knows what to do, and a
     * ?redirect to come back to, which waits in the session rather than going
     * through Google. The browser navigates here, so a flow that can't start sends
     * it back to the page it came from with the reason, as the callback does.
     */
    public function redirect(Request $request, Response $response): Response|ResponseInterface
    {
        $query  = $request->getQueryParams();
        $intent = $query['intent'] ?? 'login';
        if (!in_array($intent, ['login', 'register', 'link'], true)) {
            $intent = 'login';
        }
        // Linking starts and ends at the account settings.
        $returnTo = $intent === 'link' ? '/' : self::returnPath($query['redirect'] ?? null);

        if (!$this->google->isConfigured()) {
            $from = match ($intent) {
                'register' => '/register',
                'link'     => '/account/settings',
                default    => '/login',
            };

            return $this->redirectToFrontend($response, $from, 'Google OAuth is not configured.', returnTo: $returnTo);
        }

        $this->startSession();

        // For 'link', the user must already be logged in.
        if ($intent === 'link' && Session::userId() === null) {
            return $this->redirectToFrontend($response, '/login', 'You must be logged in to link a Google account.');
        }
        // It becomes a way into the account, so a session isn't enough (Session::isIdentityConfirmed).
        if ($intent === 'link' && !Session::isIdentityConfirmed()) {
            return $this->redirectToFrontend($response, '/account/settings', "Confirm it's you first, then link your Google account.");
        }

        $state = bin2hex(random_bytes(16));
        $_SESSION['google_oauth_state']  = $state;
        $_SESSION['google_oauth_intent'] = $intent;
        $_SESSION['google_oauth_return'] = $returnTo;

        $url = $this->google->buildAuthUrl($state);

        return $response->withRedirect($url, 302);
    }

    #[OAS\Operation\Get(
        path: '/auth/google/callback',
        summary: 'OAuth callback — redirects back into the SPA on success/failure',
        tags: ['Authentication'],
        parameters: [
            new OAS\Parameter(name: 'code', in: 'query', required: false, schema: new OAS\Schema(type: 'string')),
            new OAS\Parameter(name: 'state', in: 'query', required: false, schema: new OAS\Schema(type: 'string')),
        ],
        responses: [
            new OAS\Response(
                response: 302,
                description: 'Into the SPA: on success, the `redirect` the flow started with (the home page without one) or (linking) /account/settings with `oauth_success`; on any failure, /login, /register or /account/settings with the reason in `oauth_error` and the same `redirect`',
                headers: [new OAS\Header(header: 'Location', description: 'Where the browser goes next.', schema: new OAS\Schema(type: 'string'))]
            ),
        ]
    )]
    /**
     * Handle the OAuth callback from Google.
     */
    public function callback(Request $request, Response $response): Response|ResponseInterface
    {
        $this->startSession();

        $params = $request->getQueryParams();
        $code   = self::text($params['code'] ?? null);
        $state  = self::text($params['state'] ?? null);

        // What the flow started with, good for one callback: the CSRF state, what
        // it was for, and where it goes on to.
        $expectedState = $_SESSION['google_oauth_state'] ?? '';
        $intent        = $_SESSION['google_oauth_intent'] ?? 'login';
        $returnTo      = self::returnPath($_SESSION['google_oauth_return'] ?? null);
        unset($_SESSION['google_oauth_state'], $_SESSION['google_oauth_intent'], $_SESSION['google_oauth_return']);

        $refuse = fn(string $error, string $path = '/login'): Response|ResponseInterface
            => $this->redirectToFrontend($response, $path, $error, returnTo: $returnTo);

        if ($state === '' || !hash_equals($expectedState, $state)) {
            return $refuse('Invalid OAuth state. Please try again.');
        }

        if ($code === '') {
            // User canceled or Google returned an error.
            return $refuse(self::text($params['error'] ?? 'OAuth was canceled.'));
        }

        // Exchange code for access token.
        $tokens = $this->google->exchangeCode($code);
        if ($tokens === null) {
            return $refuse('Failed to authenticate with Google.');
        }

        // Fetch user info.
        $info = $this->google->fetchUserInfo($tokens['access_token']);
        if ($info === null) {
            return $refuse('Could not retrieve your Google profile.');
        }

        $googleId = $info['sub'];
        $email    = strtolower(trim($info['email']));
        $name     = trim($info['name']);

        // The link flow binds by Google `sub` to the already-authenticated
        // session user and never trusts the email. Login/register, however, match
        // or create an account *by email* — so we must reject an unverified
        // Google email, which would otherwise allow account takeover/squatting.
        $emailVerified = filter_var($info['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($intent !== 'link' && !$emailVerified) {
            return $refuse(
                'Your Google email address is not verified. Please verify it with Google and try again.',
                $intent === 'register' ? '/register' : '/login'
            );
        }

        try {
            return match ($intent) {
                'link'     => $this->handleLink($response, $googleId),
                'register' => $this->enter($response, $this->accounts->signUp($googleId, $email, $name), $returnTo),
                default    => $this->enter($response, $this->accounts->signIn($googleId, $email, $name), $returnTo),
            };
        } catch (ApiException $e) {
            return $refuse($e->getMessage(), match ($intent) {
                'link'     => '/account/settings',
                'register' => '/register',
                default    => '/login',
            });
        }
    }

    #[OAS\Operation\Post(
        path: '/auth/google/unlink',
        summary: 'Unlink Google from the current account',
        description: 'Only while the account can still sign in another way: a password (set, with password login on) or a passkey.',
        tags: ['Authentication'],
        security: [new OAS\Security\Requirement(scheme: 'sessionCookie')],
        responses: [
            new OAS\Response(
                response: 200,
                description: 'Unlinked',
                content: new OAS\MediaType\Json(required: ['success', 'user'], properties: [
                    new OAS\Property(property: 'success', schema: new OAS\Schema(type: 'boolean')),
                    new OAS\Property(property: 'user', schema: new OAS\Schema(ref: '#/components/schemas/User')),
                ])
            ),
            new OAS\Response(response: 401, description: 'Not authenticated'),
            new OAS\Response(response: 409, description: 'Google is the last way to sign in; the message says what to set up first'),
        ]
    )]
    /**
     * Unlink Google from the currently logged-in account.
     */
    public function unlink(Request $request, Response $response): Response|ResponseInterface
    {
        $userId = $this->authUserId($request);

        $refusal = $this->signInMethods->unlinkGoogle($userId);
        if ($refusal !== null) {
            return Problem::respond($response, 409, $refusal);
        }

        return $response->withJson(['success' => true, 'user' => $this->users->findById($userId)]);
    }

    // ── Private handlers ──────────────────────────────────────────

    /** Sign the browser in as the account Google's answer opens, and go where it was headed. */
    private function enter(Response $response, User $user, string $returnTo): Response|ResponseInterface
    {
        Session::regenerate(persistent: true);
        $_SESSION['user_id'] = $user->user_id;
        Session::confirmIdentity();

        // Signing in through Google implies strong intent: always persist the session.
        $this->persistSession();

        return $response->withRedirect($returnTo, 302);
    }

    /** @throws ApiException When Google's account or this one is linked elsewhere. */
    private function handleLink(Response $response, string $googleId): Response|ResponseInterface
    {
        $userId = (int) ($_SESSION['user_id'] ?? 0);
        if ($userId < 1) {
            return $this->redirectToFrontend($response, '/login', 'Session expired. Please log in and try again.');
        }

        $this->accounts->link($userId, $googleId);

        return $this->redirectToFrontend($response, '/account/settings', null, 'Google account linked successfully!');
    }

    // ── Helpers ───────────────────────────────────────────────────

    /** $value when it is a page of this site (RETURN_PATH), else the home page. */
    private static function returnPath(mixed $value): string
    {
        return is_string($value) && preg_match(self::RETURN_PATH, $value) === 1 ? $value : '/';
    }

    /** A query value, '' when it isn't text: a page the browser went to redirects whatever it was sent. */
    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private function startSession(): void
    {
        Session::start();
    }

    /**
     * Redirect back to the frontend SPA with an optional error/success message
     * passed as a query parameter, and with the page to go to after signing in,
     * which /login and /register carry on to the next try.
     */
    private function redirectToFrontend(
        Response $response,
        string $path,
        ?string $error = null,
        ?string $success = null,
        string $returnTo = '/',
    ): Response|ResponseInterface {
        $query = [];
        if ($error !== null) {
            $query['oauth_error'] = $error;
        }
        if ($success !== null) {
            $query['oauth_success'] = $success;
        }
        if ($returnTo !== '/') {
            $query['redirect'] = $returnTo;
        }

        $url = $path;
        if ($query !== []) {
            $url .= '?' . http_build_query($query);
        }

        return $response->withRedirect($url, 302);
    }
}
