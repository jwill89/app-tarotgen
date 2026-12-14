<?php

namespace Routes;

use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;

/**
 * The response every controller gets. Its JSON shows a replacement character
 * (U+FFFD) where a stored text isn't valid UTF-8: one damaged row can't take
 * down the list it is in, or the admin page that would delete it.
 */
final class ApiResponse extends Response
{
    /** @param mixed $data */
    #[\Override]
    public function withJson($data, ?int $status = null, int $options = 0, int $depth = 512): ResponseInterface
    {
        return parent::withJson($data, $status, $options | JSON_INVALID_UTF8_SUBSTITUTE, $depth);
    }
}
