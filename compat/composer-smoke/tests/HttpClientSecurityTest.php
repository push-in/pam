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

    public function testNumericHeaderNamesAreSent(): void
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
            $response = (new Client(timeout: 10.0))->get("http://{$address}/", ['123' => 'num', 'X-Other' => 'yes']);
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($process);
        }

        self::assertSame(200, $response->status);
        self::assertStringContainsString("\r\n123: num\r\n", $response->body);
        self::assertStringContainsString("\r\nx-other: yes\r\n", $response->body);
        self::assertSame('back', $response->header('123'));
    }
}
