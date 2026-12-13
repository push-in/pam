<?php

declare(strict_types=1);

namespace Nimbus\Notifications\Http;

/**
 * An outbound request of a notification channel.
 *
 * The method must be an RFC 9110 token, the URL must not hold control characters, and each header
 * name must be a token and each value free of CR, LF and NUL. Transports such as `CurlHttpClient`
 * write them to the wire as given, so a value with a line break would otherwise add a header (or a
 * body) the caller never set.
 */
final readonly class HttpRequest
{
    private const string TOKEN = '/^[A-Za-z0-9!#$%&\'*+.^_`|~-]+$/D';

    /**
     * @param array<string, string> $headers
     * @param list<string> $resolve IP addresses to connect to instead of resolving the URL host, so the
     *     transport reaches the addresses the caller checked (DNS pinning). `CurlHttpClient` applies them
     *     with `CURLOPT_RESOLVE`; transports that cannot pin an address ignore them. Unused when the URL
     *     host is an IP address.
     */
    public function __construct(
        public string $method,
        public string $url,
        public array $headers = [],
        public string $body = '',
        public float $timeout = 10.0,
        public bool $http2 = false,
        public array $resolve = [],
    ) {
        if (preg_match(self::TOKEN, $method) !== 1) {
            throw new \InvalidArgumentException('HTTP method is invalid.');
        }
        foreach ($headers as $name => $value) {
            // @phpstan-ignore function.alreadyNarrowedType (callers outside static analysis)
            if (preg_match(self::TOKEN, (string) $name) !== 1 || !is_string($value) || strpbrk($value, "\r\n\0") !== false) {
                throw new \InvalidArgumentException('HTTP header is invalid.');
            }
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            throw new \InvalidArgumentException('HTTP URL is invalid.');
        }
        if ($timeout <= 0 || $timeout > 300) {
            throw new \InvalidArgumentException('HTTP timeout must be between 0 and 300 seconds.');
        }
        $scheme = parse_url($url, PHP_URL_SCHEME);
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new \InvalidArgumentException('HTTP URL must use http or https.');
        }
        foreach ($resolve as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP) === false) {
                throw new \InvalidArgumentException('HTTP resolve entries must be IP addresses.');
            }
        }
    }

    /**
     * A copy with the header set, every other field kept as is. A header of the same name in another
     * case is replaced, so the request never carries the name twice. Decorators that add a header
     * (tracing, signing) use this instead of rebuilding the request, which would drop fields they do
     * not know about, such as `resolve`.
     *
     * @throws \InvalidArgumentException when the name is not a token or the value holds CR, LF or NUL
     */
    public function withHeader(string $name, string $value): self
    {
        $headers = [];
        foreach ($this->headers as $current => $currentValue) {
            if (strcasecmp((string) $current, $name) !== 0) {
                $headers[$current] = $currentValue;
            }
        }
        $headers[$name] = $value;

        return new self($this->method, $this->url, $headers, $this->body, $this->timeout, $this->http2, $this->resolve);
    }
}
