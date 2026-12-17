<?php

declare(strict_types=1);

namespace Pam\Compatibility\Tests;

use Pam\Http\Client;
use PHPUnit\Framework\TestCase;

if (!class_exists(Client::class)) {
    require_once __DIR__ . '/../../../runtime/async.php';
    require_once __DIR__ . '/../../../runtime/http_client.php';
}

final class HttpClientSecurityTest extends TestCase
{
    public function testMalformedAuthoritiesAreRejectedBeforeConnecting(): void
    {
        $client = new Client(timeout: 0.1);
        $rejected = 0;
        foreach ([
            'http://invalid_host.example/health',
            'http://user:secret@127.0.0.1/health',
        ] as $url) {
            try {
                $client->get($url);
                self::fail("Malformed URL was accepted: {$url}");
            } catch (\InvalidArgumentException) {
                ++$rejected;
            }
        }
        self::assertSame(2, $rejected);
    }

    public function testNumericResponseHeaderNamesAreRead(): void
    {
        // "123" is a valid token, but PHP stores the key as an int (board #674).
        $server = <<<'PHP'
            $socket = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
            fwrite(STDOUT, stream_socket_get_name($socket, false) . "\n");
            $connection = stream_socket_accept($socket, 10);
            $head = '';
            while (!str_contains($head, "\r\n\r\n") && ($chunk = fread($connection, 8192)) !== false && $chunk !== '') {
                $head .= $chunk;
            }
            fwrite($connection, "HTTP/1.1 200 OK\r\n123: back\r\nContent-Length: " . strlen($head) . "\r\nConnection: close\r\n\r\n" . $head);
            fclose($connection);
            PHP;
        $process = proc_open([PHP_BINARY, '-r', $server], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        try {
            $address = trim((string) fgets($pipes[1]));
            self::assertMatchesRegularExpression('/^127\.0\.0\.1:\d+$/D', $address);
            $response = (new Client(timeout: 10.0))->get("http://{$address}/", ['X-Other' => 'yes']);
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($process);
        }

        self::assertSame(200, $response->status);
        self::assertStringContainsString("\r\nx-other: yes\r\n", $response->body);
        self::assertSame('back', $response->header('123'));
    }

    public function testCurlStyleHeaderLinesAreRejectedBeforeConnecting(): void
    {
        // Sent as "0: Authorization: …" (or "124: …" after a numeric name), the secret would
        // survive a cross-host redirect (board #816).
        $appended = ['Accept' => 'text/plain'];
        $appended[] = 'Authorization: Bearer t';
        $afterNumeric = ['123' => 'x'];
        $afterNumeric[] = 'Authorization: Bearer t';
        $client = new Client(timeout: 0.1);
        $rejected = 0;
        foreach ([
            ['Authorization: Bearer t'],
            ['Accept: text/plain', 'Authorization: Bearer t'],
            $appended,
            $afterNumeric,
            ['0' => 'x'],
            ['123' => 'x'],
        ] as $headers) {
            try {
                // Nothing listens on port 9: connecting first would fail with a RuntimeException.
                // @phpstan-ignore argument.type (the int keys under test are what the type forbids)
                $client->get('http://127.0.0.1:9/', $headers);
                self::fail('A list of header lines was accepted: ' . json_encode($headers));
            } catch (\InvalidArgumentException $invalid) {
                self::assertSame(
                    "HTTP headers must be keyed by name, not a list of 'Name: value' lines; numeric header names are not supported.",
                    $invalid->getMessage(),
                );
                ++$rejected;
            }
        }
        self::assertSame(6, $rejected);
    }

    public function testCrossHostRedirectDropsAuthorization(): void
    {
        // A (127.0.0.1) answers 302 to B (127.0.0.2); B echoes the request head it received.
        $echo = <<<'PHP'
            $socket = stream_socket_server('tcp://127.0.0.2:0', $code, $message);
            fwrite(STDOUT, stream_socket_get_name($socket, false) . "\n");
            $connection = stream_socket_accept($socket, 10);
            $head = '';
            while (!str_contains($head, "\r\n\r\n") && ($chunk = fread($connection, 8192)) !== false && $chunk !== '') {
                $head .= $chunk;
            }
            fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($head) . "\r\nConnection: close\r\n\r\n" . $head);
            fclose($connection);
            PHP;
        $redirect = <<<'PHP'
            $socket = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
            fwrite(STDOUT, stream_socket_get_name($socket, false) . "\n");
            $connection = stream_socket_accept($socket, 10);
            $head = '';
            while (!str_contains($head, "\r\n\r\n") && ($chunk = fread($connection, 8192)) !== false && $chunk !== '') {
                $head .= $chunk;
            }
            fwrite($connection, "HTTP/1.1 302 Found\r\nLocation: http://{$argv[1]}/landing\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
            fclose($connection);
            fwrite(STDERR, $head);
            PHP;
        $processes = [];
        try {
            $hostB = $this->startServer($echo, [], $processes);
            $hostA = $this->startServer($redirect, [$hostB], $processes);
            self::assertStringStartsWith('127.0.0.2:', $hostB);
            self::assertStringStartsWith('127.0.0.1:', $hostA);
            $response = (new Client(timeout: 10.0))->get(
                "http://{$hostA}/start",
                ['Authorization' => 'Bearer t', 'X-Other' => 'yes'],
            );
            $headA = stream_get_contents($processes[1][1][2]);
        } finally {
            foreach ($processes as [$process, $pipes]) {
                foreach ($pipes as $pipe) {
                    fclose($pipe);
                }
                proc_close($process);
            }
        }

        self::assertStringContainsString("\r\nauthorization: Bearer t\r\n", (string) $headA);
        self::assertSame(200, $response->status);
        self::assertStringStartsWith("GET /landing HTTP/1.1\r\n", $response->body);
        self::assertStringNotContainsStringIgnoringCase('authorization', $response->body);
        self::assertStringNotContainsString('Bearer t', $response->body);
        self::assertStringContainsString("\r\nx-other: yes\r\n", $response->body);
    }

    /**
     * @param list<string> $arguments
     * @param list<array{resource, array<int, resource>}> $processes
     */
    private function startServer(string $code, array $arguments, array &$processes): string
    {
        $process = proc_open([PHP_BINARY, '-r', $code, ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $processes[] = [$process, $pipes];
        return trim((string) fgets($pipes[1]));
    }
}
