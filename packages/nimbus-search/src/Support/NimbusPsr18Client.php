<?php

declare(strict_types=1);

namespace Nimbus\Search\Support;

use Nimbus\Http\Client\ConnectionException;
use Nimbus\Http\Client\Http;
use Pam\Http\Psr7\Factory;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * PSR-18 client over `Nimbus\Http\Client`, for the Meilisearch SDK: inside PAM a request only
 * suspends the current Fiber, and `Http::fake()` answers it in tests. No php-http discovery is
 * involved (a Nimbus app has no Guzzle or Nyholm).
 *
 * @internal
 */
final readonly class NimbusPsr18Client implements ClientInterface
{
    public function __construct(private float $timeout = 10.0, private Factory $factory = new Factory())
    {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $headers = [];
        foreach ($request->getHeaders() as $name => $values) {
            $headers[(string) $name] = implode(', ', $values);
        }
        $pending = Http::factory()->request()->timeout($this->timeout)->withHeaders($headers);
        $body = (string) $request->getBody();
        if ($body !== '') {
            $pending = $pending->withBody($body, $request->getHeaderLine('content-type') ?: 'application/json');
        }
        try {
            $answer = $pending->send($request->getMethod(), (string) $request->getUri());
        } catch (ConnectionException $failure) {
            throw new NetworkException($request, $failure);
        }
        $response = $this->factory->createResponse($answer->status())->withBody($this->factory->createStream($answer->body()));
        foreach ($answer->headers() as $name => $value) {
            $response = $response->withHeader((string) $name, $value);
        }

        return $response;
    }
}
