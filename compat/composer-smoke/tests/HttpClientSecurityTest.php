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

    public function testRedirectToAnotherOriginDropsEveryCredential(): void
    {
        // board #839: another host, or the same host on another port, is another origin.
        $credentials = [
            'AUTHORIZATION' => 'Bearer secret-a',
            'cookie' => 'sid=secret-c',
            'Proxy-Authorization' => 'Basic secret-p',
            'Host' => 'origin-a.example',
            'X-Other' => 'yes',
        ];
        foreach (['127.0.0.2' => 'another host', '127.0.0.1' => 'same host, another port'] as $hostB => $case) {
            $processes = [];
            try {
                $addressB = $this->startServer(self::SERVER, [$hostB, 'echo'], $processes);
                $addressA = $this->startServer(self::SERVER, ['127.0.0.1', "redirect 302 http://{$addressB}/landing"], $processes);
                $response = (new Client(timeout: 10.0))->get("http://{$addressA}/start", $credentials);
                $headA = stream_get_contents($processes[1][1][2]);
            } finally {
                $this->stopServers($processes);
            }

            self::assertStringContainsString("\r\nauthorization: Bearer secret-a\r\n", (string) $headA, $case);
            self::assertStringContainsString("\r\ncookie: sid=secret-c\r\n", (string) $headA, $case);
            self::assertSame(200, $response->status, $case);
            self::assertStringStartsWith("GET /landing HTTP/1.1\r\n", $response->body, $case);
            foreach (['secret-a', 'secret-c', 'secret-p', 'origin-a.example'] as $secret) {
                self::assertStringNotContainsString($secret, $response->body, "{$case}: {$secret}");
            }
            self::assertStringContainsString("\r\nhost: {$addressB}\r\n", $response->body, $case);
            self::assertStringContainsString("\r\nx-other: yes\r\n", $response->body, $case);
        }
    }

    public function testSameOriginRedirectKeepsCredentialsAndDropsTheDiscardedBodyHeaders(): void
    {
        // A 303 to the same origin: still the caller's server, so the credentials stay; the POST
        // becomes a GET without a body, so the headers that described the body go (board #839).
        $processes = [];
        try {
            $address = $this->startServer(self::SERVER, ['127.0.0.1', 'redirect 303 http://127.0.0.1:{port}/landing', 'echo'], $processes);
            $response = (new Client(timeout: 10.0))->post(
                "http://{$address}/form",
                '{"a":1}',
                ['Authorization' => 'Bearer same', 'Cookie' => 'sid=same', 'Content-Type' => 'application/json', 'Content-Length' => '7'],
            );
        } finally {
            $this->stopServers($processes);
        }

        self::assertSame(200, $response->status);
        self::assertStringStartsWith("GET /landing HTTP/1.1\r\n", $response->body);
        self::assertStringContainsString("\r\nauthorization: Bearer same\r\n", $response->body);
        self::assertStringContainsString("\r\ncookie: sid=same\r\n", $response->body);
        self::assertStringNotContainsStringIgnoringCase('content-type', $response->body);
        self::assertStringNotContainsStringIgnoringCase('content-length', $response->body);
    }

    public function testHttpsToHttpDowngradeOnTheSamePortDropsCredentials(): void
    {
        // Only the scheme changes: one server answers TLS on its first connection with a 302 to
        // http:// on its own host and port, then echoes the plain request (board #839).
        $directory = sys_get_temp_dir() . '/pam-839-' . bin2hex(random_bytes(4));
        mkdir($directory);
        $certificate = $directory . '/server.pem';
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        self::assertNotFalse($key);
        $csr = openssl_csr_new(['commonName' => '127.0.0.1'], $key);
        self::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $csr);
        $signed = openssl_csr_sign($csr, null, $key, 1);
        self::assertNotFalse($signed);
        $pem = $keyPem = '';
        self::assertTrue(openssl_x509_export($signed, $pem));
        self::assertTrue(openssl_pkey_export($key, $keyPem));
        file_put_contents($certificate, $pem . $keyPem);
        $processes = [];
        try {
            $address = $this->startServer(
                self::SERVER,
                ['127.0.0.1', 'tls ' . $certificate, 'redirect 302 http://127.0.0.1:{port}/plain', 'echo'],
                $processes,
            );
            $response = (new Client(timeout: 10.0, verifyTls: false))->get(
                "https://{$address}/secure",
                ['Authorization' => 'Bearer tls-a', 'Cookie' => 'sid=tls-c', 'Proxy-Authorization' => 'Basic tls-p'],
            );
            $log = stream_get_contents($processes[0][1][2]);
        } finally {
            $this->stopServers($processes);
            @unlink($certificate);
            @rmdir($directory);
        }

        self::assertStringContainsString("\r\nauthorization: Bearer tls-a\r\n", (string) $log, 'the https request had them');
        self::assertSame(200, $response->status);
        self::assertStringStartsWith("GET /plain HTTP/1.1\r\n", $response->body);
        foreach (['tls-a', 'tls-c', 'tls-p'] as $secret) {
            self::assertStringNotContainsString($secret, $response->body, $secret);
        }
    }

    /**
     * A loopback server for `php -r`: argv[1] is the host, then one action per connection,
     * "tls <pem>" (applies to the next action), "redirect <status> <location>" ({port} is its
     * own port) or "echo" (answers 200 with the request head it read). Request heads go to stderr.
     */
    private const SERVER = <<<'PHP'
        $socket = stream_socket_server("tcp://{$argv[1]}:0", $code, $message);
        $address = stream_socket_get_name($socket, false);
        fwrite(STDOUT, $address . "\n");
        $port = substr($address, strrpos($address, ':') + 1);
        $tls = null;
        foreach (array_slice($argv, 2) as $action) {
            if (str_starts_with($action, 'tls ')) {
                $tls = substr($action, 4);
                continue;
            }
            $connection = stream_socket_accept($socket, 10);
            if ($tls !== null) {
                stream_context_set_option($connection, 'ssl', 'local_cert', $tls);
                stream_socket_enable_crypto($connection, true, STREAM_CRYPTO_METHOD_TLS_SERVER);
                $tls = null;
            }
            $head = '';
            while (!str_contains($head, "\r\n\r\n") && ($chunk = fread($connection, 8192)) !== false && $chunk !== '') {
                $head .= $chunk;
            }
            fwrite(STDERR, $head);
            if (str_starts_with($action, 'redirect ')) {
                [, $status, $location] = explode(' ', $action, 3);
                $location = str_replace('{port}', $port, $location);
                fwrite($connection, "HTTP/1.1 {$status} Redirect\r\nLocation: {$location}\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
            } else {
                fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($head) . "\r\nConnection: close\r\n\r\n" . $head);
            }
            fclose($connection);
        }
        PHP;

    /** @param list<array{resource, array<int, resource>}> $processes */
    private function stopServers(array $processes): void
    {
        foreach ($processes as [$process, $pipes]) {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($process);
        }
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
