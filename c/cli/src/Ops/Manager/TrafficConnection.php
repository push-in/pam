<?php

declare(strict_types=1);

namespace Pam\Cli\Ops\Manager;

/**
 * One client connection of the release ingress (src/traffic.rs proxy()), served
 * in a forked child with blocking writes and select()-bounded reads.
 *
 * Each request goes to one upstream connection (stable or candidate), with the
 * body forwarded as framed by the client (Content-Length or chunked) and the
 * response forwarded as framed by the upstream. A 101 response turns the
 * connection into a tunnel. Upstream failures answer 503
 * {"error":"PAM release unavailable"}.
 */
final class TrafficConnection
{
    private const MAX_HEAD_BYTES = 65536;
    private const MAX_HEADERS = 100;
    private const CLIENT_IDLE_SECONDS = 75.0;
    private const CLIENT_READ_SECONDS = 30.0;
    private const UPSTREAM_CONNECT_SECONDS = 10.0;
    private const UPSTREAM_READ_SECONDS = 3600.0;
    private const WRITE_TIMEOUT_SECONDS = 60;
    private const TLS_HANDSHAKE_SECONDS = 10;
    private const READ_CHUNK = 65536;

    /** Bytes read from the client and not consumed yet. */
    private string $in = '';
    private string $peerIp;

    /** @param resource $client @param resource $reporter */
    public function __construct(
        private $client,
        string $peer,
        private array $config,
        private ?array $stamp,
        private readonly string $configPath,
        private $reporter,
        private readonly ?array $tls,
    ) {
        if (str_starts_with($peer, '[')) {
            $this->peerIp = substr($peer, 1, (int) strpos($peer, ']') - 1);
        } else {
            $colon = strrpos($peer, ':');
            $this->peerIp = $colon === false ? $peer : substr($peer, 0, $colon);
        }
        if ($this->peerIp === '') {
            $this->peerIp = 'unknown';
        }
    }

    /** @param callable(): bool $running false once the ingress is stopping */
    public function serve(callable $running): void
    {
        stream_set_timeout($this->client, self::WRITE_TIMEOUT_SECONDS);
        if ($this->tls !== null) {
            stream_context_set_option($this->client, ['ssl' => $this->tls]);
            stream_set_timeout($this->client, self::TLS_HANDSHAKE_SECONDS);
            $done = @stream_socket_enable_crypto($this->client, true, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER);
            if ($done !== true) {
                fclose($this->client);
                return;
            }
            stream_set_timeout($this->client, self::WRITE_TIMEOUT_SECONDS);
        }
        while ($running()) {
            $request = $this->readRequest($running);
            if ($request === null || !$this->exchange($request)) {
                break;
            }
        }
        @fclose($this->client);
    }

    // ---- request -----------------------------------------------------------------

    /** Reads and parses one request head; null closes the connection (after a 400/431 when malformed). */
    private function readRequest(callable $running): ?array
    {
        $this->in = ltrim($this->in, "\r\n");
        while (($end = self::headEnd($this->in)) === null) {
            if (strlen($this->in) > self::MAX_HEAD_BYTES) {
                $this->reject(431, 'Request Header Fields Too Large');
                return null;
            }
            $idle = $this->in === '';
            $deadline = microtime(true) + ($idle ? self::CLIENT_IDLE_SECONDS : self::CLIENT_READ_SECONDS);
            if (!self::fill($this->client, $this->in, $deadline, $idle ? $running : null)) {
                return null;
            }
            if ($idle) {
                $this->in = ltrim($this->in, "\r\n");
            }
        }
        [$length, $separator] = $end;
        if ($length > self::MAX_HEAD_BYTES) {
            $this->reject(431, 'Request Header Fields Too Large');
            return null;
        }
        $head = substr($this->in, 0, $length);
        $this->in = (string) substr($this->in, $length + $separator);
        $lines = preg_split('/\r?\n/', $head);
        if (!preg_match('#^([!\#$%&\'*+.^_`|~0-9A-Za-z-]+) ([^ \x00-\x1f\x7f]+) HTTP/1\.([01])$#', array_shift($lines), $match)) {
            $this->reject(400, 'Bad Request');
            return null;
        }
        $headers = self::parseHeaders($lines);
        if ($headers === null) {
            $this->reject(400, 'Bad Request');
            return null;
        }
        $target = $match[2];
        if (str_starts_with($target, '/') || $target === '*') {
            $pathAndQuery = $target;
        } elseif (preg_match('#^[A-Za-z][A-Za-z0-9+.-]*://[^/?\#]*([^\#]*)#', $target, $absolute)) {
            $pathAndQuery = $absolute[1] === '' ? '/' : ($absolute[1][0] === '?' ? '/' . $absolute[1] : $absolute[1]);
        } elseif ($match[1] === 'CONNECT') {
            $pathAndQuery = '/';
        } else {
            $this->reject(400, 'Bad Request');
            return null;
        }
        $minor = (int) $match[3];
        $framing = self::requestFraming($headers, $minor);
        if ($framing === null) {
            $this->reject(400, 'Bad Request');
            return null;
        }
        $connection = self::tokens($headers, 'connection');
        return [
            'method' => $match[1],
            'pathAndQuery' => $pathAndQuery,
            'path' => explode('?', $pathAndQuery, 2)[0],
            'minor' => $minor,
            'headers' => $headers,
            'framing' => $framing,
            'close' => $minor === 0 ? !in_array('keep-alive', $connection, true) : in_array('close', $connection, true),
            'continue' => $minor === 1 && $framing[0] !== 'none' && strtolower(self::header($headers, 'expect') ?? '') === '100-continue',
        ];
    }

    /** proxy(): one request to the chosen release; false closes the client connection. */
    private function exchange(array $request): bool
    {
        $this->refreshConfig();
        $config = $this->config;
        $candidate = $config['candidate'] !== null && $this->bucket($request) < $config['candidateWeightBasisPoints'];
        $target = $candidate ? $config['candidate'] : $config['stable'];
        $release = $candidate ? 'candidate' : 'stable';
        $started = hrtime(true);
        $upstream = @stream_socket_client("tcp://{$target}", $errno, $errstr, self::UPSTREAM_CONNECT_SECONDS);
        if ($upstream === false) {
            return $this->unavailable($request, $config['generation'], $candidate, $started);
        }
        stream_set_timeout($upstream, self::WRITE_TIMEOUT_SECONDS);
        $bodySent = $this->forwardRequest($request, $upstream, $target, $config);
        if ($bodySent === null) {
            fclose($upstream);
            return false;
        }
        $upstreamIn = '';
        $response = null;
        while (true) {
            $response = self::readResponseHead($upstream, $upstreamIn);
            if ($response === null || $response['code'] === 101 || $response['code'] >= 200) {
                break;
            }
        }
        if ($response === null) {
            fclose($upstream);
            if (!$bodySent) {
                $request['framing'] = ['unread'];
            }
            return $this->unavailable($request, $config['generation'], $candidate, $started);
        }
        $this->observe($config['generation'], $candidate, $response['code'] >= 500, $started);
        $framing = self::responseFraming($request, $response);
        $headers = self::headerMap($response['headers']);
        self::insertHeader($headers, 'x-pam-release', $release);
        $connection = self::tokens($response['headers'], 'connection');
        // hyper re-frames a close-delimited body as chunked for HTTP/1.1 clients.
        $rechunk = $framing[0] === 'close' && $request['minor'] === 1 && $response['code'] !== 101 && !isset($headers['transfer-encoding']);
        $close = $request['close'] || !$bodySent || ($framing[0] === 'close' && !$rechunk) || in_array('close', $connection, true);
        $head = 'HTTP/1.' . $request['minor'] . " {$response['code']} {$response['reason']}\r\n" . self::serializeHeaders($headers);
        if ($response['code'] !== 101 && !isset($headers['connection'])) {
            if ($request['minor'] === 1 && $close) {
                $head .= "connection: close\r\n";
            } elseif ($request['minor'] === 0 && !$close) {
                $head .= "connection: keep-alive\r\n";
            }
        }
        if ($rechunk) {
            $head .= "transfer-encoding: chunked\r\n";
        }
        if (!isset($headers['date'])) {
            $head .= 'date: ' . self::date() . "\r\n";
        }
        if (!self::send($this->client, "{$head}\r\n")) {
            fclose($upstream);
            return false;
        }
        if ($response['code'] === 101) {
            $this->tunnel($upstream, $upstreamIn);
            return false;
        }
        $deadline = self::UPSTREAM_READ_SECONDS;
        $copied = match ($framing[0]) {
            'none' => true,
            'length' => self::copyLength($upstream, $upstreamIn, $this->client, $framing[1], $deadline),
            'chunked' => self::copyChunked($upstream, $upstreamIn, $this->client, $deadline),
            default => self::copyUntilClose($upstream, $upstreamIn, $this->client, $deadline, $rechunk),
        };
        fclose($upstream);
        return $copied && !$close;
    }

    /**
     * Sends the rewritten head and the request body upstream. Returns true when
     * the body was forwarded, false when the upstream stopped taking it, null
     * when the client failed.
     */
    private function forwardRequest(array $request, $upstream, string $target, array $config): ?bool
    {
        // HeaderMap::insert x-forwarded-for, x-forwarded-proto; remove x-pam-release; hyper adds host.
        $headers = self::headerMap($request['headers']);
        self::insertHeader($headers, 'x-forwarded-for', $this->peerIp);
        self::insertHeader($headers, 'x-forwarded-proto', $config['tlsCertificate'] !== null ? 'https' : 'http');
        self::removeHeader($headers, 'x-pam-release');
        $head = "{$request['method']} {$request['pathAndQuery']} HTTP/1.1\r\n" . self::serializeHeaders($headers);
        if (!isset($headers['host'])) {
            $head .= "host: {$target}\r\n";
        }
        $head .= "\r\n";
        if (!self::send($upstream, $head)) {
            return $this->discardBody($request) ? false : null;
        }
        if ($request['continue'] && $this->in === '' && !self::send($this->client, "HTTP/1.1 100 Continue\r\n\r\n")) {
            return null;
        }
        $deadline = self::CLIENT_READ_SECONDS;
        $result = match ($request['framing'][0]) {
            'none' => true,
            'length' => self::copyLength($this->client, $this->in, $upstream, $request['framing'][1], $deadline),
            default => self::copyChunked($this->client, $this->in, $upstream, $deadline),
        };
        return $result ? true : null;
    }

    /** The upstream refused the body: the connection closes after the response. */
    private function discardBody(array $request): bool
    {
        return $request['framing'][0] !== 'none';
    }

    /** 503 {"error":"PAM release unavailable"}, counted as an error of the chosen release. */
    private function unavailable(array $request, int $generation, bool $candidate, int $started): bool
    {
        $this->observe($generation, $candidate, true, $started);
        $close = $request['close'] || $request['framing'][0] !== 'none';
        $body = '{"error":"PAM release unavailable"}';
        $head = 'HTTP/1.' . $request['minor'] . " 503 Service Unavailable\r\ncontent-type: application/json\r\ncontent-length: " . strlen($body) . "\r\n";
        if ($request['minor'] === 1 && $close) {
            $head .= "connection: close\r\n";
        } elseif ($request['minor'] === 0 && !$close) {
            $head .= "connection: keep-alive\r\n";
        }
        $head .= 'date: ' . self::date() . "\r\n";
        return self::send($this->client, "{$head}\r\n{$body}") && !$close;
    }

    private function reject(int $code, string $reason): void
    {
        self::send($this->client, "HTTP/1.1 {$code} {$reason}\r\nconnection: close\r\ncontent-length: 0\r\ndate: " . self::date() . "\r\n\r\n");
    }

    /** traffic_bucket(): sha256(affinity cookie or peer IP, path), first two bytes, mod 10000. */
    private function bucket(array $request): int
    {
        $key = $this->peerIp;
        $cookie = self::header($request['headers'], 'cookie');
        if ($cookie !== null && preg_match('/^[\x20-\x7e\t]*$/', $cookie)) {
            foreach (explode(';', $cookie) as $part) {
                $part = trim($part);
                if (str_starts_with($part, 'pam_affinity=')) {
                    $key = substr($part, 13);
                    break;
                }
            }
        }
        $digest = hash('sha256', $key . $request['path'], true);
        return ((ord($digest[0]) << 8) | ord($digest[1])) % 10000;
    }

    /** The parent's config watcher, per request: adopt a valid config with a higher generation. */
    private function refreshConfig(): void
    {
        $stamp = TrafficProxy::stamp($this->configPath);
        if ($stamp === null || $stamp === $this->stamp) {
            return;
        }
        try {
            $candidate = Traffic::read($this->configPath);
            Traffic::validate($candidate);
        } catch (\RuntimeException) {
            return;
        }
        $this->stamp = $stamp;
        if ($candidate['generation'] > $this->config['generation']) {
            $this->config = $candidate;
        }
    }

    private function observe(int $generation, bool $candidate, bool $error, int $started): void
    {
        $micros = intdiv(hrtime(true) - $started, 1000);
        @stream_socket_sendto($this->reporter, sprintf('%d %d %d %d', $generation, $candidate ? 1 : 0, $error ? 1 : 0, $micros));
    }

    /** A 101 response: bytes flow both ways until either side closes. */
    private function tunnel($upstream, string $upstreamIn): void
    {
        if (($upstreamIn !== '' && !self::send($this->client, $upstreamIn)) || ($this->in !== '' && !self::send($upstream, $this->in))) {
            fclose($upstream);
            return;
        }
        $this->in = '';
        stream_set_blocking($this->client, false);
        stream_set_blocking($upstream, false);
        $pairs = [[$this->client, $upstream], [$upstream, $this->client]];
        while (true) {
            $read = [$this->client, $upstream];
            $write = $except = null;
            if (@stream_select($read, $write, $except, 60) === false) {
                continue;
            }
            foreach ($pairs as [$from, $to]) {
                // TLS records may stay buffered after select(): drain until the read would block.
                while (true) {
                    $chunk = @fread($from, self::READ_CHUNK);
                    if ($chunk === false || ($chunk === '' && feof($from))) {
                        fclose($upstream);
                        return;
                    }
                    if ($chunk === '') {
                        break;
                    }
                    stream_set_blocking($to, true);
                    $sent = self::send($to, $chunk);
                    stream_set_blocking($to, false);
                    if (!$sent) {
                        fclose($upstream);
                        return;
                    }
                }
            }
        }
    }

    // ---- HTTP/1.1 framing -----------------------------------------------------------

    /**
     * http::HeaderMap: one entry per lowercase name in first-seen order, values
     * grouped under it (how hyper serializes repeated headers).
     *
     * @return array<string, list<string>>
     */
    private static function headerMap(array $headers): array
    {
        $map = [];
        foreach ($headers as [$name, $value]) {
            $map[strtolower($name)][] = $value;
        }
        return $map;
    }

    /** HeaderMap::insert(): replaces every value in place, or appends the name. */
    private static function insertHeader(array &$map, string $name, string $value): void
    {
        $map[$name] = [$value];
    }

    /** HeaderMap::remove(): swap_remove, so the last entry takes the removed slot. */
    private static function removeHeader(array &$map, string $name): void
    {
        if (!isset($map[$name])) {
            return;
        }
        $names = array_keys($map);
        $index = array_search($name, $names, true);
        $last = array_key_last($map);
        if ($last !== $name) {
            $names[$index] = $last;
            array_pop($names);
        } else {
            array_pop($names);
        }
        $ordered = [];
        foreach ($names as $key) {
            $ordered[$key] = $map[$key];
        }
        $map = $ordered;
    }

    private static function serializeHeaders(array $map): string
    {
        $head = '';
        foreach ($map as $name => $values) {
            foreach ($values as $value) {
                $head .= "{$name}: {$value}\r\n";
            }
        }
        return $head;
    }

    private static function date(): string
    {
        return gmdate('D, d M Y H:i:s') . ' GMT';
    }

    /** @return array{0: int, 1: int}|null head length and separator length */
    private static function headEnd(string $buffer): ?array
    {
        $crlf = strpos($buffer, "\r\n\r\n");
        $lf = strpos($buffer, "\n\n");
        if ($crlf === false && $lf === false) {
            return null;
        }
        if ($lf !== false && ($crlf === false || $lf < $crlf)) {
            return [$lf, 2];
        }
        return [$crlf, 4];
    }

    /** @return list<array{0: string, 1: string}>|null */
    private static function parseHeaders(array $lines): ?array
    {
        if (count($lines) > self::MAX_HEADERS) {
            return null;
        }
        $headers = [];
        foreach ($lines as $line) {
            if (!preg_match('/^([!#$%&\'*+.^_`|~0-9A-Za-z-]+):[ \t]*(.*?)[ \t]*$/', $line, $match) || preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $match[2])) {
                return null;
            }
            $headers[] = [$match[1], $match[2]];
        }
        return $headers;
    }

    private static function header(array $headers, string $name): ?string
    {
        foreach ($headers as [$key, $value]) {
            if (strtolower($key) === $name) {
                return $value;
            }
        }
        return null;
    }

    /** @return list<string> lowercase comma-separated tokens of every $name header */
    private static function tokens(array $headers, string $name): array
    {
        $tokens = [];
        foreach ($headers as [$key, $value]) {
            if (strtolower($key) === $name) {
                foreach (explode(',', $value) as $token) {
                    $token = strtolower(trim($token));
                    if ($token !== '') {
                        $tokens[] = $token;
                    }
                }
            }
        }
        return $tokens;
    }

    /** ['none'] | ['length', n] | ['chunked'], or null for an ambiguous or invalid body. */
    private static function requestFraming(array $headers, int $minor): ?array
    {
        $codings = self::tokens($headers, 'transfer-encoding');
        $lengths = [];
        foreach ($headers as [$key, $value]) {
            if (strtolower($key) === 'content-length') {
                foreach (explode(',', $value) as $length) {
                    $lengths[] = trim($length);
                }
            }
        }
        if ($codings !== []) {
            if ($minor === 0 || $lengths !== [] || end($codings) !== 'chunked') {
                return null;
            }
            return ['chunked'];
        }
        if ($lengths === []) {
            return ['none'];
        }
        $length = Validate::parseUnsigned($lengths[0]);
        if ($length === null || !ctype_digit($lengths[0]) || count(array_unique($lengths)) !== 1) {
            return null;
        }
        return $length === 0 ? ['none'] : ['length', $length];
    }

    private static function responseFraming(array $request, array $response): array
    {
        $code = $response['code'];
        if ($request['method'] === 'HEAD' || $code === 204 || $code === 304 || ($request['method'] === 'CONNECT' && $code < 300 && $code >= 200)) {
            return $request['method'] === 'CONNECT' && $code >= 200 && $code < 300 ? ['close'] : ['none'];
        }
        $codings = self::tokens($response['headers'], 'transfer-encoding');
        if ($codings !== []) {
            return end($codings) === 'chunked' ? ['chunked'] : ['close'];
        }
        $length = self::header($response['headers'], 'content-length');
        if ($length !== null) {
            $parsed = ctype_digit(trim($length)) ? Validate::parseUnsigned(trim($length)) : null;
            return $parsed === null ? ['close'] : ($parsed === 0 ? ['none'] : ['length', $parsed]);
        }
        return ['close'];
    }

    /** @return array{code: int, reason: string, headers: list<array{0: string, 1: string}>}|null */
    private static function readResponseHead($upstream, string &$buffer): ?array
    {
        $deadline = microtime(true) + self::UPSTREAM_READ_SECONDS;
        while (($end = self::headEnd($buffer)) === null) {
            if (strlen($buffer) > self::MAX_HEAD_BYTES || !self::fill($upstream, $buffer, $deadline, null)) {
                return null;
            }
        }
        [$length, $separator] = $end;
        $lines = preg_split('/\r?\n/', substr($buffer, 0, $length));
        $buffer = (string) substr($buffer, $length + $separator);
        if (!preg_match('#^HTTP/1\.[01] ([0-9]{3})(?: ([^\x00-\x08\x0a-\x1f\x7f]*))?$#', array_shift($lines), $match)) {
            return null;
        }
        $headers = self::parseHeaders($lines);
        if ($headers === null) {
            return null;
        }
        return ['code' => (int) $match[1], 'reason' => $match[2] ?? '', 'headers' => $headers];
    }

    /**
     * Reads more bytes into $buffer. Non-blocking reads bounded by select(), so
     * buffered TLS records are seen; $running (idle waits only) aborts on stop.
     */
    private static function fill($stream, string &$buffer, float $deadline, ?callable $running): bool
    {
        stream_set_blocking($stream, false);
        try {
            while (true) {
                $chunk = @fread($stream, self::READ_CHUNK);
                if ($chunk !== false && $chunk !== '') {
                    $buffer .= $chunk;
                    return true;
                }
                if ($chunk === false || feof($stream) || ($running !== null && !$running())) {
                    return false;
                }
                $remaining = $deadline - microtime(true);
                if ($remaining <= 0) {
                    return false;
                }
                $wait = min($remaining, 1.0);
                $read = [$stream];
                $write = $except = null;
                @stream_select($read, $write, $except, 0, (int) ($wait * 1000000));
            }
        } finally {
            stream_set_blocking($stream, true);
        }
    }

    private static function send($stream, string $bytes): bool
    {
        while ($bytes !== '') {
            $written = @fwrite($stream, $bytes);
            if ($written === false || $written === 0) {
                return false;
            }
            $bytes = (string) substr($bytes, $written);
        }
        return true;
    }

    private static function copyLength($from, string &$buffer, $to, int $length, float $seconds): bool
    {
        while ($length > 0) {
            if ($buffer === '' && !self::fill($from, $buffer, microtime(true) + $seconds, null)) {
                return false;
            }
            $part = substr($buffer, 0, $length);
            $buffer = (string) substr($buffer, strlen($part));
            $length -= strlen($part);
            if (!self::send($to, $part)) {
                return false;
            }
        }
        return true;
    }

    /** Decodes a chunked body and re-encodes each piece read (uppercase hex sizes, trailers dropped), like hyper. */
    private static function copyChunked($from, string &$buffer, $to, float $seconds): bool
    {
        while (true) {
            $line = self::line($from, $buffer, $seconds);
            if ($line === null || !preg_match('/^([0-9A-Fa-f]{1,15})[ \t]*(;.*)?\r?\n$/', $line, $match)) {
                return false;
            }
            $size = (int) hexdec($match[1]);
            if ($size === 0) {
                while (true) {
                    $trailer = self::line($from, $buffer, $seconds);
                    if ($trailer === null) {
                        return false;
                    }
                    if ($trailer === "\r\n" || $trailer === "\n") {
                        return self::send($to, "0\r\n\r\n");
                    }
                }
            }
            while ($size > 0) {
                if ($buffer === '' && !self::fill($from, $buffer, microtime(true) + $seconds, null)) {
                    return false;
                }
                $part = substr($buffer, 0, $size);
                $buffer = (string) substr($buffer, strlen($part));
                $size -= strlen($part);
                if (!self::send($to, sprintf("%X\r\n", strlen($part)) . $part . "\r\n")) {
                    return false;
                }
            }
            $end = self::line($from, $buffer, $seconds);
            if ($end !== "\r\n" && $end !== "\n") {
                return false;
            }
        }
    }

    /** One line (with its terminator) of at most 8 KiB. */
    private static function line($from, string &$buffer, float $seconds): ?string
    {
        while (($position = strpos($buffer, "\n")) === false) {
            if (strlen($buffer) > 8192 || !self::fill($from, $buffer, microtime(true) + $seconds, null)) {
                return null;
            }
        }
        $line = substr($buffer, 0, $position + 1);
        $buffer = (string) substr($buffer, $position + 1);
        return $line;
    }

    /** A close-delimited body: raw, or re-chunked (then the connection may stay open). */
    private static function copyUntilClose($from, string &$buffer, $to, float $seconds, bool $chunked): bool
    {
        while (true) {
            if ($buffer !== '' && !self::send($to, $chunked ? sprintf("%X\r\n", strlen($buffer)) . $buffer . "\r\n" : $buffer)) {
                return false;
            }
            $buffer = '';
            if (!self::fill($from, $buffer, microtime(true) + $seconds, null)) {
                return !$chunked || self::send($to, "0\r\n\r\n");
            }
        }
    }
}
