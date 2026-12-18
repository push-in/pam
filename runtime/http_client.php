<?php

declare(strict_types=1);

namespace Pam\Http {
    use Pam\Async\CancellationToken;

    final readonly class ClientResponse
    {
        /** @param array<string, list<string>> $headers */
        public function __construct(
            public int $status,
            #[\SensitiveParameter] public array $headers,
            #[\SensitiveParameter] public string $body,
        ) {
        }

        public function header(string $name, ?string $default = null): ?string
        {
            $values = $this->headers[strtolower($name)] ?? [];
            return $values === [] ? $default : implode(', ', $values);
        }

        public function json(): mixed
        {
            try {
                return json_decode($this->body, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $error) {
                // Thrown from here, not from json_decode(), whose frame
                // would carry the body in the trace arguments (#848).
                throw new \JsonException($error->getMessage(), $error->getCode());
            }
        }

        /** @return \Generator<int, string> */
        public function serverSentEvents(): \Generator
        {
            $data = [];
            foreach (preg_split('/\R/u', $this->body) ?: [] as $line) {
                if ($line === '') {
                    if ($data !== []) {
                        yield implode("\n", $data);
                        $data = [];
                    }
                    continue;
                }
                if (str_starts_with($line, 'data:')) {
                    $data[] = ltrim(substr($line, 5));
                }
            }
            if ($data !== []) {
                yield implode("\n", $data);
            }
        }
    }

    final class Client
    {
        public function __construct(
            private readonly float $timeout = 30.0,
            private readonly int $maxResponseBytes = 16 * 1024 * 1024,
            private readonly int $maxHeaderBytes = 64 * 1024,
            private readonly int $maxRedirects = 5,
            private readonly bool $verifyTls = true,
        ) {
            if ($timeout <= 0 || $maxResponseBytes < 1 || $maxHeaderBytes < 1 || $maxRedirects < 0) {
                throw new \InvalidArgumentException('HTTP client limits must be positive.');
            }
        }

        /**
         * @param array<string, string|list<string>> $headers
         * @param list<string>|null $connectTo see request()
         */
        public function get(
            #[\SensitiveParameter] string $url,
            #[\SensitiveParameter] array $headers = [],
            ?CancellationToken $cancellation = null,
            ?array $connectTo = null,
        ): ClientResponse {
            return $this->request('GET', $url, $headers, cancellation: $cancellation, connectTo: $connectTo);
        }

        /**
         * @param array<string, string|list<string>> $headers
         * @param list<string>|null $connectTo see request()
         */
        public function post(
            #[\SensitiveParameter] string $url,
            #[\SensitiveParameter] string $body = '',
            #[\SensitiveParameter] array $headers = [],
            ?CancellationToken $cancellation = null,
            ?array $connectTo = null,
        ): ClientResponse {
            return $this->request('POST', $url, $headers, $body, $cancellation, $connectTo);
        }

        /**
         * @param array<string, string|list<string>> $headers
         * @param list<string>|null $connectTo IP addresses (IPv4, or IPv6 with or without brackets)
         *     to connect to instead of resolving the URL host, tried in order until one accepts the
         *     connection, each with an even share of the time left: the addresses the caller
         *     already checked (DNS pinning, like curl's CURLOPT_RESOLVE). TLS still verifies the certificate against the URL host, which also
         *     stays the SNI name and the Host header. A redirect to another host is not followed:
         *     the 3xx response is returned, as when maxRedirects is reached. One to the same host,
         *     on any port, is followed and keeps the addresses.
         */
        public function request(
            string $method,
            #[\SensitiveParameter] string $url,
            #[\SensitiveParameter] array $headers = [],
            #[\SensitiveParameter] string $body = '',
            ?CancellationToken $cancellation = null,
            ?array $connectTo = null,
        ): ClientResponse {
            $method = strtoupper($method);
            if (!preg_match('/^[A-Z!#$%&\'*+.^_`|~-]+$/D', $method)) {
                throw new \InvalidArgumentException('HTTP method is invalid.');
            }
            self::refuseIntKeys($headers);
            $addresses = $connectTo === null ? null : self::connectAddresses($connectTo);
            $deadline = microtime(true) + $this->timeout;
            $redirects = 0;
            do {
                $response = $this->send($method, $url, $headers, $body, $deadline, $cancellation, $addresses);
                $location = $response->header('location');
                if (
                    $location === null
                    || !in_array($response->status, [301, 302, 303, 307, 308], true)
                    || $redirects >= $this->maxRedirects
                ) {
                    return $response;
                }
                $nextUrl = self::resolveUrl($url, $location);
                if ($addresses !== null && self::host($url) !== self::host($nextUrl)) {
                    // The pinned addresses were checked for the first host
                    // only. Resolving the new one would let the server the
                    // caller vetted send it anywhere (169.254.169.254,
                    // 127.0.0.1), so the redirect is handed back as is, as
                    // when maxRedirects is reached.
                    return $response;
                }
                if (self::origin($url) !== self::origin($nextUrl)) {
                    // Another scheme, host or port (an https -> http downgrade
                    // included): the caller's credentials and Host were for
                    // the first origin only, as in curl >= 7.83 and Guzzle >= 7.4.5.
                    $headers = self::withoutHeaders($headers, ['authorization', 'proxy-authorization', 'cookie', 'host']);
                }
                if ($response->status === 303 || ($method === 'POST' && in_array($response->status, [301, 302], true))) {
                    $method = 'GET';
                    $body = '';
                    // The body is dropped, so are the headers that described it.
                    $headers = self::withoutHeaders($headers, ['content-type', 'content-length', 'content-encoding', 'transfer-encoding']);
                }
                $url = $nextUrl;
                ++$redirects;
            } while (true);
        }

        private static function host(#[\SensitiveParameter] string $url): string
        {
            $host = parse_url($url, PHP_URL_HOST);

            return is_string($host) ? strtolower($host) : '';
        }

        /**
         * The connectTo entries as connect() addresses: IPv6 in brackets, nothing but IP literals.
         *
         * @param array<array-key, mixed> $connectTo
         * @return non-empty-list<string>
         */
        private static function connectAddresses(array $connectTo): array
        {
            $addresses = [];
            foreach ($connectTo as $entry) {
                $address = is_string($entry) && str_starts_with($entry, '[') && str_ends_with($entry, ']')
                    ? substr($entry, 1, -1)
                    : $entry;
                if (!is_string($address) || filter_var($address, FILTER_VALIDATE_IP) === false) {
                    throw new \InvalidArgumentException('HTTP connectTo entries must be IP addresses.');
                }
                $addresses[] = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false ? $address : "[{$address}]";
            }
            if ($addresses === []) {
                // An empty list would fall back to DNS, the very lookup the caller pinned away.
                throw new \InvalidArgumentException('HTTP connectTo needs at least one IP address.');
            }

            return $addresses;
        }

        /** Scheme, lowercase host and effective port: what a redirect may not change and keep credentials. */
        private static function origin(#[\SensitiveParameter] string $url): string
        {
            $parts = parse_url($url);
            if (!is_array($parts)) {
                return '';
            }
            $scheme = strtolower(is_string($parts['scheme'] ?? null) ? $parts['scheme'] : '');
            $host = strtolower(is_string($parts['host'] ?? null) ? $parts['host'] : '');
            $port = is_int($parts['port'] ?? null) ? $parts['port'] : ($scheme === 'https' ? 443 : 80);

            return "{$scheme}://{$host}:{$port}";
        }

        /**
         * @param array<string, string|list<string>> $headers
         * @param list<string> $names lowercase
         * @return array<string, string|list<string>>
         */
        private static function withoutHeaders(#[\SensitiveParameter] array $headers, array $names): array
        {
            foreach (array_keys($headers) as $name) {
                if (in_array(strtolower($name), $names, true)) {
                    unset($headers[$name]);
                }
            }

            return $headers;
        }

        /**
         * @param array<string, string|list<string>> $headers
         * @param non-empty-list<string>|null $addresses connect() addresses; null: the URL host
         */
        private function send(
            string $method,
            #[\SensitiveParameter] string $url,
            #[\SensitiveParameter] array $headers,
            #[\SensitiveParameter] string $body,
            float $deadline,
            ?CancellationToken $cancellation,
            ?array $addresses = null,
        ): ClientResponse {
            $parts = parse_url($url);
            if (!is_array($parts)) {
                throw new \InvalidArgumentException('HTTP URL is invalid.');
            }
            $scheme = strtolower(is_string($parts['scheme'] ?? null) ? $parts['scheme'] : '');
            $host = is_string($parts['host'] ?? null) ? $parts['host'] : '';
            if (
                !in_array($scheme, ['http', 'https'], true)
                || $host === ''
                || isset($parts['user'])
                || isset($parts['pass'])
            ) {
                throw new \InvalidArgumentException('Only valid http and https URLs are supported.');
            }
            $peerName = str_starts_with($host, '[') && str_ends_with($host, ']')
                ? substr($host, 1, -1)
                : $host;
            if (
                filter_var($peerName, FILTER_VALIDATE_IP) === false
                && filter_var($peerName, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            ) {
                throw new \InvalidArgumentException('HTTP URL host is invalid.');
            }
            $tls = $scheme === 'https';
            $port = is_int($parts['port'] ?? null) ? $parts['port'] : ($tls ? 443 : 80);
            $target = (is_string($parts['path'] ?? null) && $parts['path'] !== '') ? $parts['path'] : '/';
            if (is_string($parts['query'] ?? null) && $parts['query'] !== '') {
                $target .= '?' . $parts['query'];
            }
            if (preg_match('/[\x00-\x20\x7f]/', $target)) {
                throw new \InvalidArgumentException('HTTP request target contains invalid control characters.');
            }
            $context = ['ssl' => [
                'peer_name' => $peerName,
                'verify_peer' => $this->verifyTls,
                'verify_peer_name' => $this->verifyTls,
                'allow_self_signed' => !$this->verifyTls,
                'SNI_enabled' => true,
            ]];
            $stream = self::connect($addresses ?? [$host], $port, $tls, $context, $deadline, $cancellation);
            try {
                $normalized = self::normalizeHeaders($headers);
                $normalized['host'] ??= [$host . (($tls && $port === 443) || (!$tls && $port === 80) ? '' : ":{$port}")];
                $normalized['connection'] = ['close'];
                $normalized['accept-encoding'] ??= ['identity'];
                $normalized['user-agent'] ??= ['Pam/' . (getenv('PAM_VERSION') ?: 'dev')];
                if ($body !== '') {
                    $normalized['content-length'] = [(string) strlen($body)];
                }
                $request = "{$method} {$target} HTTP/1.1\r\n";
                foreach ($normalized as $name => $values) {
                    foreach ($values as $value) {
                        $request .= $name . ': ' . $value . "\r\n";
                    }
                }
                $request .= "\r\n" . $body;
                \Pam\Async\write($stream, $request, self::remaining($deadline), $cancellation);

                $raw = '';
                $headerEnd = false;
                while ($headerEnd === false) {
                    if (strlen($raw) > $this->maxHeaderBytes) {
                        throw new \RuntimeException('HTTP response headers exceed the configured limit.');
                    }
                    $chunk = \Pam\Async\read($stream, 8192, self::remaining($deadline), $cancellation);
                    if ($chunk === '' && feof($stream)) {
                        throw new \RuntimeException('HTTP peer closed before sending complete headers.');
                    }
                    $raw .= $chunk;
                    $headerEnd = strpos($raw, "\r\n\r\n");
                }
                $head = substr($raw, 0, $headerEnd);
                $responseBody = substr($raw, $headerEnd + 4);
                [$status, $responseHeaders] = self::parseHead($head);
                while (!feof($stream)) {
                    $chunk = \Pam\Async\read($stream, 64 * 1024, self::remaining($deadline), $cancellation);
                    if ($chunk === '' && feof($stream)) {
                        break;
                    }
                    $responseBody .= $chunk;
                    if (strlen($responseBody) > $this->maxResponseBytes + 1024) {
                        throw new \RuntimeException('HTTP response body exceeds the configured limit.');
                    }
                }
                if (str_contains(strtolower(implode(', ', $responseHeaders['transfer-encoding'] ?? [])), 'chunked')) {
                    $responseBody = self::decodeChunked($responseBody);
                } elseif (isset($responseHeaders['content-length'])) {
                    $contentLengths = array_values(array_unique($responseHeaders['content-length']));
                    if (
                        count($contentLengths) !== 1
                        || !ctype_digit($contentLengths[0])
                        || (int) $contentLengths[0] !== strlen($responseBody)
                    ) {
                        throw new \RuntimeException('HTTP response Content-Length is invalid or ambiguous.');
                    }
                }
                if (strlen($responseBody) > $this->maxResponseBytes) {
                    throw new \RuntimeException('HTTP response body exceeds the configured limit.');
                }
                return new ClientResponse($status, $responseHeaders, $responseBody);
            } finally {
                fclose($stream);
            }
        }

        /**
         * Names are string keys. An int key is either a curl-style line (['Authorization: Bearer t'],
         * or $headers[] = '…' appended to a keyed array, which takes the next free int index) or a
         * numeric name such as '123' (PHP stores it as an int). The two cannot be told apart, and a
         * line sent as "124: Authorization: …" would escape the cross-host redirect check, so every
         * int key is refused before anything reaches the network (board #816).
         *
         * @param array<array-key, mixed> $headers
         */
        private static function refuseIntKeys(#[\SensitiveParameter] array $headers): void
        {
            foreach (array_keys($headers) as $name) {
                if (is_int($name)) {
                    throw new \InvalidArgumentException("HTTP headers must be keyed by name, not a list of 'Name: value' lines; numeric header names are not supported.");
                }
            }
        }

        /**
         * @param array<array-key, mixed> $headers
         * @return array<string, list<string>>
         */
        private static function normalizeHeaders(#[\SensitiveParameter] array $headers): array
        {
            /** @var array<string, list<string>> $result */
            $result = [];
            foreach ($headers as $name => $values) {
                if (!is_string($name)) {
                    throw new \InvalidArgumentException('HTTP header names must be strings.');
                }
                $name = strtolower($name);
                if (!preg_match('/^[a-z0-9!#$%&\'*+.^_`|~-]+$/D', $name)) {
                    throw new \InvalidArgumentException('HTTP header name is invalid.');
                }
                foreach (is_array($values) ? $values : [$values] as $value) {
                    if (!is_string($value) || str_contains($value, "\r") || str_contains($value, "\n")) {
                        throw new \InvalidArgumentException('HTTP header value is invalid.');
                    }
                    $result[$name][] = $value;
                }
            }
            return $result;
        }

        /** @return array{int, array<string, list<string>>} */
        private static function parseHead(#[\SensitiveParameter] string $head): array
        {
            $lines = explode("\r\n", $head);
            $statusLine = array_shift($lines);
            if (!preg_match('/^HTTP\/\d(?:\.\d)?\s+(\d{3})(?:\s|$)/D', $statusLine, $match)) {
                throw new \RuntimeException('HTTP response status line is invalid.');
            }
            $headers = [];
            foreach ($lines as $line) {
                if (!str_contains($line, ':')) {
                    throw new \RuntimeException('HTTP response header is invalid.');
                }
                [$name, $value] = explode(':', $line, 2);
                $name = strtolower(trim($name));
                $value = trim($value, " \t");
                if (
                    !preg_match('/^[a-z0-9!#$%&\'*+.^_`|~-]+$/D', $name)
                    || preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $value)
                ) {
                    throw new \RuntimeException('HTTP response header is invalid.');
                }
                $headers[$name][] = $value;
            }
            return [(int) $match[1], $headers];
        }

        private static function decodeChunked(#[\SensitiveParameter] string $body): string
        {
            $decoded = '';
            $offset = 0;
            while (true) {
                $lineEnd = strpos($body, "\r\n", $offset);
                if ($lineEnd === false) {
                    throw new \RuntimeException('Chunked HTTP response is truncated.');
                }
                $sizeLine = explode(';', substr($body, $offset, $lineEnd - $offset), 2)[0];
                if ($sizeLine === '' || !ctype_xdigit($sizeLine)) {
                    throw new \RuntimeException('Chunked HTTP response contains an invalid size.');
                }
                $size = hexdec($sizeLine);
                $offset = $lineEnd + 2;
                if ($size === 0) {
                    return $decoded;
                }
                if (!is_int($size) || strlen($body) < $offset + $size + 2) {
                    throw new \RuntimeException('Chunked HTTP response is truncated.');
                }
                $decoded .= substr($body, $offset, $size);
                if (substr($body, $offset + $size, 2) !== "\r\n") {
                    throw new \RuntimeException('Chunked HTTP response has an invalid delimiter.');
                }
                $offset += $size + 2;
            }
        }

        /**
         * The first address that accepts the connection (and the TLS handshake); the next one is
         * tried while time is left and nobody cancelled. Each address gets an even share of the
         * time left (the last one all of it), so a silent address does not starve the others.
         * connect() is asynchronous, so a refused plain connection only shows when the stream has
         * no peer; the last address is returned as connect() gives it, and its failure surfaces on
         * the first write as without connectTo.
         *
         * @param non-empty-list<string> $addresses
         * @param array<string, array<string, mixed>> $context
         * @return resource
         */
        private static function connect(
            array $addresses,
            int $port,
            bool $tls,
            array $context,
            float $deadline,
            ?CancellationToken $cancellation,
        ) {
            $last = count($addresses) - 1;
            foreach ($addresses as $index => $address) {
                try {
                    // An address that never answers (SYN dropped) must not take the whole timeout:
                    // each one gets an even share of what is left, the last one all of it.
                    $budget = self::remaining($deadline) / ($last - $index + 1);
                    $stream = \Pam\Async\connect("tcp://{$address}:{$port}", $budget, $tls, $cancellation, $context);
                    if ($index === $last || stream_socket_get_name($stream, true) !== false) {
                        return $stream;
                    }
                    fclose($stream);
                } catch (\RuntimeException $failure) {
                    if ($index === $last || $cancellation?->isCancelled() === true || microtime(true) >= $deadline) {
                        throw $failure;
                    }
                }
            }
            throw new \LogicException('Unreachable: the last address returns or throws.');
        }

        private static function remaining(float $deadline): float
        {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                throw new \RuntimeException('HTTP client request timed out.');
            }
            return $remaining;
        }

        private static function resolveUrl(#[\SensitiveParameter] string $base, #[\SensitiveParameter] string $location): string
        {
            if (parse_url($location, PHP_URL_SCHEME) !== null) {
                return $location;
            }
            $scheme = parse_url($base, PHP_URL_SCHEME);
            $host = parse_url($base, PHP_URL_HOST);
            $port = parse_url($base, PHP_URL_PORT);
            if (!is_string($scheme) || !is_string($host)) {
                throw new \RuntimeException('Cannot resolve relative redirect URL.');
            }
            if (str_starts_with($location, '//')) {
                return $scheme . ':' . $location;
            }
            $authority = $scheme . '://' . $host . (is_int($port) ? ":{$port}" : '');
            if (str_starts_with($location, '/')) {
                return $authority . $location;
            }
            $path = (string) parse_url($base, PHP_URL_PATH);
            $directory = str_contains($path, '/') ? substr($path, 0, (int) strrpos($path, '/') + 1) : '/';
            return $authority . $directory . $location;
        }
    }
}
