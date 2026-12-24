<?php

namespace Routes\Internal;

use Psr\Http\Message\ResponseInterface;
use Routes\Problem;
use Slim\Http\ServerRequest as Request;
use Slim\Http\Response;
use Tarot\Repository\PendingSpreadRepository;
use Tarot\Repository\SpreadCategoryRepository;
use Tarot\Repository\SpreadRepository;
use Tarot\Exception\ApiException;
use Tarot\Exception\UnknownReferenceException;
use Tarot\Service\SpreadInput;
use Tarot\Structure\PendingSpread;
use Tarot\Structure\Spread;
use OpenApi\Spec as OAS;
use Tarot\Utility\Input;

/**
 * Public spreads, and the user submissions waiting to become one.
 */
class AdminSpreadController extends AbstractController
{
    private const string UNKNOWN_CATEGORY = 'Unknown spread category.';
    private const string NEEDS_POSITIONS = 'A spread needs at least one card position.';

    public function __construct(
        private readonly SpreadRepository $spreads,
        private readonly PendingSpreadRepository $pendingSpreads,
        private readonly SpreadCategoryRepository $categories,
    ) {}

    #[OAS\Operation\Get(
        path: '/admin/spreads',
        summary: 'List all public spreads',
        tags: ['Admin · Spreads'],
        security: [new OAS\Security\Requirement(scheme: 'sessionCookie')],
        responses: [
            new OAS\Response(
                response: 200,
                description: 'Array of spreads',
                content: new OAS\MediaType\Json(type: 'array', items: new OAS\Schema\Items(ref: '#/components/schemas/Spread'))
            ),
        ]
    )]
    public function getSpreads(Request $request, Response $response): Response|ResponseInterface
    {
        return $response->withJson($this->spreads->get());
    }

    /**
     * One spread for the admin editor: uncached, unlike GET /spreads/{id}, which
     * the browser keeps for five minutes and would hand back a spread as it was
     * before an edit.
     *
     * @param array<string,string> $args
     */
    #[OAS\Operation\Get(
        path: '/admin/spreads/{spread_id}',
        summary: 'Get a public spread',
        tags: ['Admin · Spreads'],
        security: [new OAS\Security\Requirement(scheme: 'sessionCookie')],
        parameters: [
            new OAS\Parameter(name: 'spread_id', in: 'path', required: true, schema: new OAS\Schema(type: 'integer')),
        ],
        responses: [
            new OAS\Response(
                response: 200,
                description: 'The spread',
                content: new OAS\MediaType\Json(ref: '#/components/schemas/Spread')
            ),
            new OAS\Response(response: 404, description: 'Spread not found'),
        ]
    )]
    public function getSpread(Request $request, Response $response, array $args): Response|ResponseInterface
    {
        $spread = $this->spreads->get(Input::id($args['spread_id'] ?? null));

        if (!($spread instanceof Spread)) {
            return Problem::respond($response, 404, 'Spread not found');
        }

        return $response->withJson($spread);
    }

    #[OAS\Operation\Post(
        path: '/admin/spreads',
        summary: 'Create a public spread',
        tags: ['Admin · Spreads'],
        security: [new OAS\Security\Requirement(scheme: 'sessionCookie')],
        requestBody: new OAS\RequestBody(
            required: true,
            content: new OAS\MediaType\Json(
                required: ['name', 'positions'],
                properties: [
                    new OAS\Property(property: 'name', schema: new OAS\Schema(type: 'string', maxLength: SpreadInput::NAME_MAX)),
                    new OAS\Property(property: 'description', schema: new OAS\Schema(description: 'Markdown.', type: 'string', nullable: true)),
                    new OAS\Property(property: 'positions', schema: new OAS\Schema(type: 'array', items: new OAS\Schema\Items(ref: '#/components/schemas/SpreadPositionInput'), maxItems: SpreadInput::POSITIONS_MAX, minItems: 1)),
                    new OAS\Property(property: 'category_id', schema: new OAS\Schema(description: 'Its library category; the first category when left out.', type: 'integer', nullable: true)),
                ]
            )
        ),
        responses: [
            new OAS\Response(
                response: 201,
                description: 'Created spread (card_count is the number of positions)',
                content: new OAS\MediaType\Json(ref: '#/components/schemas/Spread')
            ),
            new OAS\Response(response: 422, description: 'A name (of at most 200 characters) and 1 to 200 positions are required, a position is past a limit, or the category is unknown'),
        ]
    )]
    public function createSpread(Request $request, Response $response): Response|ResponseInterface
    {
        $params = $this->parsedBody($request);

        try {
            if (SpreadInput::name($params['name'] ?? null) === '') {
                return Problem::invalid($response, 'body.name', 'Name is required');
            }
            SpreadInput::description($params['description'] ?? null);
            SpreadInput::layout($params['positions'] ?? null, self::NEEDS_POSITIONS);

            return $this->knownCategory($params)
                ? $response->withJson($this->spreads->create($params), 201)
                : Problem::invalid($response, 'body.category_id', self::UNKNOWN_CATEGORY);
        } catch (ApiException $e) {
            return Problem::fromException($response, $e);
        } catch (UnknownReferenceException) {
            return Problem::invalid($response, 'body.category_id', self::UNKNOWN_CATEGORY);
        }
    }

    /**
     * @param array<string,string> $args
     */
    #[OAS\Operation\Put(
        path: '/admin/spreads/{spread_id}',
        summary: 'Update a public spread',
        tags: ['Admin · Spreads'],
        security: [new OAS\Security\Requirement(scheme: 'sessionCookie')],
        parameters: [
            new OAS\Parameter(name: 'spread_id', in: 'path', required: true, schema: new OAS\Schema(type: 'integer')),
        ],
        requestBody: new OAS\RequestBody(
            required: true,
            content: new OAS\MediaType\Json(
                properties: [
                    new OAS\Property(property: 'name', schema: new OAS\Schema(type: 'string', maxLength: SpreadInput::NAME_MAX)),
                    new OAS\Property(property: 'description', schema: new OAS\Schema(description: 'Markdown.', type: 'string', nullable: true)),
                    new OAS\Property(property: 'positions', schema: new OAS\Schema(type: 'array', items: new OAS\Schema\Items(ref: '#/components/schemas/SpreadPositionInput'), maxItems: SpreadInput::POSITIONS_MAX, minItems: 1)),
                    new OAS\Property(property: 'category_id', schema: new OAS\Schema(description: 'Move it to another library category.', type: 'integer', nullable: true)),
                ]
            )
        ),
        responses: [
            new OAS\Response(
                response: 200,
                description: 'Updated spread (card_count is the number of positions)',
                content: new OAS\MediaType\Json(ref: '#/components/schemas/Spread')
            ),
            new OAS\Response(response: 404, description: 'Spread not found'),
            new OAS\Response(response: 422, description: 'Name is required (a name sent blank, or one over 200 characters), no positions or more than 200, a position past a limit, an unknown category, or no field it can change'),
        ]
    )]
    public function updateSpread(Request $request, Response $response, array $args): Response|ResponseInterface
    {
        $spread_id = Input::id($args['spread_id'] ?? null);
        $params = $this->parsedBody($request);

        // A rename may not blank the name, any more than a create may leave it out.
        try {
            if (array_key_exists('name', $params) && SpreadInput::name($params['name']) === '') {
                return Problem::invalid($response, 'body.name', 'Name is required');
            }
            SpreadInput::description($params['description'] ?? null);
            if (array_key_exists('positions', $params)) {
                SpreadInput::layout($params['positions'], self::NEEDS_POSITIONS);
            }
            if (!$this->knownCategory($params)) {
                return Problem::invalid($response, 'body.category_id', self::UNKNOWN_CATEGORY);
            }

            $spread = $this->spreads->update($spread_id, $params);
        } catch (ApiException $e) {
            return Problem::fromException($response, $e);
        } catch (UnknownReferenceException) {
            return Problem::invalid($response, 'body.category_id', self::UNKNOWN_CATEGORY);
        }

        if ($spread === null) {
            // Nothing was written: no such spread, or no field a spread has.
            return $this->spreads->get($spread_id) instanceof Spread
                ? Problem::invalid($response, 'body', 'No changes provided.')
                : Problem::respond($response, 404, 'Spread not found');
        }

        return $response->withJson($spread);
    }

    /**
     * @param array<string,string> $args
     */
    #[OAS\Operation\Delete(
        path: '/admin/spreads/{spread_id}',
        summary: 'Delete a public spread (and any favorites of it)',
        tags: ['Admin · Spreads'],
        security: [new OAS\Security\Requirement(scheme: 'sessionCookie')],
        parameters: [
            new OAS\Parameter(name: 'spread_id', in: 'path', required: true, schema: new OAS\Schema(type: 'integer')),
        ],
        responses: [
            new OAS\Response(response: 204, description: 'Deleted'),
            new OAS\Response(response: 404, description: 'Spread not found'),
        ]
    )]
    public function deleteSpread(Request $request, Response $response, array $args): Response|ResponseInterface
    {
        if (!$this->spreads->delete(Input::id($args['spread_id'] ?? null))) {
            return Problem::respond($response, 404, 'Spread not found');
        }

        return $response->withStatus(204);
    }

    // ── Pending Spreads (user submissions) ──────────────────────

    #[OAS\Operation\Get(
        path: '/admin/pending-spreads',
        summary: 'List pending spread submissions',
        tags: ['Admin · Spreads'],
        security: [new OAS\Security\Requirement(scheme: 'sessionCookie')],
        responses: [
            new OAS\Response(
                response: 200,
                description: 'Pending spread submissions',
                content: new OAS\MediaType\Json(type: 'array', items: new OAS\Schema\Items(ref: '#/components/schemas/PendingSpread'))
            ),
        ]
    )]
    public function getPendingSpreads(Request $request, Response $response): Response|ResponseInterface
    {
        return $response->withJson($this->pendingSpreads->get());
    }

    /**
     * @param array<string,string> $args
     */
    #[OAS\Operation\Post(
        path: '/admin/pending-spreads/{pending_id}/approve',
        summary: 'Approve a pending spread submission',
        tags: ['Admin · Spreads'],
        security: [new OAS\Security\Requirement(scheme: 'sessionCookie')],
        parameters: [
            new OAS\Parameter(name: 'pending_id', in: 'path', required: true, schema: new OAS\Schema(type: 'integer')),
        ],
        requestBody: new OAS\RequestBody(
            required: false,
            content: new OAS\MediaType\Json(
                properties: [
                    new OAS\Property(property: 'category_id', schema: new OAS\Schema(description: 'The library category to publish it in; the first category when left out.', type: 'integer', nullable: true)),
                ]
            )
        ),
        responses: [
            new OAS\Response(
                response: 201,
                description: 'Approved spread',
                content: new OAS\MediaType\Json(ref: '#/components/schemas/Spread')
            ),
            new OAS\Response(response: 404, description: 'Pending spread not found: there was none, or it has been approved or rejected already'),
            new OAS\Response(response: 422, description: 'Unknown category'),
        ]
    )]
    public function approvePendingSpread(Request $request, Response $response, array $args): Response|ResponseInterface
    {
        $pending_id = Input::id($args['pending_id'] ?? null);

        if (!($this->pendingSpreads->get($pending_id) instanceof PendingSpread)) {
            return Problem::respond($response, 404, 'Pending spread not found');
        }

        $params = $this->parsedBody($request);
        if (!$this->knownCategory($params)) {
            return Problem::invalid($response, 'body.category_id', self::UNKNOWN_CATEGORY);
        }

        $categoryId = $params['category_id'] ?? null;
        try {
            $spread = $this->pendingSpreads->approve(
                $pending_id,
                $categoryId === null ? null : Input::id($categoryId)
            );
        } catch (UnknownReferenceException) {
            return Problem::invalid($response, 'body.category_id', self::UNKNOWN_CATEGORY);
        }

        if ($spread === null) {
            return Problem::respond($response, 404, 'Pending spread not found');
        }

        return $response->withJson($spread, 201);
    }

    /**
     * @param array<string,string> $args
     */
    #[OAS\Operation\Delete(
        path: '/admin/pending-spreads/{pending_id}',
        summary: 'Reject a pending spread submission',
        tags: ['Admin · Spreads'],
        security: [new OAS\Security\Requirement(scheme: 'sessionCookie')],
        parameters: [
            new OAS\Parameter(name: 'pending_id', in: 'path', required: true, schema: new OAS\Schema(type: 'integer')),
        ],
        responses: [
            new OAS\Response(response: 204, description: 'Rejected'),
            new OAS\Response(response: 404, description: 'Pending spread not found: there was none, or it has been approved or rejected already'),
        ]
    )]
    public function rejectPendingSpread(Request $request, Response $response, array $args): Response|ResponseInterface
    {
        if (!$this->pendingSpreads->reject(Input::id($args['pending_id'] ?? null))) {
            return Problem::respond($response, 404, 'Pending spread not found');
        }

        return $response->withStatus(204);
    }

    /**
     * A category_id left out (or null) is fine: the spread keeps its category,
     * or a new one goes into the first. One that is sent must exist.
     *
     * @param array<string,mixed> $params
     */
    private function knownCategory(array $params): bool
    {
        $categoryId = $params['category_id'] ?? null;
        if ($categoryId === null) {
            return true;
        }

        return $this->categories->find(Input::id($categoryId)) !== null;
    }
}
