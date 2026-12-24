<?php

namespace Routes\Internal;

use Psr\Http\Message\ResponseInterface;
use Routes\Problem;
use Slim\Http\ServerRequest as Request;
use Slim\Http\Response;
use Tarot\Repository\CardReportRepository;
use Tarot\Repository\DeckRepository;
use Tarot\Service\CardImageService;
use Tarot\Structure\Deck;
use OpenApi\Spec as OAS;
use Tarot\Utility\Input;

/**
 * Card image problems reported from the lightbox, and their resolution.
 */
class AdminCardReportController extends AbstractController
{
    public function __construct(
        private readonly CardReportRepository $cardReports,
        private readonly DeckRepository $decks,
        private readonly CardImageService $cardImages,
    ) {}

    #[OAS\Operation\Get(
        path: '/admin/card-reports',
        summary: 'List reported cards with their reasons (open first; pass ?show_resolved=1 for all)',
        tags: ['Admin · Card Reports'],
        security: [new OAS\Security\Requirement(scheme: 'sessionCookie')],
        parameters: [
            new OAS\Parameter(
                name: 'show_resolved',
                in: 'query',
                required: false,
                description: 'Set to "1" to include resolved reports',
                schema: new OAS\Schema(type: 'string', enum: ['0', '1'])
            ),
        ],
        responses: [
            new OAS\Response(
                response: 200,
                description: 'Array of card reports',
                content: new OAS\MediaType\Json(type: 'array', items: new OAS\Schema\Items(ref: '#/components/schemas/CardReport'))
            ),
            new OAS\Response(response: 422, description: 'show_resolved is not 0 or 1'),
        ]
    )]
    public function getCardReports(Request $request, Response $response): Response|ResponseInterface
    {
        $asked = $request->getQueryParams()['show_resolved'] ?? '0';
        if (!in_array($asked, ['0', '1'], true)) {
            return Problem::invalid($response, 'query.show_resolved', 'show_resolved must be 0 or 1.');
        }

        return $response->withJson($this->cardReports->get($asked === '1'));
    }

    /**
     * @param array<string,string> $args
     */
    #[OAS\Operation\Patch(
        path: '/admin/card-reports/{report_id}',
        summary: 'Mark a card report resolved / reopened',
        tags: ['Admin · Card Reports'],
        security: [new OAS\Security\Requirement(scheme: 'sessionCookie')],
        parameters: [
            new OAS\Parameter(name: 'report_id', in: 'path', required: true, schema: new OAS\Schema(type: 'integer')),
        ],
        requestBody: new OAS\RequestBody(
            content: new OAS\MediaType\Json(properties: [new OAS\Property(property: 'resolved', schema: new OAS\Schema(description: 'Unchanged when left out or null.', type: 'boolean', nullable: true))])
        ),
        responses: [
            new OAS\Response(
                response: 200,
                description: 'Updated',
                content: new OAS\MediaType\Json(required: ['success'], properties: [new OAS\Property(property: 'success', schema: new OAS\Schema(type: 'boolean'))])
            ),
            new OAS\Response(response: 404, description: 'Report not found'),
            new OAS\Response(response: 422, description: 'Invalid report ID, or resolved is not true or false'),
        ]
    )]
    public function updateCardReport(Request $request, Response $response, array $args): Response|ResponseInterface
    {
        $reportId = Input::id($args['report_id'] ?? null);

        if ($reportId < 1) {
            return Problem::invalid($response, 'path.report_id', 'Invalid report ID');
        }

        if (!$this->cardReports->exists($reportId)) {
            return Problem::respond($response, 404, 'Report not found');
        }

        $params = $this->parsedBody($request);

        if (isset($params['resolved'])) {
            $this->cardReports->setResolved($reportId, Input::bool($params['resolved'], 'body.resolved'));
        }

        return $response->withJson(['success' => true]);
    }

    /**
     * The last step of fixing a reported card, once its new master scan is on
     * the server: rebuild that one card's web images and, only if that worked,
     * resolve the report. The images are rebuilt even when they look current,
     * since an upload may keep the old scan's timestamp.
     *
     * @param array<string,string> $args
     */
    #[OAS\Operation\Post(
        path: '/admin/card-reports/{report_id}/regenerate',
        summary: "Rebuild a reported card's web images from its replaced master scan, then resolve the report",
        tags: ['Admin · Card Reports'],
        security: [new OAS\Security\Requirement(scheme: 'sessionCookie')],
        parameters: [
            new OAS\Parameter(name: 'report_id', in: 'path', required: true, schema: new OAS\Schema(type: 'integer')),
        ],
        responses: [
            new OAS\Response(
                response: 200,
                description: 'Images rebuilt and the report resolved',
                content: new OAS\MediaType\Json(ref: '#/components/schemas/CardReport')
            ),
            new OAS\Response(response: 404, description: 'Report (or its deck) not found'),
            new OAS\Response(response: 409, description: 'Already resolved, or the card has no master scan on the server'),
            new OAS\Response(response: 422, description: 'Invalid report ID'),
            new OAS\Response(response: 500, description: 'The scan could not be turned into web images; the report stays open'),
        ]
    )]
    public function regenerateCard(Request $request, Response $response, array $args): Response|ResponseInterface
    {
        $reportId = Input::id($args['report_id'] ?? null);

        if ($reportId < 1) {
            return Problem::invalid($response, 'path.report_id', 'Invalid report ID');
        }

        $report = $this->cardReports->find($reportId);

        if ($report === null) {
            return Problem::respond($response, 404, 'Report not found');
        }

        // A report row can name a deck that is gone (rows written without the foreign key).
        if (!$this->decks->get($report->deck_id) instanceof Deck) {
            return Problem::respond($response, 404, 'Deck not found');
        }

        // Someone already closed it (another tab, a second click): resolving it
        // again would only move its date, so say so rather than claim a new fix.
        if ($report->resolved_at !== null) {
            return Problem::respond($response, 409, 'This report is already resolved.');
        }

        $scan = CardImageService::scanFileName($report->card_id);

        if (!$this->cardImages->hasScan($report->deck_id, $report->card_id)) {
            return Problem::respond(
                $response,
                409,
                "There is no master scan for this card on the server. Upload {$scan} to deck {$report->deck_id}'s folder, then try again."
            );
        }

        if (!$this->cardImages->regenerateCard($report->deck_id, $report->card_id)) {
            return Problem::respond(
                $response,
                500,
                "Couldn't make web images from {$scan}; is it a valid PNG? The report is still open."
            );
        }

        $this->cardReports->setResolved($reportId, true);

        // Deleting its deck in the meantime would have taken the report with it.
        $resolved = $this->cardReports->find($reportId);

        if ($resolved === null) {
            return Problem::respond($response, 404, 'Report not found');
        }

        return $response->withJson($resolved);
    }
}
