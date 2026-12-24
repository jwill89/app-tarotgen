<?php

namespace Routes\Internal;

use Psr\Http\Message\ResponseInterface;
use Routes\Problem;
use Routes\Middleware\AdminAuth;
use Slim\Http\ServerRequest as Request;
use Slim\Http\Response;
use Tarot\Exception\ApiException;
use Tarot\Repository\DeckSystemRepository;
use Tarot\Repository\UserRepository;
use Tarot\Service\DeckInput;
use Tarot\Structure\DeckSystem;
use Tarot\Utility\Input;
use Tarot\Utility\Session;
use OpenApi\Spec as OAS;

class DeckSystemController extends AbstractController
{
    public function __construct(
        private readonly DeckSystemRepository $systems,
        private readonly UserRepository $users,
        private readonly AdminAuth $admin,
    ) {}

    #[OAS\Operation\Get(
        path: '/deck-systems',
        summary: 'List all approved deck systems',
        tags: ['Deck Systems'],
        responses: [
            new OAS\Response(
                response: 200,
                description: 'Array of deck systems',
                content: new OAS\MediaType\Json(type: 'array', items: new OAS\Schema\Items(ref: '#/components/schemas/DeckSystem'))
            ),
        ]
    )]
    /**
     * Public: list all approved deck systems.
     */
    public function getSystems(Request $request, Response $response): Response|ResponseInterface
    {
        // submitted_by is a user id for the admin views only; keep it off the public API.
        $systems = array_map(
            static fn(DeckSystem $s): array => $s->jsonSerializeWithout('submitted_by'),
            $this->systems->getApproved()
        );

        return $response->withJson($systems)
            ->withHeader('Cache-Control', 'public, max-age=300');
    }

    /**
     * Public: get a single deck system with its cards. One still awaiting
     * approval is shown only to an admin; anyone else gets the answer for an
     * unknown id, so pending submissions can't be found by probing ids.
     *
     * @param array<string,string> $args
     */
    #[OAS\Operation\Get(
        path: '/deck-systems/{id}',
        summary: 'A single deck system with its cards (one still awaiting approval only to an admin)',
        tags: ['Deck Systems'],
        parameters: [
            new OAS\Parameter(name: 'id', in: 'path', required: true, schema: new OAS\Schema(type: 'integer')),
        ],
        responses: [
            new OAS\Response(
                response: 200,
                description: 'The deck system plus its cards array',
                content: new OAS\MediaType\Json(ref: '#/components/schemas/DeckSystemWithCards')
            ),
            new OAS\Response(response: 404, description: 'Deck system not found, or awaiting approval and the viewer is not an admin'),
        ]
    )]
    public function getSystem(Request $request, Response $response, array $args): Response|ResponseInterface
    {
        $id = Input::id($args['id'] ?? null);

        $system = $this->visibleSystem($id);
        if ($system === null) {
            return Problem::respond($response, 404, 'Deck system not found');
        }

        $cards = $this->systems->getCards($id);

        $data = $system->jsonSerializeWithout('submitted_by');
        $data['cards'] = array_map(fn($c) => $c->jsonSerialize(), $cards);

        // An admin's view of a pending system must never be kept by a shared cache.
        return $response->withJson($data)
            ->withHeader('Cache-Control', $system->approved ? 'public, max-age=300' : 'private, no-store');
    }

    #[OAS\Operation\Post(
        path: '/deck-systems',
        summary: 'Submit a new deck system (requires a signed-in user; admins are auto-approved)',
        tags: ['Deck Systems'],
        security: [new OAS\Security\Requirement(scheme: 'sessionCookie')],
        requestBody: new OAS\RequestBody(
            required: true,
            content: new OAS\MediaType\Json(
                required: ['name', 'short_name', 'cards'],
                properties: [
                    new OAS\Property(property: 'name', schema: new OAS\Schema(type: 'string')),
                    new OAS\Property(property: 'short_name', schema: new OAS\Schema(type: 'string')),
                    new OAS\Property(property: 'total_cards', schema: new OAS\Schema(description: '78 when left out.', type: 'integer', maximum: DeckSystem::MAX_CARDS, minimum: 1, nullable: true)),
                    new OAS\Property(
                        property: 'cards',
                        schema: new OAS\Schema(
                            description: 'The cards in order, numbered from 1: at least total_cards of them, each with a name.',
                            type: 'array',
                            items: new OAS\Schema\Items(required: ['name'], properties: [new OAS\Property(property: 'name', schema: new OAS\Schema(type: 'string'))]),
                            maxItems: DeckSystem::MAX_CARDS
                        )
                    ),
                ]
            )
        ),
        responses: [
            new OAS\Response(
                response: 201,
                description: 'The created deck system',
                content: new OAS\MediaType\Json(ref: '#/components/schemas/DeckSystem')
            ),
            new OAS\Response(response: 401, description: 'Not authenticated'),
            new OAS\Response(response: 409, description: 'A deck system with that name already exists'),
            new OAS\Response(response: 422, description: 'A name, short name or card name is missing, a card count is outside 1 to 200, or there are fewer cards than that count'),
        ]
    )]
    /**
     * Submit a new deck system (requires auth). If admin, auto-approved.
     */
    public function submitSystem(Request $request, Response $response): Response|ResponseInterface
    {
        Session::start();

        // The account is a DB-backed fact, re-checked each request as UserAuth and
        // AdminAuth do: a deleted account's leftover session can't submit, and
        // admins' submissions are auto-approved.
        $userId = Session::userId();
        $user   = $userId === null ? null : $this->users->findById($userId);
        if ($user === null || !$user->is_active) {
            return Problem::respond($response, 401, 'Not authenticated');
        }

        $isAdmin = $user->is_admin;
        $params  = $this->parsedBody($request);

        $name      = trim(Input::string($params['name'] ?? null, 'body.name'));
        $shortName = trim(Input::string($params['short_name'] ?? null, 'body.short_name'));

        if ($name === '' || $shortName === '') {
            return Problem::respond(
                $response,
                422,
                'Name and Short Name are required.',
                array_filter([
                    'body.name'       => $name === '' ? 'Name is required.' : '',
                    'body.short_name' => $shortName === '' ? 'Short Name is required.' : '',
                ], static fn(string $message): bool => $message !== '')
            );
        }

        try {
            $fields = DeckInput::deckSystem(['name' => $name, 'short_name' => $shortName, 'total_cards' => $params['total_cards'] ?? 78]);
            $cards  = self::cards($params['cards'] ?? []);
        } catch (ApiException $e) {
            return Problem::fromException($response, $e);
        }

        if (count($cards) < $fields['total_cards']) {
            return Problem::invalid($response, 'body.cards', "At least {$fields['total_cards']} card entries are required (name is mandatory for each).");
        }

        $system = $this->systems->create($fields + ['approved' => $isAdmin, 'submitted_by' => $user->user_id], $cards);

        // Null only when the name is taken (deck_systems.name is UNIQUE; short_name isn't).
        if ($system === null) {
            return Problem::respond($response, 409, 'A deck system with that name already exists.');
        }

        return $response->withJson($system, 201);
    }

    /**
     * The submitted cards, which a form may send as JSON text, numbered by their
     * place in the list whatever ids came with them.
     *
     * @return list<array<string,mixed>>
     * @throws ApiException 422 at the card at fault.
     */
    private static function cards(mixed $cards): array
    {
        if (is_string($cards)) {
            $cards = json_decode($cards, true) ?? [];
        }
        if (is_array($cards) && array_is_list($cards)) {
            $cards = array_map(static fn(mixed $card): mixed => is_array($card) ? array_diff_key($card, ['card_id' => true]) : $card, $cards);
        }

        return DeckInput::deckSystemCards($cards);
    }

    /**
     * The system a visitor may see by id: an approved one to anyone, one still
     * awaiting approval only to an admin, otherwise null. The admin check runs
     * for a missing system too: it can start a session (and send its cookie),
     * and the two 404s must not differ even in that.
     */
    private function visibleSystem(int $id): ?DeckSystem
    {
        $system = $this->systems->get($id);
        if ($system instanceof DeckSystem && $system->approved) {
            return $system;
        }

        $isAdmin = $this->admin->sessionIsAdmin();

        return $system instanceof DeckSystem && $isAdmin ? $system : null;
    }
}
