<?php

declare(strict_types=1);

namespace Nimbus\Notifications\Http;

/**
 * ext-curl transport with HTTP/2 (required by APNs). One handle is reused per worker,
 * so connections stay open between deliveries. curl blocks the worker while it waits.
 *
 * `HttpRequest::$resolve` pins the addresses with `CURLOPT_RESOLVE` for that request only: the
 * entry leaves curl's DNS cache on the next request, and a connection opened to other addresses
 * of the same host and port is not reused for it.
 */
final class CurlHttpClient implements HttpClient
{
    private const int MAXIMUM_RESPONSE_BYTES = 1_048_576;
    private const int MAXIMUM_TRACKED_PEERS = 64;

    private ?\CurlHandle $handle = null;
    /** @var array<string, true> "host:port" entries this handle added to curl's DNS cache. */
    private array $pinned = [];
    /** @var array<string, string> Addresses each "host:port" was last requested with ('' when not pinned). */
    private array $peers = [];

    public function __construct()
    {
        if (!extension_loaded('curl')) {
            throw new \LogicException('CurlHttpClient requires ext-curl.');
        }
    }

    public function send(HttpRequest $request): HttpResponse
    {
        $handle = $this->handle ??= curl_init() ?: throw new HttpTransportException('curl_init() failed.');
        curl_reset($handle);
        $headers = [];
        foreach ($request->headers as $name => $value) {
            $headers[] = "{$name}: {$value}";
        }
        $responseHeaders = [];
        $body = '';
        /** @var array<int, mixed> $options */
        $options = [
            CURLOPT_URL => $request->url,
            CURLOPT_CUSTOMREQUEST => $request->method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT_MS => (int) ceil($request->timeout * 1000),
            CURLOPT_CONNECTTIMEOUT_MS => (int) ceil(min($request->timeout, 10.0) * 1000),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_HTTP_VERSION => $request->http2 ? CURL_HTTP_VERSION_2_0 : CURL_HTTP_VERSION_1_1,
            CURLOPT_HEADERFUNCTION => static function (\CurlHandle $curl, string $line) use (&$responseHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function (\CurlHandle $curl, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > self::MAXIMUM_RESPONSE_BYTES) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ];
        $options += $this->resolveOptions($request);
        curl_setopt_array($handle, $options);
        if ($request->body !== '' || $request->method === 'POST') {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $request->body);
        }
        if (curl_exec($handle) === false) {
            throw new HttpTransportException('HTTP request failed: ' . curl_error($handle));
        }
        /** @var array<string, string> $responseHeaders */
        return new HttpResponse((int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $responseHeaders, $body);
    }

    /**
     * Drops the pins of the previous request and pins this one's addresses. A pinned request opens a
     * new connection unless the last request to its host and port used the same addresses, because
     * curl matches reusable connections by host name, not by address.
     *
     * @return array<int, mixed>
     */
    private function resolveOptions(HttpRequest $request): array
    {
        $entries = [];
        foreach (array_keys($this->pinned) as $key) {
            $entries[] = '-' . $key;
        }
        $this->pinned = [];
        $key = self::hostAndPort($request->url);
        $fresh = false;
        if ($key !== null) {
            $addresses = implode(',', array_map(
                static fn (string $address): string => str_contains($address, ':') ? "[{$address}]" : $address,
                $request->resolve,
            ));
            if ($addresses !== '') {
                $entries[] = "{$key}:{$addresses}";
                $this->pinned[$key] = true;
                $fresh = ($this->peers[$key] ?? null) !== $addresses;
            }
            if (count($this->peers) >= self::MAXIMUM_TRACKED_PEERS && !isset($this->peers[$key])) {
                $this->peers = [];
            }
            $this->peers[$key] = $addresses;
        }
        $options = [];
        if ($entries !== []) {
            $options[CURLOPT_RESOLVE] = $entries;
        }
        if ($fresh) {
            $options[CURLOPT_FRESH_CONNECT] = true;
        }
        return $options;
    }

    /** "host:port" of a URL whose host is a name, or null when it is an IP address. */
    private static function hostAndPort(string $url): ?string
    {
        $parts = parse_url($url);
        $host = is_array($parts) && is_string($parts['host'] ?? null) ? $parts['host'] : '';
        if ($host === '' || str_starts_with($host, '[') || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return null;
        }
        $port = is_int($parts['port'] ?? null) ? $parts['port'] : (($parts['scheme'] ?? '') === 'https' ? 443 : 80);
        return "{$host}:{$port}";
    }
}
