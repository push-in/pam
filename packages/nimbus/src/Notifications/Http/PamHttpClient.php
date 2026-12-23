<?php

declare(strict_types=1);

namespace Nimbus\Notifications\Http;

/**
 * The PAM runtime HTTP client: non-blocking inside request Fibers, HTTP/1.1 only.
 * HTTP/2 requests (APNs) go to the fallback client.
 *
 * A request's `resolve` addresses become the client's `connectTo` (PAM 2.2.43 and later), so it
 * connects to the addresses the caller checked while TLS still verifies the URL host. On an older
 * runtime, which cannot pin an address, such a request goes to the fallback client (curl pins with
 * `CURLOPT_RESOLVE`), or without one resolves the host as before.
 */
final class PamHttpClient implements HttpClient
{
    /** @var array<string, \Pam\Http\Client> */
    private array $clients = [];

    private static ?bool $pins = null;

    public function __construct(private readonly ?HttpClient $http2 = null)
    {
        if (!class_exists(\Pam\Http\Client::class)) {
            throw new \LogicException('PamHttpClient requires the PAM runtime.');
        }
    }

    public function send(HttpRequest $request): HttpResponse
    {
        if ($request->http2) {
            if ($this->http2 === null) {
                throw new \LogicException('The PAM HTTP client does not speak HTTP/2; configure a fallback client.');
            }
            return $this->http2->send($request);
        }
        $connectTo = $request->resolve === [] ? null : $request->resolve;
        if ($connectTo !== null && !self::pinsAddresses()) {
            if ($this->http2 !== null) {
                return $this->http2->send($request);
            }
            $connectTo = null;
        }
        $key = 't' . sprintf('%.3F', $request->timeout);
        $client = $this->clients[$key] ??= new \Pam\Http\Client(timeout: $request->timeout, maxResponseBytes: 1_048_576, maxRedirects: 0);
        try {
            $response = $connectTo === null
                ? $client->request($request->method, $request->url, $request->headers, $request->body)
                : $client->request($request->method, $request->url, $request->headers, $request->body, connectTo: $connectTo);
        } catch (\InvalidArgumentException $invalid) {
            throw $invalid;
        } catch (\Throwable $failure) {
            throw new HttpTransportException('HTTP request failed: ' . $failure->getMessage(), 0, $failure);
        }
        $headers = [];
        foreach ($response->headers as $name => $values) {
            $headers[$name] = implode(', ', $values);
        }
        return new HttpResponse($response->status, $headers, $response->body);
    }

    /** Whether the runtime's `Pam\Http\Client` connects to given addresses (`connectTo`, PAM 2.2.43). */
    public static function pinsAddresses(): bool
    {
        if (self::$pins === null) {
            self::$pins = false;
            if (class_exists(\Pam\Http\Client::class)) {
                foreach ((new \ReflectionMethod(\Pam\Http\Client::class, 'request'))->getParameters() as $parameter) {
                    self::$pins = self::$pins || $parameter->getName() === 'connectTo';
                }
            }
        }

        return self::$pins;
    }
}
