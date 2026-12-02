<?php

declare(strict_types=1);

namespace Pam\Cli\Ops;

/** HttpEndpoint of src/commands.rs: a tiny HTTP/1.1 GET client (Connection: close, 8 MiB cap). */
final class HttpEndpoint
{
    private const MAX_RESPONSE_BYTES = 8388608;

    private ?string $bearer = null;

    private function __construct(public readonly string $host, public readonly int $port, public readonly string $target)
    {
    }

    /** @throws \RuntimeException */
    public static function parse(string $url): self
    {
        if (!str_starts_with($url, 'http://')) {
            throw new \RuntimeException('benchmark currently requires an http:// URL');
        }
        $rest = substr($url, 7);
        $slash = strpos($rest, '/');
        [$authority, $target] = $slash === false ? [$rest, ''] : [substr($rest, 0, $slash), substr($rest, $slash + 1)];
        $colon = strrpos($authority, ':');
        if ($colon !== false) {
            $host = substr($authority, 0, $colon);
            $port = substr($authority, $colon + 1);
            if (preg_match('/^\+?\d{1,5}$/', $port) !== 1 || (int) ltrim($port, '+') > 65535) {
                throw new \RuntimeException('invalid benchmark URL port');
            }
            $port = (int) ltrim($port, '+');
        } else {
            [$host, $port] = [$authority, 80];
        }
        if ($host === '') {
            throw new \RuntimeException('benchmark URL host is empty');
        }
        return new self($host, $port, "/{$target}");
    }

    /** with_optional_bearer_from_environment(). @throws \RuntimeException */
    public function withOptionalBearerFromEnvironment(): self
    {
        $this->bearer = AdminAuth::load();
        return $this;
    }

    /** The status code of one GET. @throws \RuntimeException */
    public function request(): int
    {
        $response = $this->response();
        $line = explode("\n", $response, 2)[0];
        $parts = preg_split('/\s+/', trim($line));
        if (!isset($parts[1])) {
            throw new \RuntimeException('HTTP status is missing');
        }
        if (preg_match('/^\+?\d{1,5}$/', $parts[1]) !== 1 || (int) $parts[1] > 65535) {
            throw new \RuntimeException('invalid HTTP status');
        }
        return (int) $parts[1];
    }

    /** response_body(): the body of a 2xx response. @throws \RuntimeException */
    public function responseBody(): string
    {
        $response = $this->response();
        $line = explode("\n", $response, 2)[0];
        if (!mb_check_encoding($line, 'UTF-8')) {
            throw new \RuntimeException('invalid HTTP response');
        }
        $parts = preg_split('/\s+/', trim($line), -1, PREG_SPLIT_NO_EMPTY);
        if (!isset($parts[1])) {
            throw new \RuntimeException('HTTP status is missing');
        }
        if (preg_match('/^\+?\d{1,5}$/', $parts[1]) !== 1 || (int) $parts[1] > 65535) {
            throw new \RuntimeException('invalid HTTP status');
        }
        $code = (int) $parts[1];
        if ($code < 200 || $code >= 300) {
            $reason = implode(' ', array_slice($parts, 2));
            throw new \RuntimeException("control plane returned HTTP {$code}" . ($reason === '' ? '' : " {$reason}"));
        }
        $boundary = strpos($response, "\r\n\r\n");
        if ($boundary === false) {
            throw new \RuntimeException('HTTP response body boundary is missing');
        }
        $body = substr($response, $boundary + 4);
        if (!mb_check_encoding($body, 'UTF-8')) {
            throw new \RuntimeException('HTTP response body is not UTF-8');
        }
        return $body;
    }

    /** @throws \RuntimeException */
    public function response(): string
    {
        $stream = self::connect($this->host, $this->port);
        try {
            stream_set_timeout($stream, 10);
            $authorization = $this->bearer === null ? '' : "Authorization: Bearer {$this->bearer}\r\n";
            $request = "GET {$this->target} HTTP/1.1\r\nHost: {$this->host}\r\n{$authorization}Connection: close\r\n\r\n";
            if (@fwrite($stream, $request) !== strlen($request)) {
                throw new \RuntimeException('Broken pipe (os error 32)');
            }
            $response = '';
            while (!feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false) {
                    throw new \RuntimeException('Connection reset by peer (os error 104)');
                }
                if ($chunk === '' && stream_get_meta_data($stream)['timed_out']) {
                    throw new \RuntimeException('Resource temporarily unavailable (os error 11)');
                }
                $response .= $chunk;
                if (strlen($response) > self::MAX_RESPONSE_BYTES) {
                    throw new \RuntimeException('HTTP response exceeds the 8 MiB safety limit');
                }
            }
            return $response;
        } finally {
            fclose($stream);
        }
    }

    /**
     * TcpStream::connect((host, port)) with Rust io::Error messages.
     *
     * @return resource
     * @throws \RuntimeException
     */
    public static function connect(string $host, int $port, float $timeout = 30.0)
    {
        $address = str_contains($host, ':') && !str_starts_with($host, '[') ? "[{$host}]" : $host;
        $stream = @stream_socket_client("tcp://{$address}:{$port}", $errno, $errstr, $timeout);
        if ($stream === false) {
            if ($errno === 0) {
                $tail = preg_replace('/^.*failed: /', '', (string) $errstr);
                throw new \RuntimeException("failed to lookup address information: {$tail}");
            }
            throw new \RuntimeException("{$errstr} (os error {$errno})");
        }
        return $stream;
    }
}
