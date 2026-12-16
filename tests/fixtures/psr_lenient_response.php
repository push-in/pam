<?php

declare(strict_types=1);

require_once __DIR__ . '/../../compat/composer-smoke/vendor/autoload.php';

use Pam\Http\Psr7\Stream;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;

/**
 * A PSR-7 response that validates nothing, like a hand-rolled one: the
 * runtime must not write what it is given as it is (board #637).
 */
final class LenientResponse implements ResponseInterface
{
    /** @param array<string, list<string>> $headers */
    public function __construct(private int $status, private array $headers, private StreamInterface $body)
    {
    }

    public function getProtocolVersion(): string { return '1.1'; }
    public function withProtocolVersion(string $version): static { return $this; }
    public function getHeaders(): array { return $this->headers; }
    public function hasHeader(string $name): bool { return isset($this->headers[$name]); }
    public function getHeader(string $name): array { return $this->headers[$name] ?? []; }
    public function getHeaderLine(string $name): string { return implode(', ', $this->getHeader($name)); }
    public function withHeader(string $name, $value): static
    {
        $clone = clone $this;
        $clone->headers[$name] = (array) $value;
        return $clone;
    }
    public function withAddedHeader(string $name, $value): static { return $this->withHeader($name, $value); }
    public function withoutHeader(string $name): static { return $this; }
    public function getBody(): StreamInterface { return $this->body; }
    public function withBody(StreamInterface $body): static { return $this; }
    public function getStatusCode(): int { return $this->status; }
    public function withStatus(int $code, string $reasonPhrase = ''): static
    {
        $clone = clone $this;
        $clone->status = $code;
        return $clone;
    }
    public function getReasonPhrase(): string { return ''; }
}

\Pam\Internal\Runtime::registerPsrHandler(static function (ServerRequestInterface $request): ResponseInterface {
    $next = (string) ($request->getQueryParams()['next'] ?? '/');
    return match ($request->getUri()->getPath()) {
        '/name' => new LenientResponse(200, ["X-A\r\nSet-Cookie: injected=1; x" => ['v']], new Stream('name')),
        '/name-lf' => new LenientResponse(200, ["X-A\n" => ['v']], new Stream('name-lf')),
        '/name-space' => new LenientResponse(200, ['X A' => ['v']], new Stream('name-space')),
        '/redirect' => new LenientResponse(302, ['Location' => [$next]], new Stream('')),
        '/value-nul' => new LenientResponse(302, ['Location' => ["/ok\0x"]], new Stream('')),
        // A numeric header name is a valid token, and PHP turns its array
        // key into an int (board #674).
        '/num' => (new \Pam\Http\Psr7\Response(200, [], 'num'))->withHeader('123', 'num'),
        '/num-lenient' => new LenientResponse(200, ['123' => ['num']], new Stream('num-lenient')),
        '/num-request' => new \Pam\Http\Psr7\Response(200, ['X-Seen' => $request->getHeaderLine('123')], 'num-request'),
        '/status' => new LenientResponse((int) ($request->getQueryParams()['s'] ?? 200), [], new Stream('status')),
        '/native-header' => (static function (): ResponseInterface {
            // header() refuses CR/LF itself; a name with a space it lets through.
            header('X Native: v');
            return new LenientResponse(200, [], new Stream('native-header'));
        })(),
        default => new LenientResponse(200, ['X-Fine' => ['yes'], 'Location' => ['/ok']], new Stream('fine')),
    };
});

\Pam\Http\Server::create(static fn ($request, $response) => $response->send('unused'))
    ->listen((int) getenv('PAM_TEST_PORT'), '127.0.0.1');
