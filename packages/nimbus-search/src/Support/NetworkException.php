<?php

declare(strict_types=1);

namespace Nimbus\Search\Support;

use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;

/**
 * The search server could not be reached. The message names the host, never the API key.
 *
 * @internal
 */
final class NetworkException extends \RuntimeException implements NetworkExceptionInterface
{
    public function __construct(private readonly RequestInterface $request, \Throwable $previous)
    {
        parent::__construct('The search server ' . $request->getUri()->getHost() . ' could not be reached.', 0, $previous);
    }

    public function getRequest(): RequestInterface
    {
        return $this->request;
    }
}
