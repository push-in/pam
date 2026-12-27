<?php

declare(strict_types=1);

namespace Nimbus\Mcp\Http;

use Pam\Http\Psr7\Factory;
use Pam\Http\Request;
use Pam\Http\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Converts the routed Nimbus request to the PSR-7 request the SDK transport reads, and the
 * SDK's PSR-7 response back onto the Nimbus response.
 *
 * @internal
 */
final readonly class PsrBridge
{
    public function __construct(private Factory $factory = new Factory())
    {
    }

    public function factory(): Factory
    {
        return $this->factory;
    }

    /**
     * The PSR-7 request, or null when the Host header is not one host name or address with an
     * optional port: the SDK compares the Origin with the URI built from it.
     */
    public function request(Request $request): ?ServerRequestInterface
    {
        $headers = $request->headers();
        $hosts = $headers['host'] ?? ['localhost'];
        $host = $hosts[0] ?? '';
        if (\count($hosts) !== 1 || preg_match('/^(?:\[[0-9A-Fa-f:.]+\]|[A-Za-z0-9.-]+)(?::[0-9]{1,5})?$/D', $host) !== 1) {
            return null;
        }
        $scheme = ($_SERVER['HTTPS'] ?? 'off') === 'on' ? 'https' : 'http';
        $query = $request->query();
        $uri = $scheme . '://' . $host . $request->path . ($query === [] ? '' : '?' . http_build_query($query));
        $psr = $this->factory->createServerRequest($request->method, $uri)
            ->withQueryParams($query)
            ->withBody($this->factory->createStream($request->body()));
        foreach ($headers as $name => $values) {
            $psr = $psr->withHeader($name, $values);
        }

        return $psr;
    }

    public function respond(ResponseInterface $psr, Response $response): Response
    {
        $response->status($psr->getStatusCode());
        foreach ($psr->getHeaders() as $name => $values) {
            foreach (array_values($values) as $index => $value) {
                $index === 0 ? $response->header((string) $name, $value) : $response->addHeader((string) $name, $value);
            }
        }
        $body = $psr->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }

        return $response->send($body->getContents());
    }
}
