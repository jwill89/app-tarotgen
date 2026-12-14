<?php

namespace Routes\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Slim\Exception\HttpBadRequestException;

/**
 * Refuses a request whose form fields or query string aren't valid UTF-8, with
 * a 400. A JSON body can't be anything else (the decoder refuses it), but a form
 * or a query may carry any bytes, and SQLite stores them as they come: every
 * list that held such a value would then have to be repaired on its way out.
 *
 * Runs after the body is parsed, so one check covers every way of sending it.
 */
final class Utf8Input
{
    public function __invoke(Request $request, Handler $handler): ResponseInterface
    {
        $body = $request->getParsedBody();

        // For an array, names and values at every depth.
        if ((is_array($body) && !mb_check_encoding($body, 'UTF-8')) || !mb_check_encoding($request->getQueryParams(), 'UTF-8')) {
            throw new HttpBadRequestException($request, 'The request is not valid UTF-8 text.');
        }

        return $handler->handle($request);
    }
}
