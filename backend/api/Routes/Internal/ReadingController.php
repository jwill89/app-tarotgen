<?php

namespace Routes\Internal;

use Psr\Http\Message\ResponseInterface;
use Routes\Problem;
use Routes\Middleware\AdminAuth;
use Slim\Http\ServerRequest as Request;
use Slim\Http\Response;
use JsonException;
use Tarot\Exception\ApiException;
use Tarot\Repository\ReadingRepository;
use Tarot\Repository\UserRepository;
use Tarot\Service\DrawKeyService;
use Tarot\Service\PluginTokenService;
use Tarot\Service\ReadingService;
use Tarot\Service\SpreadInput;
use Tarot\Service\TurnstileService;
use Tarot\Structure\Reading;
use Tarot\Utility\BearerToken;
use Tarot\Utility\Input;
use Tarot\Utility\RateLimiter;
use Tarot\Utility\Session;
use OpenApi\Spec as OAS;

class ReadingController extends AbstractController
{
    // Public reading endpoints are IP rate-limited (keyed on the real client IP,
    // resolved through Cloudflare) to blunt scripted abuse without hurting humans.
    private const int GENERATE_MAX_PER_WINDOW = 30;   // new readings / IP / window
    private const int READ_MAX_PER_WINDOW     = 120;  // fetches by id / IP / window
    private const int UNLOCK_MAX_PER_WINDOW   = 10;   // password attempts (brute-force guard)
    private const int RATE_WINDOW_SECONDS     = 60;

    // Wrong passwords for one reading, wherever they come from, so that many
    // addresses together get no more guesses than this: 4,320 a day. While they are
    // used up the right password is refused too, so the window is short, and one
    // address gets only a third of them: a single visitor guessing shuts out
    // nobody but themselves.
    private const int WRONG_PASSWORDS_PER_READING = 15;
    private const int WRONG_PASSWORDS_PER_ADDRESS = 5;
    private const int WRONG_PASSWORDS_WINDOW      = 300;

    // Readings made with an unlinked plugin's draw key (when Turnstile guards
    // drawing): per key, a person's pace in a minute and a busy evening's worth
    // in a day, so a key lifted from an install can't feed a bot; per IP, the 30
    // a minute New Draw allows, counted across both routes (POST /readings has no
    // IP limit of its own).
    private const int KEY_DRAWS_PER_MINUTE    = 10;
    private const int KEY_DRAWS_PER_DAY       = 300;
    private const int KEY_DRAWS_PER_IP_MINUTE = 30;
    private const int DAY_SECONDS             = 86400;

    private const string CAPTCHA_FAILED = 'Captcha verification failed. Please try again.';
    private const string PLUGIN_NEEDS_KEY = 'This version of the TarotGen plugin can no longer draw without an account. '
        . 'Update the plugin to get a draw key, or link your account.';
    private const string KEY_INVALID = 'This draw key is no longer valid. Get a new one from the plugin.';
    private const string ACCOUNT_LINK_INVALID = 'This account link is no longer valid. Link your account again in the plugin.';
    private const string KEY_LIMITED = 'Too many readings with this draw key. Please try again later.';

    private const string READING_FINAL = 'This reading is final and can no longer be changed.';
    private const string READING_CHANGED = 'This reading was changed somewhere else in the meantime. Reload it and try again.';
    private const string ARRANGE_CLOSED = 'This reading can no longer be rearranged. One made without an account can be for 24 hours after it is drawn.';

    // Who may make a reading, as the two routes that make one document it.
    private const string DRAW_ACCESS_DOC = 'When Turnstile is configured, a request with no signed-in user (a browser '
        . 'session, or a linked plugin\'s account token) needs either a passed challenge in `turnstile_token` (a signed-out '
        . 'visitor), or an unlinked plugin\'s draw key as `Authorization: Bearer tg_dk_…` (POST /plugin/draw-keys/token). '
        . 'When it isn\'t, nothing beyond the reading is required.';
    private const string TURNSTILE_DOC = "A passed challenge's token, from a signed-out visitor when Turnstile is configured.";
    private const string DRAW_REFUSED_DOC = 'or, with Turnstile on, neither a signed-in user nor a draw key nor a passed '
        . 'challenge ("' . self::CAPTCHA_FAILED . '"; from a plugin too old for draw keys: "' . self::PLUGIN_NEEDS_KEY . '")';
    private const string DRAW_CREDENTIAL_DOC = 'With Turnstile on: a draw key that is unknown, revoked or unused for ' . BearerToken::UNUSED_DAYS . ' days ("' . self::KEY_INVALID
        . '"), or a plugin account token that no longer is ("' . self::ACCOUNT_LINK_INVALID . '")';
    private const string KEY_LIMITS_DOC = 'with a draw key, 10/key/minute, 300/key/day and 30/IP/minute ("' . self::KEY_LIMITED . '")';

    public function __construct(
        private readonly ReadingRepository $readings,
        private readonly ReadingService $readingService,
        private readonly UserRepository $users,
        private readonly PluginTokenService $pluginTokens,
        private readonly DrawKeyService $drawKeys,
        private readonly TurnstileService $turnstile,
        private readonly AdminAuth $admin,
    ) {}

    /**
     * @param array<string,string> $args
     */
    #[OAS\Operation\Get(
        path: '/readings/{reading_id}',
        summary: 'Fetch a reading (password-protected readings return a locked stub to non-owners)',
        tags: ['Readings'],
        parameters: [
            new OAS\Parameter(name: 'reading_id', in: 'path', required: true, schema: new OAS\Schema(type: 'string')),
        ],
        responses: [
            new OAS\Response(
                response: 200,
                description: 'The reading, or — when it has a password this requester has not given — the locked stub',
                content: new OAS\MediaType\Json(schema: new OAS\Schema(oneOf: [
                    new OAS\Schema(ref: '#/components/schemas/ReadingView'),
                    new OAS\Schema(ref: '#/components/schemas/LockedReading'),
                ]))
            ),
            new OAS\Response(response: 404, description: "InvalidReadingID: no such reading, one past its expiry, or someone else's private reading"),
            new OAS\Response(response: 429, description: 'Rate limit exceeded: 120 fetches/IP/minute'),
        ]
    )]
    public function getReading(Request $request, Response $response, array $args): Response|ResponseInterface
    {
        $ip      = $this->clientIp($request);
        $limiter = new RateLimiter('reading_read', self::READ_MAX_PER_WINDOW, self::RATE_WINDOW_SECONDS);
        if ($limiter->isLimited($ip)) {
            return Problem::tooManyRequests(
                $response,
                'Too many requests. Please slow down and try again shortly.',
                $limiter->retryAfter($ip)
            );
        }
        $limiter->hit($ip);

        $reading_id = $args['reading_id'] ?? '';
        $reading    = $reading_id !== '' ? $this->readings->get($reading_id) : null;

        Session::start();
        $viewerId = $this->currentUserId($request);

        // A private reading is unknown to everyone but its owner (and their plugin).
        if (!($reading instanceof Reading) || !$reading->isVisibleTo($viewerId)) {
            return Problem::respond($response, 404, 'InvalidReadingID');
        }

        $isOwner = $reading->isOwnedBy($viewerId);

        // Password gate: anyone who isn't the owner and hasn't already unlocked
        // this reading in their session, with the password it has now, gets only
        // the locked stub.
        $unlock = $_SESSION['unlocked_readings'][$reading_id] ?? null;
        if ($reading->password_protected && !$isOwner && !(is_string($unlock) && $this->readings->isUnlockedBy($reading_id, $unlock))) {
            return $response
                ->withJson(['locked' => true, 'reading_id' => $reading->reading_id, 'reading_name' => $reading->reading_name])
                ->withHeader('Cache-Control', 'private, no-store');
        }

        return $response
            ->withJson($this->accessiblePayload($reading, $viewerId))
            // The response depends on the viewer's session, so it must not be cached.
            ->withHeader('Cache-Control', 'private, no-store');
    }

    /**
     * @param array<string,string> $args
     */
    #[OAS\Operation\Post(
        path: '/readings/{reading_id}/unlock',
        summary: 'Unlock a password-protected reading for this session',
        tags: ['Readings'],
        parameters: [
            new OAS\Parameter(name: 'reading_id', in: 'path', required: true, schema: new OAS\Schema(type: 'string')),
        ],
        requestBody: new OAS\RequestBody(
            content: new OAS\MediaType\Json(properties: [
                new OAS\Property(property: 'password', schema: new OAS\Schema(description: "Not needed for a reading that has none, or the requester's own.", type: 'string', nullable: true)),
            ])
        ),
        responses: [
            new OAS\Response(
                response: 200,
                description: 'The unlocked reading',
                content: new OAS\MediaType\Json(ref: '#/components/schemas/ReadingView')
            ),
            new OAS\Response(response: 403, description: 'Incorrect password'),
            new OAS\Response(response: 404, description: "InvalidReadingID: no such reading, one past its expiry, or someone else's private reading"),
            new OAS\Response(response: 422, description: 'The password is not text'),
            new OAS\Response(response: 429, description: 'Too many password attempts: 10/IP/minute, every attempt counted, or 5 wrong ones/reading/IP/5 minutes and 15/reading/5 minutes from every address together'),
        ]
    )]
    public function unlockReading(Request $request, Response $response, array $args): Response|ResponseInterface
    {
        // Guard against password brute-forcing: count every attempt, not just failures.
        $ip      = $this->clientIp($request);
        $limiter = new RateLimiter('reading_unlock', self::UNLOCK_MAX_PER_WINDOW, self::RATE_WINDOW_SECONDS);
        if ($limiter->isLimited($ip)) {
            return Problem::tooManyRequests(
                $response,
                'Too many password attempts. Please wait a minute and try again.',
                $limiter->retryAfter($ip)
            );
        }
        $limiter->hit($ip);

        $password   = Input::string($this->parsedBody($request)['password'] ?? null, 'body.password');
        $reading_id = $args['reading_id'] ?? '';
        $reading    = $reading_id !== '' ? $this->readings->get($reading_id) : null;

        Session::start();
        $viewerId = $this->currentUserId($request);

        if (!($reading instanceof Reading) || !$reading->isVisibleTo($viewerId)) {
            return Problem::respond($response, 404, 'InvalidReadingID');
        }

        $isOwner = $reading->isOwnedBy($viewerId);

        if (!$reading->password_protected || $isOwner) {
            // Nothing to unlock — just return the reading.
            return $response->withJson($this->accessiblePayload($reading, $viewerId))
                ->withHeader('Cache-Control', 'private, no-store');
        }

        // Counted before the password is checked and given back by the right one, so
        // a burst sent at once gets no more guesses than the same one in a row.
        $share     = "{$reading_id} {$ip}";
        $byAddress = new RateLimiter('reading_unlock_address', self::WRONG_PASSWORDS_PER_ADDRESS, self::WRONG_PASSWORDS_WINDOW);
        $byReading = new RateLimiter('reading_unlock_reading', self::WRONG_PASSWORDS_PER_READING, self::WRONG_PASSWORDS_WINDOW);
        if (!$byAddress->take($share)) {
            return self::tooManyWrongPasswords($response, $byAddress->retryAfter($share));
        }
        if (!$byReading->take($reading_id)) {
            $byAddress->giveBack($share); // Refused unchecked, so it was no guess.

            return self::tooManyWrongPasswords($response, $byReading->retryAfter($reading_id));
        }

        $unlock = $this->readings->unlock($reading_id, $password);
        if ($unlock === null) {
            return Problem::respond($response, 403, 'Incorrect password.');
        }
        $byAddress->giveBack($share);
        $byReading->giveBack($reading_id);

        // Remember the unlock for this session so refreshes keep working, until
        // the owner changes the password.
        $_SESSION['unlocked_readings'][$reading_id] = $unlock;

        return $response->withJson($this->accessiblePayload($reading, $viewerId))
            ->withHeader('Cache-Control', 'private, no-store');
    }

    private static function tooManyWrongPasswords(Response $response, int $retryAfter): ResponseInterface
    {
        return Problem::tooManyRequests($response, 'Too many wrong passwords have been tried for this reading. Please try again in a few minutes.', $retryAfter);
    }

    /**
     * @param array<string,string> $args
     */
    #[OAS\Operation\Post(
        path: '/readings/generate',
        summary: 'Generate a random reading from a draw spec',
        tags: ['Readings'],
        requestBody: new OAS\RequestBody(
            description: 'Draw spec: deck, spread or card count, and options. Null counts as left out. ' . self::DRAW_ACCESS_DOC,
            content: new OAS\MediaType\Json(schema: new OAS\Schema(allOf: [
                new OAS\Schema(ref: '#/components/schemas/NewReadingOptions'),
                new OAS\Schema(properties: [
                    new OAS\Property(property: 'deck_id', schema: new OAS\Schema(description: 'The first deck (1) when left out.', type: 'integer', nullable: true)),
                    new OAS\Property(property: 'number_of_cards', schema: new OAS\Schema(description: '1 when left out. At most what the deck holds: more are not drawn. A spread sets its own.', type: 'integer', nullable: true)),
                    new OAS\Property(property: 'spread_id', schema: new OAS\Schema(description: 'A public spread. One that no longer exists is ignored, as 0 is.', type: 'integer', minimum: 0, nullable: true)),
                    new OAS\Property(property: 'user_spread_id', schema: new OAS\Schema(description: "A personal spread, for its owner alone (signed in, or by plugin token): anyone else's is ignored, like an id that does not exist.", type: 'integer', minimum: 0, nullable: true)),
                    new OAS\Property(property: 'position_titles', schema: new OAS\Schema(description: "The spread's positions renamed: a JSON array of titles, in order, a blank one keeping its own.", type: 'string', nullable: true)),
                    new OAS\Property(property: 'use_reversals', schema: new OAS\Schema(description: 'Off when left out.', type: 'boolean', nullable: true)),
                    new OAS\Property(property: 'use_additional_cards', schema: new OAS\Schema(description: "Draw from the deck's extra cards too. Off when left out.", type: 'boolean', nullable: true)),
                    new OAS\Property(property: 'turnstile_token', schema: new OAS\Schema(description: self::TURNSTILE_DOC, type: 'string', nullable: true)),
                ]),
            ]))
        ),
        responses: [
            new OAS\Response(
                response: 201,
                description: 'The created reading',
                content: new OAS\MediaType\Json(ref: '#/components/schemas/ReadingView')
            ),
            new OAS\Response(response: 401, description: self::DRAW_CREDENTIAL_DOC),
            new OAS\Response(response: 422, description: 'Invalid draw spec (InvalidDeckID also for a deck awaiting approval, unless an admin draws); ' . self::DRAW_REFUSED_DOC),
            new OAS\Response(response: 429, description: 'Rate limit exceeded: 30 draws/IP/minute; ' . self::KEY_LIMITS_DOC),
        ]
    )]
    public function newReading(Request $request, Response $response, array $args): Response|ResponseInterface
    {
        $ip      = $this->clientIp($request);
        $limiter = new RateLimiter('reading_generate', self::GENERATE_MAX_PER_WINDOW, self::RATE_WINDOW_SECONDS);
        if ($limiter->isLimited($ip)) {
            return Problem::tooManyRequests(
                $response,
                'You are generating readings too quickly. Please wait a moment.',
                $limiter->retryAfter($ip)
            );
        }
        $limiter->hit($ip);

        try {
            $userId  = $this->currentUserId($request);
            $refusal = $this->refuseDraw($request, $response, $userId);
            if ($refusal !== null) {
                return $refusal;
            }

            $reading = $this->readingService->generate($this->parsedBody($request), $userId, $this->isAdmin($userId));
            // Return the viewer-aware payload (like getReading) so a linked owner
            // sees is_owner=true and can immediately finalize their new reading.
            return $response->withJson($this->accessiblePayload($reading, $userId), 201);
        } catch (ApiException $e) {
            return Problem::fromException($response, $e);
        }
    }

    /**
     * @param array<string,string> $args
     */
    #[OAS\Operation\Post(
        path: '/readings',
        summary: 'Create a custom reading from explicitly chosen cards/positions',
        tags: ['Readings'],
        requestBody: new OAS\RequestBody(
            required: true,
            description: 'The deck, a name and the cards with their positions, and options. Null counts as left out. ' . self::DRAW_ACCESS_DOC,
            content: new OAS\MediaType\Json(schema: new OAS\Schema(allOf: [
                new OAS\Schema(ref: '#/components/schemas/NewReadingOptions'),
                new OAS\Schema(
                    required: ['deck_id', 'cards'],
                    properties: [
                        new OAS\Property(property: 'deck_id', schema: new OAS\Schema(type: 'integer')),
                        new OAS\Property(property: 'name', schema: new OAS\Schema(description: "The layout's name; \"Custom Reading\" when left out.", type: 'string', maxLength: 100, nullable: true)),
                        new OAS\Property(property: 'cards', schema: new OAS\Schema(description: 'Each card once, in the order laid out.', type: 'array', items: new OAS\Schema\Items(
                            required: ['card_id'],
                            properties: [
                                new OAS\Property(property: 'card_id', schema: new OAS\Schema(description: "The card's number in the deck, extra cards after the system's.", type: 'integer', minimum: 1)),
                                new OAS\Property(property: 'reversed', schema: new OAS\Schema(type: 'boolean', nullable: true)),
                                new OAS\Property(property: 'title', schema: new OAS\Schema(description: "The position's label.", type: 'string', maxLength: SpreadInput::TITLE_MAX, nullable: true)),
                                new OAS\Property(property: 'x', schema: new OAS\Schema(description: 'Card center, % of the canvas width; 50 when left out.', type: 'number', maximum: 100, minimum: 0, nullable: true)),
                                new OAS\Property(property: 'y', schema: new OAS\Schema(description: 'Card center, % of the canvas height; 50 when left out.', type: 'number', maximum: 100, minimum: 0, nullable: true)),
                                new OAS\Property(property: 'rotation', schema: new OAS\Schema(description: 'Degrees, either way round; stored as 0–359.', type: 'integer', nullable: true)),
                            ]
                        ), minItems: 1)),
                        new OAS\Property(property: 'turnstile_token', schema: new OAS\Schema(description: self::TURNSTILE_DOC, type: 'string', nullable: true)),
                    ]
                ),
            ]))
        ),
        responses: [
            new OAS\Response(
                response: 201,
                description: 'The created reading, as stored (not the viewer payload the other reading commands return)',
                content: new OAS\MediaType\Json(ref: '#/components/schemas/Reading')
            ),
            new OAS\Response(response: 401, description: self::DRAW_CREDENTIAL_DOC),
            new OAS\Response(response: 422, description: 'Invalid input (InvalidDeckID also for a deck awaiting approval, unless an admin records it); ' . self::DRAW_REFUSED_DOC),
            new OAS\Response(response: 429, description: 'Rate limit exceeded: ' . self::KEY_LIMITS_DOC),
        ]
    )]
    public function customReading(Request $request, Response $response, array $args): Response|ResponseInterface
    {
        try {
            $userId  = $this->currentUserId($request);
            $refusal = $this->refuseDraw($request, $response, $userId);
            if ($refusal !== null) {
                return $refusal;
            }

            $reading = $this->readingService->createCustom($this->parsedBody($request), $userId, $this->isAdmin($userId));
            return $response->withJson($reading, 201);
        } catch (ApiException $e) {
            return Problem::fromException($response, $e);
        }
    }

    /**
     * Update a reading's spread/placement information after a "Free Draw With Placement"
     * has been generated. The caller provides position data which is merged into the
     * existing reading_info JSON as a spread snapshot.
     *
     * @param array<string,string> $args
     * @throws JsonException
     */
    #[OAS\Operation\Put(
        path: '/readings/{reading_id}/placement',
        summary: 'Save spread/placement positions onto an existing reading',
        description: 'For its owner; or, for a guest reading, anyone with its link until 24 hours after it was drawn. `can_arrange` in the reading says whether the requester may.',
        tags: ['Readings'],
        parameters: [
            new OAS\Parameter(name: 'reading_id', in: 'path', required: true, schema: new OAS\Schema(type: 'string')),
        ],
        requestBody: new OAS\RequestBody(
            required: true,
            content: new OAS\MediaType\Json(
                required: ['positions'],
                properties: [
                    new OAS\Property(property: 'positions', schema: new OAS\Schema(description: "One for each drawn card, in the order drawn. Their `order` is ignored, and so is their `description`: a position that keeps its title keeps the spread's own.", type: 'array', items: new OAS\Schema\Items(ref: '#/components/schemas/SpreadPositionInput'), minItems: 1)),
                    new OAS\Property(property: 'spread_name', schema: new OAS\Schema(type: 'string', maxLength: 100, nullable: true)),
                ]
            )
        ),
        responses: [
            new OAS\Response(
                response: 200,
                description: 'Saved',
                content: new OAS\MediaType\Json(required: ['success', 'reading_id'], properties: [
                    new OAS\Property(property: 'success', schema: new OAS\Schema(type: 'boolean')),
                    new OAS\Property(property: 'reading_id', schema: new OAS\Schema(type: 'string')),
                ])
            ),
            new OAS\Response(response: 403, description: 'Not the owner, or a guest reading drawn more than 24 hours ago'),
            new OAS\Response(response: 404, description: "Reading not found: no such reading, one past its expiry, or someone else's private reading"),
            new OAS\Response(response: 409, description: 'Reading is final, or it changed since this request read it (more cards drawn, or placed from another tab): reload it'),
            new OAS\Response(response: 422, description: 'Position count mismatch, or a position that is not an object or is past a limit (a title over 100 characters, x or y outside 0–100), or a spread name over 100 characters'),
        ]
    )]
    public function updatePlacement(Request $request, Response $response, array $args): Response|ResponseInterface
    {
        $reading_id = $args['reading_id'] ?? '';
        $reading    = $reading_id !== '' ? $this->readings->get($reading_id) : null;

        $userId     = $this->currentUserId($request);

        if (!($reading instanceof Reading) || !$reading->isVisibleTo($userId)) {
            return Problem::respond($response, 404, 'Reading not found.');
        }

        if ($reading->user_id !== null && !$reading->isOwnedBy($userId)) {
            return Problem::respond($response, 403, 'You do not own this reading.');
        }

        if ($reading->is_final) {
            return Problem::respond($response, 409, self::READING_FINAL);
        }

        if (!$reading->isArrangeableBy($userId)) {
            return Problem::respond($response, 403, self::ARRANGE_CLOSED);
        }

        $params = $this->parsedBody($request);
        $positions = $params['positions'] ?? [];

        if (!is_array($positions) || count($positions) === 0) {
            return Problem::invalid($response, 'body.positions', 'At least one position is required.');
        }

        $info = $reading->info();
        $draw = is_array($info['draw']) ? $info['draw'] : [];
        if (count($positions) !== count($draw)) {
            return Problem::invalid($response, 'body.positions', 'Position count must match the number of drawn cards.');
        }

        // Build spread snapshot from the placement data. When the reading
        // already had a spread (e.g. drawing more cards into an existing spread),
        // preserve its identity — only the positions are being rewritten.
        $existingSpread = is_array($info['spread'] ?? null) ? $info['spread'] : null;
        try {
            $spreadName = Input::text($params['spread_name'] ?? null, 100, 'body.spread_name');
            SpreadInput::positions($positions);
        } catch (ApiException $e) {
            return Problem::fromException($response, $e);
        }
        if ($spreadName === '') {
            $existingName = (string) ($existingSpread['name'] ?? '');
            $spreadName = $existingName !== '' ? $existingName : 'Free Draw Placement';
        }
        $snappedPositions = [];

        foreach (array_values($positions) as $idx => $pos) {
            if (!is_array($pos)) {
                return Problem::invalid($response, "body.positions[{$idx}]", 'Invalid position data.');
            }

            try {
                $rotation = SpreadInput::whole($pos['rotation'] ?? null, "body.positions[{$idx}].rotation") % 360;
                if ($rotation < 0) {
                    $rotation += 360;
                }

                $snapped = [
                    'order'    => $idx + 1,
                    'title'    => SpreadInput::title($pos['title'] ?? null, "body.positions[{$idx}].title"),
                    'x'        => SpreadInput::coordinate($pos['x'] ?? null, "body.positions[{$idx}].x"),
                    'y'        => SpreadInput::coordinate($pos['y'] ?? null, "body.positions[{$idx}].y"),
                    'rotation' => $rotation,
                ];
            } catch (ApiException $e) {
                return Problem::fromException($response, $e);
            }

            // A position that keeps its place and title keeps its description:
            // re-placing after drawing more cards mustn't lose the spread's own.
            $before = $existingSpread['positions'][$idx] ?? null;
            if (is_array($before) && ($before['title'] ?? null) === $snapped['title'] && is_string($before['description'] ?? null)) {
                $snapped['description'] = $before['description'];
            }

            $snappedPositions[] = $snapped;
        }

        $info['spread'] = [
            'spread_id'   => (int) ($existingSpread['spread_id'] ?? 0),
            'name'        => $spreadName,
            'description' => (string) ($existingSpread['description'] ?? ''),
            'positions'   => $snappedPositions,
        ];

        $updated = $this->readings->updateReadingInfo($reading, json_encode($info, JSON_THROW_ON_ERROR), $reading->user_id);

        if ($updated === null) {
            return Problem::respond($response, 409, self::READING_CHANGED);
        }

        return $response->withJson(['success' => true, 'reading_id' => $reading_id]);
    }

    /**
     * Draw additional cards into an existing generated reading owned by the
     * caller. The new cards are appended to the draw; for a spread reading the
     * client then opens the placement editor to position them.
     *
     * @param array<string,string> $args
     * @throws JsonException
     */
    #[OAS\Operation\Post(
        path: '/readings/{reading_id}/draw',
        summary: 'Draw additional cards into a non-final, non-custom reading you own',
        tags: ['Readings'],
        parameters: [
            new OAS\Parameter(name: 'reading_id', in: 'path', required: true, schema: new OAS\Schema(type: 'string')),
        ],
        requestBody: new OAS\RequestBody(content: new OAS\MediaType\Json(properties: [
            new OAS\Property(property: 'count', schema: new OAS\Schema(description: '1 when left out. At most what is left in the deck: more are not drawn.', type: 'integer', nullable: true)),
            new OAS\Property(property: 'use_reversals', schema: new OAS\Schema(description: 'Off when left out.', type: 'boolean', nullable: true)),
            new OAS\Property(property: 'use_additional_cards', schema: new OAS\Schema(description: "Draw from the deck's extra cards too. Off when left out.", type: 'boolean', nullable: true)),
        ])),
        responses: [
            new OAS\Response(
                response: 200,
                description: 'The updated reading',
                content: new OAS\MediaType\Json(ref: '#/components/schemas/ReadingView')
            ),
            new OAS\Response(response: 403, description: 'Not the owner'),
            new OAS\Response(response: 404, description: "Reading not found: no such reading, one past its expiry, or someone else's private reading"),
            new OAS\Response(response: 409, description: 'Reading is final, a custom reading (which cannot draw), its deck has since been deleted, every card of the deck is drawn, or it changed since this request read it: reload it'),
        ]
    )]
    public function drawCards(Request $request, Response $response, array $args): Response|ResponseInterface
    {
        $reading_id = $args['reading_id'] ?? '';
        $reading    = $reading_id !== '' ? $this->readings->get($reading_id) : null;
        $userId     = $this->currentUserId($request);

        if (!($reading instanceof Reading) || !$reading->isVisibleTo($userId)) {
            return Problem::respond($response, 404, 'Reading not found.');
        }

        if ($userId === null || !$reading->isOwnedBy($userId)) {
            return Problem::respond($response, 403, 'You do not own this reading.');
        }

        if ($reading->is_final) {
            return Problem::respond($response, 409, self::READING_FINAL);
        }

        $info = $reading->info();

        if (($info['origin'] ?? null) === 'custom') {
            return Problem::respond($response, 409, 'Custom readings cannot draw additional cards.');
        }

        try {
            $updated = $this->readingService->drawAdditional($info, $this->parsedBody($request));
        } catch (ApiException $e) {
            return Problem::fromException($response, $e);
        }

        $saved = $this->readings->updateReadingInfo($reading, json_encode($updated, JSON_THROW_ON_ERROR), $userId);

        if ($saved === null) {
            return Problem::respond($response, 409, self::READING_CHANGED);
        }

        return $response->withJson($this->accessiblePayload($saved, $userId))
            ->withHeader('Cache-Control', 'private, no-store');
    }

    /**
     * Mark a reading as final, permanently locking it against further draws.
     * One-way: there is no endpoint to undo it. Owner-only.
     *
     * @param array<string,string> $args
     */
    #[OAS\Operation\Post(
        path: '/readings/{reading_id}/finalize',
        summary: 'Permanently lock a reading against further draws (owner-only, one-way)',
        tags: ['Readings'],
        parameters: [
            new OAS\Parameter(name: 'reading_id', in: 'path', required: true, schema: new OAS\Schema(type: 'string')),
        ],
        responses: [
            new OAS\Response(
                response: 200,
                description: 'The finalized reading',
                content: new OAS\MediaType\Json(ref: '#/components/schemas/ReadingView')
            ),
            new OAS\Response(response: 403, description: 'Not the owner'),
            new OAS\Response(response: 404, description: "Reading not found: no such reading, one past its expiry, or someone else's private reading"),
            new OAS\Response(response: 409, description: 'It changed since this request read it (more cards drawn, or placed from another tab): reload it'),
        ]
    )]
    public function finalizeReading(Request $request, Response $response, array $args): Response|ResponseInterface
    {
        $reading_id = $args['reading_id'] ?? '';
        $reading    = $reading_id !== '' ? $this->readings->get($reading_id) : null;
        $userId     = $this->currentUserId($request);

        if (!($reading instanceof Reading) || !$reading->isVisibleTo($userId)) {
            return Problem::respond($response, 404, 'Reading not found.');
        }

        if ($userId === null || !$reading->isOwnedBy($userId)) {
            return Problem::respond($response, 403, 'You do not own this reading.');
        }

        $updated = $this->readings->markFinal($reading, $userId);
        if ($updated === null) {
            return Problem::respond($response, 409, self::READING_CHANGED);
        }

        return $response->withJson($this->accessiblePayload($updated, $userId))
            ->withHeader('Cache-Control', 'private, no-store');
    }

    /**
     * Build the full reading payload for a viewer allowed to see it ($viewerId;
     * null for a guest), including the resolved author label (respecting
     * hide_user) and whether the viewer is the owner. The journal fields
     * (question, querent, tags) are the owner's alone: anyone else's payload
     * doesn't carry the keys at all.
     *
     * @return array<string,mixed>
     */
    private function accessiblePayload(Reading $reading, ?int $viewerId): array
    {
        $info    = $reading->info();
        $isOwner = $reading->isOwnedBy($viewerId);

        // Only the owner of a randomly-generated (non-custom) reading that hasn't
        // been finalized may draw additional cards into it.
        $origin      = $info['origin'] ?? null;
        $canDrawMore = $isOwner && !$reading->is_final && $origin !== 'custom';

        $payload = [
            'reading_id'    => $reading->reading_id,
            'reading_info'  => $info,
            'reading_time'  => $reading->reading_time,
            'reading_name'  => $reading->reading_name,
            'reading_notes' => $reading->reading_notes,
            'reader'        => $this->resolveReader($reading),
            'is_owner'      => $isOwner,
            'is_final'      => $reading->is_final,
            'can_draw_more' => $canDrawMore,
            'can_arrange'   => $reading->isArrangeableBy($viewerId),
            'locked'        => false,
            'visibility'    => $reading->visibility,
            'expires_at'    => $reading->expires_at,
        ];

        if ($isOwner) {
            $payload += [
                'question'  => $reading->question,
                'querent'   => $reading->querent,
                'tags'      => $reading->tags,
                // So the owner's reading page can edit it as My Readings does.
                'hide_user' => $reading->hide_user,
            ];
        }

        return $payload;
    }

    /**
     * The author label shown in the reading details: "Guest" when there's no
     * owner or the owner hid their name, otherwise the owner's display name.
     */
    private function resolveReader(Reading $reading): string
    {
        if ($reading->user_id === null || $reading->hide_user) {
            return 'Guest';
        }

        $owner = $this->users->findById($reading->user_id);
        return $owner->display_name ?? 'Guest';
    }

    /**
     * Who may make a reading, on the two routes that make one. With
     * Turnstile configured, a request with no signed-in user needs a draw key (an
     * unlinked plugin, which can't show a browser challenge) or a passed challenge
     * (a signed-out visitor). Without Turnstile, as in development, nothing more.
     * Null when the reading may be made; otherwise the refusal.
     */
    private function refuseDraw(Request $request, Response $response, ?int $userId): ?ResponseInterface
    {
        $token = Input::string($this->parsedBody($request)['turnstile_token'] ?? null, 'body.turnstile_token');
        if ($userId !== null) {
            return null;
        }

        // Looked up without Turnstile too: the draw is a use of the key, and one
        // in use must not end because Turnstile was off for a while.
        $authorization = $request->getHeaderLine('Authorization');
        $presentsKey   = $this->drawKeys->presentsKey($authorization);
        $fingerprint   = $presentsKey ? $this->drawKeys->resolve($authorization) : null;
        if (!$this->turnstile->isConfigured()) {
            return null;
        }

        if ($presentsKey) {
            if ($fingerprint === null) {
                return Problem::respond($response, 401, self::KEY_INVALID);
            }

            return $this->limitKeyDraw($request, $response, $fingerprint);
        }

        // Any other Bearer credential is an account token that resolves to no one:
        // revoked from Connected Apps, unused for too long, or its account deleted.
        if (BearerToken::from($authorization) !== null) {
            return Problem::respond($response, 401, self::ACCOUNT_LINK_INVALID);
        }

        $ip = $this->clientIp($request);
        if ($this->turnstile->verify($token, $ip)) {
            return null;
        }

        // A plugin from before draw keys sends neither: tell its player what to do,
        // in the game, rather than about a captcha they never saw. Only the message
        // depends on the User-Agent; the refusal is the same.
        $error = str_starts_with($request->getHeaderLine('User-Agent'), 'TarotGenPlugin/')
            ? self::PLUGIN_NEEDS_KEY
            : self::CAPTCHA_FAILED;

        return Problem::invalid($response, 'body.turnstile_token', $error);
    }

    /** The draw-key limits (see KEY_DRAWS_*): null within them, else the 429. Every attempt counts. */
    private function limitKeyDraw(Request $request, Response $response, string $fingerprint): ?ResponseInterface
    {
        $ip        = $this->clientIp($request);
        $perMinute = new RateLimiter('draw_key_minute', self::KEY_DRAWS_PER_MINUTE, self::RATE_WINDOW_SECONDS);
        $perDay    = new RateLimiter('draw_key_day', self::KEY_DRAWS_PER_DAY, self::DAY_SECONDS);
        $perIp     = new RateLimiter('draw_key_ip', self::KEY_DRAWS_PER_IP_MINUTE, self::RATE_WINDOW_SECONDS);

        if ($perMinute->isLimited($fingerprint) || $perDay->isLimited($fingerprint) || $perIp->isLimited($ip)) {
            // Each limit that is reached has to run out before a draw goes through.
            $wait = max(
                $perMinute->isLimited($fingerprint) ? $perMinute->retryAfter($fingerprint) : 0,
                $perDay->isLimited($fingerprint) ? $perDay->retryAfter($fingerprint) : 0,
                $perIp->isLimited($ip) ? $perIp->retryAfter($ip) : 0,
            );

            return Problem::tooManyRequests($response, self::KEY_LIMITED, $wait);
        }

        $perMinute->hit($fingerprint);
        $perDay->hit($fingerprint);
        $perIp->hit($ip);

        return null;
    }

    /**
     * Whether the acting user is an admin, who may use a deck still awaiting
     * approval. A guest can't be, so the lookup is skipped for them; and it is
     * the admin routes' own check, on the session only (a plugin token, which
     * also gives a user id, never carries admin rights).
     */
    private function isAdmin(?int $userId): bool
    {
        return $userId !== null && $this->admin->sessionIsAdmin();
    }

    private function currentUserId(Request $request): ?int
    {
        // A linked plugin authenticates with a Bearer token; the browser with a
        // session. Either resolves the acting user (null for an anonymous guest).
        $viaToken = $this->pluginTokens->resolveBearer($request->getHeaderLine('Authorization'));
        if ($viaToken !== null) {
            return $viaToken;
        }

        Session::start();
        return Session::userId();
    }
}
