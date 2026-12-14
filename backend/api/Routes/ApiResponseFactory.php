<?php

namespace Routes;

use Psr\Http\Message\ResponseInterface;
use Slim\Http\Factory\DecoratedResponseFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\StreamFactory;

/** Makes the app's responses: slim/http's, as an {@see ApiResponse}. */
final class ApiResponseFactory extends DecoratedResponseFactory
{
    public function __construct()
    {
        parent::__construct(new ResponseFactory(), new StreamFactory());
    }

    #[\Override]
    public function createResponse(int $code = 200, string $reasonPhrase = ''): ResponseInterface
    {
        return new ApiResponse($this->responseFactory->createResponse($code, $reasonPhrase), $this->streamFactory);
    }
}
