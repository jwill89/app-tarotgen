<?php

namespace Routes\Internal;

use Psr\Http\Message\ResponseInterface;
use Routes\Problem;
use Slim\Http\ServerRequest as Request;
use Slim\Http\Response;
use Tarot\Exception\ApiException;
use Tarot\Exception\NameTakenException;
use Tarot\Repository\DeckSystemRepository;
use Tarot\Service\DeckInput;
use Tarot\Structure\DeckSystem;
use OpenApi\Spec as OAS;
use Tarot\Utility\Input;

/**
 * Deck systems (the card lists decks follow): approved and pending, edit,
 * approve, delete.
 */
class AdminDeckSystemController extends AbstractController
{
    private const string NAME_TAKEN = 'A deck system with that name already exists';
    private const string IN_USE = "This deck system can't be deleted while decks use it. Move those decks to another system first, or delete them.";

    public function __construct(
        private readonly DeckSystemRepository $deckSystems,
    ) {}

    #[OAS\Operation\Get(
        path: '/admin/deck-systems',
        summary: 'List all approved deck systems',
        tags: ['Admin · Deck Systems'],
        security: [new OAS\Security\Requirement(scheme: 'sessionCookie')],
        responses: [
            new OAS\Response(
                response: 200,
                description: 'Array of deck systems',
                content: new OAS\MediaType\Json(type: 'array', items: new OAS\Schema\Items(ref: '#/components/schemas/DeckSystem'))
            ),
        ]
    )]
    public function getDeckSystems(Request $request, Response $response): Response|ResponseInterface
    {
        return $response->withJson($this->deckSystems->getApproved());
    }

    #[OAS\Operation\Get(
        path: '/admin/deck-systems/pending',
        summary: 'List deck systems awaiting approval',
        tags: ['Admin · Deck Systems'],
        security: [new OAS\Security\Requirement(scheme: 'sessionCookie')],
        responses: [
            new OAS\Response(
                response: 200,
                description: 'Array of pending deck systems',
                content: new OAS\MediaType\Json(type: 'array', items: new OAS\Schema\Items(ref: '#/components/schemas/DeckSystem'))
            ),
        ]
    )]
    public function getPendingDeckSystems(Request $request, Response $response): Response|ResponseInterface
    {
        return $response->withJson($this->deckSystems->getPending());
    }

    /**
     * @param array<string,string> $args
     */
    #[OAS\Operation\Get(
        path: '/admin/deck-systems/{id}',
        summary: 'Get a single deck system with its cards',
        tags: ['Admin · Deck Systems'],
        security: [new OAS\Security\Requirement(scheme: 'sessionCookie')],
        parameters: [
            new OAS\Parameter(name: 'id', in: 'path', required: true, schema: new OAS\Schema(type: 'integer')),
        ],
        responses: [
            new OAS\Response(
                response: 200,
                description: 'The deck system plus its cards array',
                content: new OAS\MediaType\Json(ref: '#/components/schemas/DeckSystemWithCards')
            ),
            new OAS\Response(response: 404, description: 'Deck system not found'),
        ]
    )]
    public function getDeckSystem(Request $request, Response $response, array $args): Response|ResponseInterface
    {
        $id = Input::id($args['id'] ?? null);
        $system = $this->deckSystems->get($id);

        if (!($system instanceof DeckSystem)) {
            return Problem::respond($response, 404, 'Deck system not found');
        }

        $cards = $this->deckSystems->getCards($id);

        $data = $system->jsonSerialize();
        $data['cards'] = array_map(fn($c) => $c->jsonSerialize(), $cards);

        return $response->withJson($data);
    }

    /**
     * @param array<string,string> $args
     */
    #[OAS\Operation\Post(
        path: '/admin/deck-systems/{id}/approve',
        summary: 'Approve a pending deck system',
        tags: ['Admin · Deck Systems'],
        security: [new OAS\Security\Requirement(scheme: 'sessionCookie')],
        parameters: [
            new OAS\Parameter(name: 'id', in: 'path', required: true, schema: new OAS\Schema(type: 'integer')),
        ],
        responses: [
            new OAS\Response(
                response: 200,
                description: 'Approved deck system',
                content: new OAS\MediaType\Json(ref: '#/components/schemas/DeckSystem')
            ),
            new OAS\Response(response: 404, description: 'Deck system not found'),
        ]
    )]
    public function approveDeckSystem(Request $request, Response $response, array $args): Response|ResponseInterface
    {
        $id = Input::id($args['id'] ?? null);

        $system = $this->deckSystems->update($id, ['approved' => true]);

        if ($system === null) {
            return Problem::respond($response, 404, 'Deck system not found');
        }

        return $response->withJson($system);
    }

    /**
     * @param array<string,string> $args
     */
    #[OAS\Operation\Put(
        path: '/admin/deck-systems/{id}',
        summary: 'Update a deck system and its cards',
        tags: ['Admin · Deck Systems'],
        security: [new OAS\Security\Requirement(scheme: 'sessionCookie')],
        parameters: [
            new OAS\Parameter(name: 'id', in: 'path', required: true, schema: new OAS\Schema(type: 'integer')),
        ],
        requestBody: new OAS\RequestBody(
            required: true,
            content: new OAS\MediaType\Json(
                properties: [
                    new OAS\Property(property: 'name', schema: new OAS\Schema(type: 'string')),
                    new OAS\Property(property: 'short_name', schema: new OAS\Schema(type: 'string')),
                    new OAS\Property(property: 'total_cards', schema: new OAS\Schema(type: 'integer', maximum: DeckSystem::MAX_CARDS, minimum: 1)),
                    new OAS\Property(
                        property: 'cards',
                        schema: new OAS\Schema(
                            description: 'Every card it has from now on. Left out, null or empty, its cards stay as they are.',
                            type: 'array',
                            items: new OAS\Schema\Items(
                                required: ['name'],
                                properties: [
                                    new OAS\Property(property: 'card_id', schema: new OAS\Schema(description: 'Its place in the list when left out. No two cards share one.', type: 'integer', maximum: DeckSystem::MAX_CARDS, minimum: 1, nullable: true)),
                                    new OAS\Property(property: 'name', schema: new OAS\Schema(type: 'string')),
                                ]
                            ),
                            maxItems: DeckSystem::MAX_CARDS,
                            nullable: true
                        )
                    ),
                ]
            )
        ),
        responses: [
            new OAS\Response(
                response: 200,
                description: 'Updated deck system',
                content: new OAS\MediaType\Json(ref: '#/components/schemas/DeckSystem')
            ),
            new OAS\Response(response: 404, description: 'Deck system not found'),
            new OAS\Response(response: 409, description: 'Another deck system already has that name'),
            new OAS\Response(response: 422, description: 'A name or short name sent blank, a card count outside 1 to 200, or a card without a name or with an ID that is out of range or taken'),
        ]
    )]
    public function updateDeckSystem(Request $request, Response $response, array $args): Response|ResponseInterface
    {
        $id     = Input::id($args['id'] ?? null);
        $params = $this->parsedBody($request);

        // The system must exist; but an edit with nothing to write (an empty card
        // list) is still valid, so a null from update() is not on its own a 404.
        $existing = $this->deckSystems->get($id);
        if (!($existing instanceof DeckSystem)) {
            return Problem::respond($response, 404, 'Deck system not found');
        }

        try {
            $cards  = DeckInput::deckSystemCards($params['cards'] ?? []);
            $system = $this->deckSystems->update($id, DeckInput::deckSystem($params), $cards === [] ? null : $cards);
        } catch (ApiException $e) {
            return Problem::fromException($response, $e);
        } catch (NameTakenException) {
            return Problem::respond($response, 409, self::NAME_TAKEN);
        }

        return $response->withJson($system ?? $existing);
    }

    /**
     * @param array<string,string> $args
     */
    #[OAS\Operation\Delete(
        path: '/admin/deck-systems/{id}',
        summary: 'Delete a deck system',
        tags: ['Admin · Deck Systems'],
        security: [new OAS\Security\Requirement(scheme: 'sessionCookie')],
        parameters: [
            new OAS\Parameter(name: 'id', in: 'path', required: true, schema: new OAS\Schema(type: 'integer')),
        ],
        responses: [
            new OAS\Response(response: 204, description: 'Deleted'),
            new OAS\Response(response: 404, description: 'Deck system not found'),
            new OAS\Response(response: 409, description: 'Decks use this deck system'),
        ]
    )]
    public function deleteDeckSystem(Request $request, Response $response, array $args): Response|ResponseInterface
    {
        $id = Input::id($args['id'] ?? null);

        if (!$this->deckSystems->delete($id)) {
            return $this->deckSystems->get($id) instanceof DeckSystem
                ? Problem::respond($response, 409, self::IN_USE)
                : Problem::respond($response, 404, 'Deck system not found');
        }

        return $response->withStatus(204);
    }
}
