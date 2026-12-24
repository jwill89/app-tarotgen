<?php

namespace Routes\Internal;

use Psr\Http\Message\ResponseInterface;
use Routes\Problem;
use Routes\Middleware\AdminAuth;
use Slim\Http\ServerRequest as Request;
use Slim\Http\Response;
use Tarot\Exception\ApiException;
use Tarot\Exception\UnknownReferenceException;
use Tarot\Repository\DeckRepository;
use Tarot\Repository\DeckSystemRepository;
use Tarot\Repository\UserRepository;
use Tarot\Service\CardNameResolver;
use Tarot\Service\DeckInput;
use Tarot\Structure\Deck;
use Tarot\Structure\DeckSystem;
use Tarot\Utility\Input;
use Tarot\Utility\Session;
use OpenApi\Spec as OAS;

class DeckController extends AbstractController
{
    public function __construct(
        private readonly DeckRepository $decks,
        private readonly DeckSystemRepository $systems,
        private readonly CardNameResolver $cardNames,
        private readonly UserRepository $users,
        private readonly AdminAuth $admin,
    ) {}

    /**
     * @param array<string,string> $args
     */
    #[OAS\Operation\Get(
        path: '/decks',
        summary: 'List usable decks',
        tags: ['Decks'],
        responses: [
            new OAS\Response(
                response: 200,
                description: 'Array of usable decks',
                content: new OAS\MediaType\Json(type: 'array', items: new OAS\Schema\Items(ref: '#/components/schemas/Deck'))
            ),
        ]
    )]
    #[OAS\Operation\Get(
        path: '/decks/{deck_id}',
        summary: 'A single deck (one still awaiting approval only to an admin)',
        tags: ['Decks'],
        parameters: [
            new OAS\Parameter(name: 'deck_id', in: 'path', required: true, schema: new OAS\Schema(type: 'integer')),
        ],
        responses: [
            new OAS\Response(
                response: 200,
                description: 'The deck',
                content: new OAS\MediaType\Json(ref: '#/components/schemas/Deck')
            ),
            new OAS\Response(response: 404, description: 'InvalidDeckID: no such deck, or one awaiting approval and the viewer is not an admin'),
        ]
    )]
    public function getDeck(Request $request, Response $response, array $args): Response|ResponseInterface
    {
        $deck_id = $args['deck_id'] ?? null;

        // Public responses omit submitted_by: it's a user id, needed only by the
        // admin deck list (AdminDeckController), not by anyone browsing decks.
        if ($deck_id === null) {
            // Public listing: only usable decks
            $data = array_map(
                static fn(Deck $d): array => $d->jsonSerializeWithout('submitted_by'),
                $this->decks->getUsable()
            );

            return $this->cacheable($response->withJson($data), true);
        }

        $deck = $this->visibleDeck(Input::id($deck_id));
        if ($deck === null) {
            return Problem::respond($response, 404, 'InvalidDeckID');
        }

        return $this->cacheable($response->withJson($deck->jsonSerializeWithout('submitted_by')), $deck->approved);
    }

    /**
     * List every card available in a deck as {card_id, name}, so the custom
     * reading screen can offer a picker. Mirrors the reading engine's card
     * resolution.
     *
     * @param array<string,string> $args
     */
    #[OAS\Operation\Get(
        path: '/decks/{deck_id}/cards',
        summary: 'List every card available in a deck (for the custom-reading picker; a deck awaiting approval only to an admin)',
        tags: ['Decks'],
        parameters: [
            new OAS\Parameter(name: 'deck_id', in: 'path', required: true, schema: new OAS\Schema(type: 'integer')),
        ],
        responses: [
            new OAS\Response(
                response: 200,
                description: 'Array of {card_id, name}',
                content: new OAS\MediaType\Json(
                    type: 'array',
                    items: new OAS\Schema\Items(properties: [
                        new OAS\Property(property: 'card_id', schema: new OAS\Schema(type: 'integer')),
                        new OAS\Property(property: 'name', schema: new OAS\Schema(type: 'string')),
                    ])
                )
            ),
            new OAS\Response(response: 404, description: 'InvalidDeckID: no such deck, or one awaiting approval and the viewer is not an admin'),
        ]
    )]
    public function getDeckCards(Request $request, Response $response, array $args): Response|ResponseInterface
    {
        $deck = $this->visibleDeck(Input::id($args['deck_id'] ?? null));
        if ($deck === null) {
            return Problem::respond($response, 404, 'InvalidDeckID');
        }

        // Include extras so the user can place anything physically in the deck.
        $systemTotal = $deck->getEffectiveTotalCards();
        $available = max(1, $systemTotal + $deck->additional_cards);

        $names = $this->cardNames->resolve($deck, range(1, $available)); // card_id => name
        ksort($names);

        $cards = [];
        foreach ($names as $card_id => $name) {
            $cards[] = ['card_id' => $card_id, 'name' => $name];
        }

        return $this->cacheable($response->withJson($cards), $deck->approved);
    }

    #[OAS\Operation\Post(
        path: '/decks',
        summary: 'Submit a new deck for review (requires a signed-in user)',
        tags: ['Decks'],
        security: [new OAS\Security\Requirement(scheme: 'sessionCookie')],
        requestBody: new OAS\RequestBody(
            required: true,
            content: new OAS\MediaType\Json(
                required: ['name', 'artist'],
                properties: [
                    new OAS\Property(property: 'name', schema: new OAS\Schema(type: 'string')),
                    new OAS\Property(property: 'artist', schema: new OAS\Schema(type: 'string')),
                    new OAS\Property(property: 'purchase_url', schema: new OAS\Schema(type: 'string', nullable: true)),
                    new OAS\Property(property: 'deck_system_id', schema: new OAS\Schema(description: 'One of GET /deck-systems; the first system (1) when left out.', type: 'integer', nullable: true)),
                    new OAS\Property(property: 'additional_cards', schema: new OAS\Schema(type: 'integer', maximum: Deck::MAX_ADDITIONAL_CARDS, minimum: 0, nullable: true)),
                ]
            )
        ),
        responses: [
            new OAS\Response(
                response: 201,
                description: 'The created (unapproved) deck',
                content: new OAS\MediaType\Json(ref: '#/components/schemas/Deck')
            ),
            new OAS\Response(response: 401, description: 'Not authenticated'),
            new OAS\Response(response: 409, description: 'A deck with that name already exists'),
            new OAS\Response(response: 422, description: 'Name and artist are required, additional cards are outside 0 to 200, or there is no such deck system'),
        ]
    )]
    /**
     * Submit a new deck (requires a logged-in user). The deck is created
     * as unapproved (pending admin review).
     */
    public function submitDeck(Request $request, Response $response): Response|ResponseInterface
    {
        Session::start();

        // The account is re-checked, as UserAuth does: deleting an account leaves
        // its sessions behind, and they mustn't keep submitting.
        $userId = Session::userId();
        $user   = $userId === null ? null : $this->users->findById($userId);
        if ($user === null || !$user->is_active) {
            return Problem::respond($response, 401, 'Not authenticated');
        }

        $params = $this->parsedBody($request);

        $name   = trim(Input::string($params['name'] ?? null, 'body.name'));
        $artist = trim(Input::string($params['artist'] ?? null, 'body.artist'));

        if ($name === '' || $artist === '') {
            return Problem::respond(
                $response,
                422,
                'Name and Artist are required.',
                array_filter([
                    'body.name'   => $name === '' ? 'Name is required.' : '',
                    'body.artist' => $artist === '' ? 'Artist is required.' : '',
                ], static fn(string $message): bool => $message !== '')
            );
        }

        try {
            $fields = DeckInput::deck([
                'name'             => $name,
                'artist'           => $artist,
                'purchase_url'     => trim(Input::string($params['purchase_url'] ?? null, 'body.purchase_url')),
                'deck_system_id'   => $params['deck_system_id'] ?? 1,
                'additional_cards' => $params['additional_cards'] ?? 0,
                'approved'         => false,
                'usable'           => false,
            ]);

            // One still awaiting approval is as unknown to a visitor as none at all.
            $system = $this->systems->get($fields['deck_system_id']);
            if (!$system instanceof DeckSystem || (!$system->approved && !$user->is_admin)) {
                throw new UnknownReferenceException('There is no such deck system.');
            }

            $deck = $this->decks->create($fields + ['submitted_by' => $user->user_id]);
        } catch (ApiException $e) {
            return Problem::fromException($response, $e);
        } catch (UnknownReferenceException $e) {
            return Problem::invalid($response, 'body.deck_system_id', $e->getMessage());
        }

        // Null only when the name is taken (decks.name is UNIQUE).
        if ($deck === null) {
            return Problem::respond($response, 409, 'A deck with that name already exists.');
        }

        return $response->withJson($deck, 201);
    }

    /**
     * The deck a visitor may see by id: an approved one to anyone, one still
     * awaiting approval only to an admin. Anyone else gets null, answered as an
     * unknown id, so pending submissions can't be found by probing ids. The
     * admin check runs for a missing deck too: it can start a session (and send
     * its cookie), and the two answers must not differ even in that.
     */
    private function visibleDeck(int $deckId): ?Deck
    {
        $deck = $this->decks->get($deckId);
        if ($deck instanceof Deck && $deck->approved) {
            return $deck;
        }

        $isAdmin = $this->admin->sessionIsAdmin();

        return $deck instanceof Deck && $isAdmin ? $deck : null;
    }

    /**
     * Deck metadata changes rarely, so what anyone may see gets a short shared
     * cache. What only an admin may see must never be kept by a shared cache.
     */
    private function cacheable(ResponseInterface $response, bool $public): ResponseInterface
    {
        return $response->withHeader('Cache-Control', $public ? 'public, max-age=300' : 'private, no-store');
    }
}
