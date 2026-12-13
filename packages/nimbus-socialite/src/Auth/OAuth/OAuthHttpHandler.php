<?php

declare(strict_types=1);

namespace Nimbus\Auth\OAuth;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use GuzzleHttp\Psr7\Utils as PsrUtils;
use GuzzleHttp\Utils;
use Nimbus\Http\Client\ConnectionException;
use Nimbus\Http\Client\Http;
use Nimbus\Http\Client\HttpFake;
use Nimbus\Http\Client\OutgoingRequest;
use Nimbus\Http\Client\PamTransport;
use Nimbus\Http\Client\Transport;
use Psr\Http\Message\RequestInterface;

/**
 * Guzzle handler that sends the provider calls of league/oauth2-client through the Nimbus
 * HTTP client, so the code exchange and the profile request of a social login do not block
 * the PAM worker.
 *
 * league/oauth2-client talks to providers with Guzzle, whose handlers block the whole worker
 * inside PAM: every route of the application waits while a provider answers. Give the
 * provider the client of `OAuthHttpHandler::client()` instead:
 *
 * ```php
 * new Google([...], ['httpClient' => OAuthHttpHandler::client(['timeout' => 10])]);
 * ```
 *
 * The transport is the one of `Http::factory()` when it is the PAM runtime's client
 * (`PamTransport`, which suspends only the request Fiber) or the `Http::fake()` of a test.
 * Guzzle's default handler sends the request, as without this class, when the transport is
 * any other one (outside PAM) and when the request needs what the transport does not offer:
 * a proxy, a client certificate, a CA file in `verify`, a sink, a streamed response, progress
 * callbacks, HTTP/2 or a compressed response.
 *
 * Guzzle's middleware still runs above it: redirects, cookies and `http_errors` behave as
 * usual. A request without `timeout` gets 30 seconds, where Guzzle would wait forever.
 */
final class OAuthHttpHandler
{
    public const float DEFAULT_TIMEOUT = 30.0;

    /** Request options that the transport honours or that Guzzle's middleware applies before the handler. */
    private const array HANDLED_OPTIONS = [
        'allow_redirects', 'body', 'cookies', 'decode_content', 'expect', 'form_params', 'handler',
        'headers', 'http_errors', 'idn_conversion', 'json', 'multipart', 'protocols', 'query',
        'request_factory', 'response_factory', 'stream_factory', 'synchronous', 'uri_factory',
        'timeout', 'connect_timeout', 'read_timeout', 'verify', 'version',
    ];

    /** @var (callable(RequestInterface, array<array-key, mixed>): PromiseInterface)|null */
    private $fallback;

    /**
     * @param Transport|null $transport Sends every request; by default the transport of `Http::factory()`
     *     inside PAM or when faked, else Guzzle's default handler.
     * @param (callable(RequestInterface, array<array-key, mixed>): PromiseInterface)|null $fallback
     *     The handler of the requests this one does not send; by default `Utils::chooseHandler()`.
     */
    public function __construct(private readonly ?Transport $transport = null, ?callable $fallback = null)
    {
        $this->fallback = $fallback;
    }

    /**
     * A Guzzle client over this handler, for the `httpClient` collaborator of a provider.
     *
     * @param array<string, mixed> $config Guzzle client options (`timeout`, `headers`, ...); `handler` is replaced.
     */
    public static function client(array $config = [], ?Transport $transport = null): Client
    {
        $config['handler'] = HandlerStack::create(new self($transport));
        // @phpstan-ignore argument.type (Guzzle 8 types each option; they reach the client unchanged)
        return new Client($config);
    }

    /** @param array<array-key, mixed> $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $transport = $this->transport ?? self::detectedTransport();
        if ($transport === null || !self::transportCanSend($request, $options)) {
            return $this->fallback($request, $options);
        }
        $headers = [];
        foreach ($request->getHeaders() as $name => $values) {
            // The transport sends the whole body with its Content-Length: no chunked framing, and
            // no Expect: 100-continue, whose interim 100 it would take for the response
            if (!in_array(strtolower((string) $name), ['transfer-encoding', 'expect'], true)) {
                $headers[(string) $name] = implode(', ', $values);
            }
        }
        $timeout = self::timeout($options);
        $body = (string) $request->getBody();
        try {
            $outgoing = new OutgoingRequest(
                $request->getMethod(),
                (string) $request->getUri(),
                $headers,
                $body,
                $timeout,
                ($options['verify'] ?? true) !== false,
                // Guzzle's redirect middleware follows redirects, with its own limits
                0,
            );
            $response = $transport->send($outgoing);
        } catch (ConnectionException $failure) {
            return Create::rejectionFor(new ConnectException($failure->getMessage(), $request, $failure));
        } catch (\InvalidArgumentException) {
            // a request the transport refuses before sending it (credentials in the URL, a method
            // or header it does not accept): Guzzle's handler sends it as before, with the body
            // read above (a stream that cannot rewind is spent)
            return $this->fallback($request->withBody(PsrUtils::streamFor($body)), $options);
        }
        $responseHeaders = $response->headers();
        // the transport already removed the chunked framing from the body
        unset($responseHeaders['transfer-encoding']);
        return Create::promiseFor(new GuzzleResponse($response->status(), $responseHeaders, $response->body()));
    }

    /** @param array<array-key, mixed> $options */
    private function fallback(RequestInterface $request, array $options): PromiseInterface
    {
        $this->fallback ??= Utils::chooseHandler();
        return ($this->fallback)($request, $options);
    }

    private static function detectedTransport(): ?Transport
    {
        try {
            $transport = Http::factory()->transport();
        } catch (\LogicException) {
            return null; // outside PAM without symfony/http-client
        }
        // The PAM client suspends only the request Fiber, and a fake answers tests; any other
        // transport blocks like Guzzle's own handler, which keeps all of Guzzle's options
        return $transport instanceof PamTransport || $transport instanceof HttpFake ? $transport : null;
    }

    /** @param array<array-key, mixed> $options */
    private static function transportCanSend(RequestInterface $request, array $options): bool
    {
        foreach ($options as $name => $value) {
            if (
                $name !== 'auth'
                && !(is_string($name) && str_starts_with($name, '__')) // Guzzle's own bookkeeping (__redirect_count)
                && !in_array($name, self::HANDLED_OPTIONS, true)
                && !in_array($value, [null, false, [], 0, 0.0, ''], true)
            ) {
                return false; // proxy, cert, ssl_key, sink, stream, progress, on_headers, on_stats, delay, curl...
            }
        }
        // Basic credentials are a header by now; digest and NTLM need the curl handler
        $auth = $options['auth'] ?? null;
        $scheme = is_array($auth) ? ($auth[2] ?? 'basic') : 'basic';
        if (!is_string($scheme) || strtolower($scheme) !== 'basic') {
            return false;
        }
        if (isset($options['verify']) && !is_bool($options['verify'])) {
            return false; // a CA bundle path
        }
        $version = $options['version'] ?? '1.1';
        if (!is_scalar($version) || !in_array((string) $version, ['1.1', '1.0', '1'], true)) {
            return false; // the transport speaks HTTP/1.1 only
        }
        if (!in_array($request->getProtocolVersion(), ['1.1', '1.0'], true)) {
            return false;
        }
        $encoding = strtolower(trim($request->getHeaderLine('accept-encoding')));
        return in_array($encoding, ['', 'identity'], true)
            && in_array(strtolower($request->getUri()->getScheme()), ['http', 'https'], true);
    }

    /** @param array<array-key, mixed> $options */
    private static function timeout(array $options): float
    {
        $timeout = $options['timeout'] ?? 0;
        $timeout = is_numeric($timeout) ? (float) $timeout : 0.0;
        return $timeout > 0 ? min($timeout, 3600.0) : self::DEFAULT_TIMEOUT;
    }
}
