<?php

namespace Routes\Internal;

use Psr\Http\Message\ResponseInterface;
use Routes\Problem;
use Slim\Http\ServerRequest as Request;
use Slim\Http\Response;
use Tarot\Repository\ContactRepository;
use OpenApi\Spec as OAS;
use Tarot\Utility\Input;

/**
 * Messages sent through the public contact form.
 */
class AdminContactController extends AbstractController
{
    public function __construct(
        private readonly ContactRepository $contacts,
    ) {}

    #[OAS\Operation\Get(
        path: '/admin/contacts',
        summary: 'List submitted contact messages',
        tags: ['Admin · Contacts'],
        security: [new OAS\Security\Requirement(scheme: 'sessionCookie')],
        parameters: [
            new OAS\Parameter(
                name: 'show_read',
                in: 'query',
                required: false,
                description: 'Set to "1" to include already-read messages',
                schema: new OAS\Schema(type: 'string', enum: ['0', '1'])
            ),
        ],
        responses: [
            new OAS\Response(
                response: 200,
                description: 'Array of contacts',
                content: new OAS\MediaType\Json(type: 'array', items: new OAS\Schema\Items(ref: '#/components/schemas/Contact'))
            ),
            new OAS\Response(response: 422, description: 'show_read is not 0 or 1'),
        ]
    )]
    public function getContacts(Request $request, Response $response): Response|ResponseInterface
    {
        $asked = $request->getQueryParams()['show_read'] ?? '0';
        if (!in_array($asked, ['0', '1'], true)) {
            return Problem::invalid($response, 'query.show_read', 'show_read must be 0 or 1.');
        }

        return $response->withJson($this->contacts->get($asked === '1' ? null : true));
    }

    /**
     * Partial update of a contact message. The `is_read` flag is the only
     * editable field.
     *
     * @param array<string,string> $args
     */
    #[OAS\Operation\Patch(
        path: '/admin/contacts/{contact_id}',
        summary: 'Partially update a contact message',
        tags: ['Admin · Contacts'],
        security: [new OAS\Security\Requirement(scheme: 'sessionCookie')],
        parameters: [
            new OAS\Parameter(name: 'contact_id', in: 'path', required: true, schema: new OAS\Schema(type: 'integer')),
        ],
        requestBody: new OAS\RequestBody(
            content: new OAS\MediaType\Json(
                properties: [
                    new OAS\Property(property: 'is_read', schema: new OAS\Schema(description: 'Unchanged when left out or null.', type: 'boolean', nullable: true)),
                ]
            )
        ),
        responses: [
            new OAS\Response(
                response: 200,
                description: 'Updated',
                content: new OAS\MediaType\Json(
                    required: ['success'],
                    properties: [new OAS\Property(property: 'success', schema: new OAS\Schema(type: 'boolean'))]
                )
            ),
            new OAS\Response(response: 404, description: 'Contact not found'),
            new OAS\Response(response: 422, description: 'Invalid contact ID, or is_read is not true or false'),
        ]
    )]
    public function updateContact(Request $request, Response $response, array $args): Response|ResponseInterface
    {
        $contact_id = Input::id($args['contact_id'] ?? null);

        if ($contact_id < 1) {
            return Problem::invalid($response, 'path.contact_id', 'Invalid contact ID');
        }

        if (!$this->contacts->exists($contact_id)) {
            return Problem::respond($response, 404, 'Contact not found');
        }

        $params = $this->parsedBody($request);

        if (isset($params['is_read'])) {
            $this->contacts->markRead($contact_id, Input::bool($params['is_read'], 'body.is_read'));
        }

        return $response->withJson(['success' => true]);
    }
}
