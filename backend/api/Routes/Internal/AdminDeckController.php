<?php

namespace Routes\Internal;

use Psr\Http\Message\ResponseInterface;
use Routes\Problem;
use Slim\Http\ServerRequest as Request;
use Slim\Http\Response;
use Tarot\Exception\ApiException;
use Tarot\Exception\NameTakenException;
use Tarot\Exception\UnknownReferenceException;
use Tarot\Repository\DeckRepository;
use Tarot\Repository\SpecialCardRepository;
use Tarot\Service\CardImageService;
use Tarot\Service\DeckInput;
use Tarot\Structure\Deck;
use OpenApi\Spec as OAS;
use Tarot\Utility\Input;

/**
 * Decks: the approved list and pending submissions, create/approve/edit/delete,
 * the web images derived from each deck's scans, and the special (extra) cards
 * that belong to a deck.
 */
class AdminDeckController extends AbstractController
{
    private const string NAME_TAKEN = 'A deck with that name already exists';

    public function __construct(
        private readonly DeckRepository $decks,
        private readonly SpecialCardRepository $specialCards,
        private readonly CardImageService $cardImages,
    ) {}

    #[OAS\Operation\Get(
        path: '/admin/decks',
        summary: 'List all approved decks',
        tags: ['Admin · Decks'],
        security: [new OAS\Security\Requirement(scheme: 'sessionCookie')],
        responses: [
            new OAS\Response(
                response: 200,
                description: 'Array of decks',
                content: new OAS\MediaType\Json(type: 'array', items: new OAS\Schema\Items(ref: '#/components/schemas/Deck'))
            ),
        ]
    )]
    public function getDecks(Request $request, Response $response): Response|ResponseInterface
    {
        return $response->withJson($this->decks->getApproved());
    }

    #[OAS\Operation\Get(
        path: '/admin/decks/pending',
        summary: 'List decks awaiting approval',
        tags: ['Admin · Decks'],
        security: [new OAS\Security\Requirement(scheme: 'sessionCookie')],
        responses: [
            new OAS\Response(
                response: 200,
                description: 'Array of pending decks',
                content: new OAS\MediaType\Json(type: 'array', items: new OAS\Schema\Items(ref: '#/components/schemas/Deck'))
            ),
        ]
    )]
    public function getPendingDecks(Request $request, Response $response): Response|ResponseInterface
    {
        return $response->withJson($this->decks->getPending());
    }

    #[OAS\Operation\Post(
        path: '/admin/decks',
        summary: 'Create a deck',
        tags: ['Admin · Decks'],
        security: [new OAS\Security\Requirement(scheme: 'sessionCookie')],
        requestBody: new OAS\RequestBody(
            required: true,
            content: new OAS\MediaType\Json(
                required: ['name'],
                properties: [
                    new OAS\Property(property: 'name', schema: new OAS\Schema(type: 'string')),
                    new OAS\Property(property: 'artist', schema: new OAS\Schema(type: 'string', nullable: true)),
                    new OAS\Property(property: 'purchase_url', schema: new OAS\Schema(type: 'string', nullable: true)),
                    new OAS\Property(property: 'deck_system_id', schema: new OAS\Schema(description: 'The first system (1) when left out.', type: 'integer')),
                    new OAS\Property(property: 'additional_cards', schema: new OAS\Schema(type: 'integer', maximum: Deck::MAX_ADDITIONAL_CARDS, minimum: 0)),
                ]
            )
        ),
        responses: [
            new OAS\Response(
                response: 201,
                description: 'Created deck',
                content: new OAS\MediaType\Json(ref: '#/components/schemas/Deck')
            ),
            new OAS\Response(response: 409, description: 'A deck with that name already exists'),
            new OAS\Response(response: 422, description: 'Name is required, additional cards or a card aspect are out of range, or there is no such deck system'),
        ]
    )]
    public function createDeck(Request $request, Response $response): Response|ResponseInterface
    {
        try {
            // Admin-created decks are auto-approved but NOT auto-usable.
            $deck = $this->decks->create(
                ['approved' => true, 'usable' => false] + DeckInput::deck($this->parsedBody($request) + ['name' => ''])
            );
        } catch (ApiException $e) {
            return Problem::fromException($response, $e);
        } catch (UnknownReferenceException $e) {
            return Problem::invalid($response, 'body.deck_system_id', $e->getMessage());
        }

        // Null only when the name is taken (decks.name is UNIQUE).
        if ($deck === null) {
            return Problem::respond($response, 409, self::NAME_TAKEN);
        }

        return $response->withJson($deck, 201);
    }

    /**
     * @param array<string,string> $args
     */
    #[OAS\Operation\Post(
        path: '/admin/decks/{deck_id}/approve',
        summary: 'Approve a pending deck',
        tags: ['Admin · Decks'],
        security: [new OAS\Security\Requirement(scheme: 'sessionCookie')],
        parameters: [
            new OAS\Parameter(name: 'deck_id', in: 'path', required: true, schema: new OAS\Schema(type: 'integer')),
        ],
        responses: [
            new OAS\Response(
                response: 200,
                description: 'Approved deck',
                content: new OAS\MediaType\Json(ref: '#/components/schemas/Deck')
            ),
            new OAS\Response(response: 404, description: 'Deck not found'),
        ]
    )]
    public function approveDeck(Request $request, Response $response, array $args): Response|ResponseInterface
    {
        $deck_id = Input::id($args['deck_id'] ?? null);

        $deck = $this->decks->update($deck_id, ['approved' => true]);

        if ($deck === null) {
            return Problem::respond($response, 404, 'Deck not found');
        }

        return $response->withJson($deck);
    }

    // ── Card web images (display WebP + thumbnail, derived from the PNG scans) ──

    /**
     * @param array<string,string> $args
     */
    #[OAS\Operation\Post(
        path: '/admin/decks/{deck_id}/images',
        summary: 'Generate missing or stale web images (display WebP + thumbnail) for a deck',
        tags: ['Admin · Decks'],
        security: [new OAS\Security\Requirement(scheme: 'sessionCookie')],
        parameters: [
            new OAS\Parameter(name: 'deck_id', in: 'path', required: true, schema: new OAS\Schema(type: 'integer')),
        ],
        responses: [
            new OAS\Response(
                response: 200,
                description: 'Per-card counts: generated, skipped (already current), failed',
                content: new OAS\MediaType\Json(required: ['deck_id', 'generated', 'skipped', 'failed'], properties: [
                    new OAS\Property(property: 'deck_id', schema: new OAS\Schema(type: 'integer')),
                    new OAS\Property(property: 'generated', schema: new OAS\Schema(type: 'integer')),
                    new OAS\Property(property: 'skipped', schema: new OAS\Schema(type: 'integer')),
                    new OAS\Property(property: 'failed', schema: new OAS\Schema(type: 'integer')),
                ])
            ),
            new OAS\Response(response: 422, description: 'Invalid deck ID'),
        ]
    )]
    public function generateDeckImages(Request $request, Response $response, array $args): Response|ResponseInterface
    {
        // Full-size WebP encoding is ~0.3 s per card; a whole deck outlives the
        // default 30 s limit, and a closed tab mustn't abort it half-way.
        @set_time_limit(0);
        ignore_user_abort(true);

        $deck_id = Input::id($args['deck_id'] ?? null);
        if ($deck_id < 1) {
            return Problem::invalid($response, 'path.deck_id', 'Invalid deck ID');
        }

        return $response->withJson($this->cardImages->generateForDeck($deck_id));
    }

    /**
     * @param array<string,string> $args
     */
    #[OAS\Operation\Patch(
        path: '/admin/decks/{deck_id}',
        summary: 'Partially update a deck',
        tags: ['Admin · Decks'],
        security: [new OAS\Security\Requirement(scheme: 'sessionCookie')],
        parameters: [
            new OAS\Parameter(name: 'deck_id', in: 'path', required: true, schema: new OAS\Schema(type: 'integer')),
        ],
        requestBody: new OAS\RequestBody(
            required: true,
            description: 'Partial set of deck fields to update',
            content: new OAS\MediaType\Json(
                properties: [
                    new OAS\Property(property: 'name', schema: new OAS\Schema(type: 'string')),
                    new OAS\Property(property: 'artist', schema: new OAS\Schema(type: 'string', nullable: true)),
                    new OAS\Property(property: 'purchase_url', schema: new OAS\Schema(type: 'string', nullable: true)),
                    new OAS\Property(property: 'deck_system_id', schema: new OAS\Schema(type: 'integer')),
                    new OAS\Property(property: 'additional_cards', schema: new OAS\Schema(type: 'integer', maximum: Deck::MAX_ADDITIONAL_CARDS, minimum: 0)),
                    new OAS\Property(property: 'card_aspect_w', schema: new OAS\Schema(type: 'number', maximum: DeckInput::ASPECT_MAX, minimum: DeckInput::ASPECT_MIN)),
                    new OAS\Property(property: 'card_aspect_h', schema: new OAS\Schema(type: 'number', maximum: DeckInput::ASPECT_MAX, minimum: DeckInput::ASPECT_MIN)),
                    new OAS\Property(property: 'usable', schema: new OAS\Schema(type: 'boolean', nullable: true)),
                ]
            )
        ),
        responses: [
            new OAS\Response(
                response: 200,
                description: 'Updated deck',
                content: new OAS\MediaType\Json(ref: '#/components/schemas/Deck')
            ),
            new OAS\Response(response: 404, description: 'Deck not found'),
            new OAS\Response(response: 409, description: 'Another deck already has that name'),
            new OAS\Response(response: 422, description: 'Name is required (a name sent blank), additional cards or a card aspect are out of range, there is no such deck system, or no field it can change'),
        ]
    )]
    public function updateDeck(Request $request, Response $response, array $args): Response|ResponseInterface
    {
        $deck_id = Input::id($args['deck_id'] ?? null);

        try {
            $changes = DeckInput::deck($this->parsedBody($request));
            $deck    = $this->decks->update($deck_id, $changes);
        } catch (ApiException $e) {
            return Problem::fromException($response, $e);
        } catch (UnknownReferenceException $e) {
            return Problem::invalid($response, 'body.deck_system_id', $e->getMessage());
        } catch (NameTakenException) {
            return Problem::respond($response, 409, self::NAME_TAKEN);
        }

        if ($deck === null) {
            // Nothing was written: no such deck, or no field a deck has.
            return $this->decks->get($deck_id) instanceof Deck
                ? Problem::invalid($response, 'body', 'No changes provided.')
                : Problem::respond($response, 404, 'Deck not found');
        }

        // Enabling a deck (the `usable` field) creates its on-disk image folders.
        if (($changes['usable'] ?? false) === true) {
            $this->cardImages->ensureDeckFolders($deck->deck_id);
        }

        return $response->withJson($deck);
    }

    /**
     * @param array<string,string> $args
     */
    #[OAS\Operation\Delete(
        path: '/admin/decks/{deck_id}',
        summary: 'Delete a deck',
        tags: ['Admin · Decks'],
        security: [new OAS\Security\Requirement(scheme: 'sessionCookie')],
        parameters: [
            new OAS\Parameter(name: 'deck_id', in: 'path', required: true, schema: new OAS\Schema(type: 'integer')),
        ],
        responses: [
            new OAS\Response(response: 204, description: 'Deleted'),
            new OAS\Response(response: 404, description: 'Deck not found'),
        ]
    )]
    public function deleteDeck(Request $request, Response $response, array $args): Response|ResponseInterface
    {
        $deck_id = Input::id($args['deck_id'] ?? null);

        if (!$this->decks->delete($deck_id)) {
            return Problem::respond($response, 404, 'Deck not found');
        }

        return $response->withStatus(204);
    }

    // ── Special Cards (nested under their deck) ─────────────────

    /**
     * @param array<string,string> $args
     */
    #[OAS\Operation\Get(
        path: '/admin/decks/{deck_id}/special-cards',
        summary: 'List a deck\'s special cards',
        tags: ['Admin · Decks'],
        security: [new OAS\Security\Requirement(scheme: 'sessionCookie')],
        parameters: [
            new OAS\Parameter(name: 'deck_id', in: 'path', required: true, schema: new OAS\Schema(type: 'integer')),
        ],
        responses: [
            new OAS\Response(
                response: 200,
                description: 'Array of special cards',
                content: new OAS\MediaType\Json(type: 'array', items: new OAS\Schema\Items(ref: '#/components/schemas/SpecialCard'))
            ),
            new OAS\Response(response: 404, description: 'Deck not found'),
        ]
    )]
    public function getSpecialCards(Request $request, Response $response, array $args): Response|ResponseInterface
    {
        $deck_id = Input::id($args['deck_id'] ?? null);
        if (!($this->decks->get($deck_id) instanceof Deck)) {
            return Problem::respond($response, 404, 'Deck not found');
        }

        return $response->withJson($this->specialCards->getAll($deck_id));
    }

    /**
     * @param array<string,string> $args
     */
    #[OAS\Operation\Post(
        path: '/admin/decks/{deck_id}/special-cards',
        summary: 'Add a special card to a deck',
        tags: ['Admin · Decks'],
        security: [new OAS\Security\Requirement(scheme: 'sessionCookie')],
        parameters: [
            new OAS\Parameter(name: 'deck_id', in: 'path', required: true, schema: new OAS\Schema(type: 'integer')),
        ],
        requestBody: new OAS\RequestBody(
            required: true,
            content: new OAS\MediaType\Json(
                required: ['card_id', 'name'],
                properties: [
                    new OAS\Property(property: 'card_id', schema: new OAS\Schema(type: 'integer', maximum: Deck::MAX_CARD_ID, minimum: 1)),
                    new OAS\Property(property: 'name', schema: new OAS\Schema(type: 'string')),
                ]
            )
        ),
        responses: [
            new OAS\Response(
                response: 201,
                description: 'Created special card',
                content: new OAS\MediaType\Json(ref: '#/components/schemas/SpecialCard')
            ),
            new OAS\Response(response: 404, description: 'Deck not found'),
            new OAS\Response(response: 409, description: 'The deck already has a special card with that card_id'),
            new OAS\Response(response: 422, description: 'A card_id from 1 to 400 and a name are required'),
        ]
    )]
    public function createSpecialCard(Request $request, Response $response, array $args): Response|ResponseInterface
    {
        $deck_id = Input::id($args['deck_id'] ?? null);
        if (!($this->decks->get($deck_id) instanceof Deck)) {
            return Problem::respond($response, 404, 'Deck not found');
        }

        $params = $this->parsedBody($request);
        try {
            // The deck is identified by the path, not the body.
            $fields = ['deck_id' => $deck_id, 'card_id' => DeckInput::specialCardId($params)] + DeckInput::specialCard($params);
        } catch (ApiException $e) {
            return Problem::fromException($response, $e);
        }

        // Null only when the card_id is taken in this deck (its primary key).
        $card = $this->specialCards->create($fields);
        if ($card === null) {
            return Problem::respond($response, 409, 'This deck already has a special card with that card ID');
        }

        return $response->withJson($card, 201);
    }

    /**
     * @param array<string,string> $args
     */
    #[OAS\Operation\Put(
        path: '/admin/decks/{deck_id}/special-cards/{card_id}',
        summary: 'Update a special card',
        tags: ['Admin · Decks'],
        security: [new OAS\Security\Requirement(scheme: 'sessionCookie')],
        parameters: [
            new OAS\Parameter(name: 'deck_id', in: 'path', required: true, schema: new OAS\Schema(type: 'integer')),
            new OAS\Parameter(name: 'card_id', in: 'path', required: true, schema: new OAS\Schema(type: 'integer')),
        ],
        requestBody: new OAS\RequestBody(
            required: true,
            content: new OAS\MediaType\Json(
                required: ['name'],
                properties: [
                    new OAS\Property(property: 'name', schema: new OAS\Schema(type: 'string')),
                ]
            )
        ),
        responses: [
            new OAS\Response(
                response: 200,
                description: 'Updated special card',
                content: new OAS\MediaType\Json(ref: '#/components/schemas/SpecialCard')
            ),
            new OAS\Response(response: 404, description: 'Special card not found'),
            new OAS\Response(response: 422, description: 'Name is required'),
        ]
    )]
    public function updateSpecialCard(Request $request, Response $response, array $args): Response|ResponseInterface
    {
        $deck_id = Input::id($args['deck_id'] ?? null);
        $card_id = Input::id($args['card_id'] ?? null);

        if ($this->specialCards->get($deck_id, $card_id) === null) {
            return Problem::respond($response, 404, 'Special card not found');
        }

        try {
            $card = $this->specialCards->update($deck_id, $card_id, DeckInput::specialCard($this->parsedBody($request)));
        } catch (ApiException $e) {
            return Problem::fromException($response, $e);
        }

        if ($card === null) {
            return Problem::respond($response, 404, 'Special card not found');
        }

        return $response->withJson($card);
    }

    /**
     * @param array<string,string> $args
     */
    #[OAS\Operation\Delete(
        path: '/admin/decks/{deck_id}/special-cards/{card_id}',
        summary: 'Delete a special card',
        tags: ['Admin · Decks'],
        security: [new OAS\Security\Requirement(scheme: 'sessionCookie')],
        parameters: [
            new OAS\Parameter(name: 'deck_id', in: 'path', required: true, schema: new OAS\Schema(type: 'integer')),
            new OAS\Parameter(name: 'card_id', in: 'path', required: true, schema: new OAS\Schema(type: 'integer')),
        ],
        responses: [
            new OAS\Response(response: 204, description: 'Deleted'),
            new OAS\Response(response: 404, description: 'Special card not found'),
        ]
    )]
    public function deleteSpecialCard(Request $request, Response $response, array $args): Response|ResponseInterface
    {
        $deck_id = Input::id($args['deck_id'] ?? null);
        $card_id = Input::id($args['card_id'] ?? null);

        if (!$this->specialCards->delete($deck_id, $card_id)) {
            return Problem::respond($response, 404, 'Special card not found');
        }

        return $response->withStatus(204);
    }
}
