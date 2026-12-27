<?php

declare(strict_types=1);

namespace Nimbus\Tests\Mcp\Support;

use Nimbus\App;
use Pam\Http\Psr7\Factory;
use Pam\Http\Request;
use Pam\Http\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/** PSR-18 client that sends the SDK client's requests through App::handle() in process. */
final class InProcessHttpClient implements ClientInterface
{
    /** @var list<array{method: string, status: int}> */
    public array $exchanges = [];

    /** @param array<string, string> $headers added to every request */
    public function __construct(private readonly App $app, private readonly array $headers = [])
    {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $headers = [];
        foreach ($request->getHeaders() as $name => $values) {
            $headers[strtolower((string) $name)] = array_values($values);
        }
        foreach ($this->headers as $name => $value) {
            $headers[strtolower($name)] = [$value];
        }
        $headers['host'] ??= [$request->getUri()->getHost()];
        parse_str($request->getUri()->getQuery(), $query);
        $exported = $this->app->handle(
            new Request($request->getMethod(), $request->getUri()->getPath(), $query, $headers, (string) $request->getBody()),
            new Response(),
        )->export();
        $this->exchanges[] = ['method' => $request->getMethod(), 'status' => $exported['status']];
        $factory = new Factory();
        $response = $factory->createResponse($exported['status'])
            ->withBody($factory->createStream($exported['body'] . implode('', $exported['chunks'])));
        foreach ($exported['headers'] as $name => $values) {
            $response = $response->withHeader($name, $values);
        }

        return $response;
    }
}
