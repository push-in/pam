<?php

declare(strict_types=1);

namespace Pam\Compatibility\Tests;

use Pam\Http\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

if (!class_exists(Client::class)) {
    require_once __DIR__ . '/../../../runtime/async.php';
    require_once __DIR__ . '/../../../runtime/http_client.php';
}

/**
 * `Client::request(..., connectTo: [...])`: the request goes to the given IP addresses instead of
 * the ones DNS gives for the URL host, while TLS, SNI and Host keep the URL host (board #447).
 */
final class HttpClientConnectToTest extends TestCase
{
    /**
     * Answers `$argv[2]` connections on `$argv[1]` (`tcp://…` or `tls://…`): a request for
     * `/redirect-to/<authority>/<path>` gets a 302 to `http://<authority>/<path>`, any other the
     * head it sent as the body. The bound address is the first line of its output.
     */
    private const string ECHO_SERVER = <<<'PHP'
        $context = stream_context_create(['ssl' => array_filter(['local_cert' => $argv[3] ?? null])]);
        $socket = stream_socket_server($argv[1], $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
        if ($socket === false) {
            fwrite(STDOUT, "error {$message}\n");
            exit(1);
        }
        fwrite(STDOUT, stream_socket_get_name($socket, false) . "\n");
        for ($served = 0; $served < (int) $argv[2]; ++$served) {
            $connection = @stream_socket_accept($socket, 10);
            if ($connection === false) {
                continue; // a client that gave up during the TLS handshake
            }
            $head = '';
            while (!str_contains($head, "\r\n\r\n") && ($chunk = fread($connection, 8192)) !== false && $chunk !== '') {
                $head .= $chunk;
            }
            $target = explode(' ', $head)[1] ?? '/';
            if (preg_match('#^/redirect-to/([^/]+)(/.*)$#', $target, $match) === 1) {
                fwrite($connection, "HTTP/1.1 302 Found\r\nLocation: http://{$match[1]}{$match[2]}\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
            } else {
                fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($head) . "\r\nConnection: close\r\n\r\n" . $head);
            }
            fclose($connection);
        }
        PHP;

    /** @var list<array{resource, array<int, resource>}> */
    private array $processes = [];

    private string $directory = '';

    protected function tearDown(): void
    {
        foreach ($this->processes as [$process, $pipes]) {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_terminate($process);
            proc_close($process);
        }
        $this->processes = [];
        if ($this->directory !== '') {
            array_map(unlink(...), glob($this->directory . '/*') ?: []);
            rmdir($this->directory);
        }
    }

    public function testAnHttpUrlWhoseHostDoesNotResolveReachesThePinnedAddress(): void
    {
        $port = $this->port($this->serve('tcp://127.0.0.2:0', 1));

        $response = (new Client(timeout: 10.0))->get("http://hooks.invalid:{$port}/in?x=1", connectTo: ['127.0.0.2']);

        self::assertSame(200, $response->status);
        self::assertStringStartsWith("GET /in?x=1 HTTP/1.1\r\n", $response->body);
        self::assertStringContainsString("\r\nhost: hooks.invalid:{$port}\r\n", $response->body);
    }

    public function testThePinnedAddressWinsOverWhatTheHostResolvesTo(): void
    {
        // localhost resolves to 127.0.0.1 (and ::1); nothing listens there on this port, the
        // pinned 127.0.0.2 does. A DNS answer that changed after the caller checked the address
        // would be just as unused.
        $port = $this->port($this->serve('tcp://127.0.0.2:0', 1));

        $response = (new Client(timeout: 10.0))->post("http://localhost:{$port}/in", 'body', connectTo: ['127.0.0.2']);

        self::assertSame(200, $response->status);
        self::assertStringStartsWith("POST /in HTTP/1.1\r\n", $response->body);
        self::assertStringContainsString("\r\nhost: localhost:{$port}\r\n", $response->body);
    }

    public function testTheNextAddressIsTriedWhenOneRefusesTheConnection(): void
    {
        $port = $this->port($this->serve('tcp://127.0.0.2:0', 1));

        // Nothing listens on 127.0.0.3 at that port.
        $response = (new Client(timeout: 10.0))->request('GET', "http://hooks.invalid:{$port}/", connectTo: ['127.0.0.3', '127.0.0.2']);

        self::assertSame(200, $response->status);
    }

    public function testAnAddressThatDropsTheConnectionDoesNotTakeTheWholeTimeout(): void
    {
        $port = $this->port($this->serve('tcp://127.0.0.2:0', 1));
        // 127.0.0.4 listens on the same port with a full accept queue: the kernel drops the
        // SYN, as an unreachable or firewalled address does (curl moves on after ~200 ms).
        $silent = stream_socket_server("tcp://127.0.0.4:{$port}", $code, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['socket' => ['backlog' => 0]]));
        self::assertIsResource($silent, "Cannot listen on 127.0.0.4: {$error}");
        $queued = [];
        for ($index = 0; $index < 3; $index++) {
            $queued[] = @stream_socket_client("tcp://127.0.0.4:{$port}", $code, $error, 0.3);
        }

        $started = microtime(true);
        $response = (new Client(timeout: 4.0))->get("http://hooks.invalid:{$port}/", connectTo: ['127.0.0.4', '127.0.0.2']);

        self::assertSame(200, $response->status);
        self::assertLessThan(3.0, microtime(true) - $started);
        unset($queued);
        fclose($silent);
    }

    public function testTheLastConnectionFailureIsThrownWhenNoAddressAnswers(): void
    {
        $port = $this->port($this->serve('tcp://127.0.0.2:0', 0));

        // As without connectTo, a refused connection shows on the first write.
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Connection refused');
        (new Client(timeout: 10.0))->get("http://hooks.invalid:{$port}/", connectTo: ['127.0.0.3', '127.0.0.4']);
    }

    public function testAnIpv6AddressIsPinnedWithOrWithoutBrackets(): void
    {
        $server = @stream_socket_server('tcp://[::1]:0');
        if ($server === false) {
            self::markTestSkipped('This host has no IPv6 loopback.');
        }
        fclose($server);
        $port = $this->port($this->serve('tcp://[::1]:0', 2));
        $client = new Client(timeout: 10.0);

        foreach (['::1', '[::1]'] as $address) {
            $response = $client->get("http://hooks.invalid:{$port}/v6", connectTo: [$address]);
            self::assertSame(200, $response->status, $address);
            self::assertStringContainsString("\r\nhost: hooks.invalid:{$port}\r\n", $response->body);
        }
    }

    /** @return iterable<string, array{array<array-key, mixed>}> */
    public static function invalidConnectTo(): iterable
    {
        yield 'empty list' => [[]];
        yield 'host name' => [['hooks.example.test']];
        yield 'host name after an address' => [['127.0.0.1', 'localhost']];
        yield 'address with port' => [['127.0.0.1:80']];
        yield 'IPv6 zone' => [['fe80::1%eth0']];
        yield 'empty string' => [['']];
        yield 'short IPv4' => [['127.1']];
        yield 'not a string' => [[2130706433]];
        yield 'URL' => [['http://127.0.0.1/']];
    }

    /** @param array<array-key, mixed> $connectTo */
    #[DataProvider('invalidConnectTo')]
    public function testConnectToTakesOnlyIpAddressesAndIsCheckedBeforeConnecting(array $connectTo): void
    {
        // Nothing listens on port 9: connecting first would fail with a RuntimeException.
        $this->expectException(\InvalidArgumentException::class);
        // @phpstan-ignore argument.type (the entries under test are what the type forbids)
        (new Client(timeout: 1.0))->get('http://127.0.0.1:9/', connectTo: $connectTo);
    }

    public function testASameHostRedirectStaysOnThePinnedAddress(): void
    {
        $port = $this->port($this->serve('tcp://127.0.0.2:0', 2));

        $response = (new Client(timeout: 10.0))->get(
            "http://hooks.invalid:{$port}/redirect-to/HOOKS.invalid:{$port}/landing",
            connectTo: ['127.0.0.2'],
        );

        self::assertSame(200, $response->status);
        self::assertStringStartsWith("GET /landing HTTP/1.1\r\n", $response->body);
    }

    public function testARedirectToAnotherHostIsHandedBackInsteadOfFollowed(): void
    {
        // The vetted server sends the request to an address the caller never checked (as a
        // metadata endpoint or 127.0.0.1 would be). The second server takes one connection:
        // the probe below only gets it if the client did not.
        $pinned = $this->port($this->serve('tcp://127.0.0.2:0', 1));
        $other = $this->serve('tcp://127.0.0.3:0', 1);

        $response = (new Client(timeout: 10.0))->get(
            "http://hooks.invalid:{$pinned}/redirect-to/{$other}/landing",
            connectTo: ['127.0.0.2'],
        );

        self::assertSame(302, $response->status);
        self::assertSame("http://{$other}/landing", $response->header('location'));
        $probe = (new Client(timeout: 10.0))->get("http://{$other}/probe");
        self::assertStringStartsWith("GET /probe HTTP/1.1\r\n", $probe->body);
    }

    public function testARedirectToAnotherNameIsHandedBackWithoutResolvingIt(): void
    {
        // A trailing dot or another name is another host: no DNS lookup, no error, the 302.
        $port = $this->port($this->serve('tcp://127.0.0.2:0', 2));
        $client = new Client(timeout: 10.0);

        foreach (["other.invalid:{$port}", "hooks.invalid.:{$port}"] as $authority) {
            $response = $client->get("http://hooks.invalid:{$port}/redirect-to/{$authority}/landing", connectTo: ['127.0.0.2']);
            self::assertSame(302, $response->status, $authority);
            self::assertSame("http://{$authority}/landing", $response->header('location'));
        }
    }

    #[RequiresPhpExtension('openssl')]
    public function testHttpsVerifiesTheCertificateAgainstTheUrlHost(): void
    {
        [$ca, $server] = $this->certificates('hooks.example.test');
        $port = $this->port($this->serve('tls://127.0.0.2:0', 2, $server));

        // The client runs in a PHP process that trusts the test CA.
        [$code, $output] = $this->clientTrusting($ca, "https://hooks.example.test:{$port}/tls", ['127.0.0.2']);
        self::assertSame(0, $code, $output);
        self::assertStringStartsWith('200 GET /tls HTTP/1.1', $output);
        self::assertStringContainsString("host: hooks.example.test:{$port}", $output);

        // The same address under a name the certificate does not hold fails verification: the
        // name checked is the URL host, never the pinned address.
        [$code, $output] = $this->clientTrusting($ca, "https://other.example.test:{$port}/tls", ['127.0.0.2']);
        self::assertSame(1, $code, $output);
        self::assertStringContainsString('TLS negotiation failed.', $output);
    }

    /**
     * @param list<string> $connectTo
     * @return array{0: int, 1: string} exit code and output
     */
    private function clientTrusting(string $ca, string $url, array $connectTo): array
    {
        $client = <<<'PHP'
            // Under the pam binary (PHP_BINARY in `pam test`) the runtime is already loaded.
            if (!class_exists('Pam\\Http\\Client', false)) {
                require $argv[1] . '/runtime/async.php';
                require $argv[1] . '/runtime/http_client.php';
            }
            try {
                $response = (new Pam\Http\Client(timeout: 10.0))->get($argv[2], connectTo: json_decode($argv[3], true));
                echo $response->status, ' ', $response->body;
            } catch (Throwable $failure) {
                echo get_class($failure), ': ', $failure->getMessage();
                exit(1);
            }
            PHP;
        $process = proc_open(
            [PHP_BINARY, '-d', "openssl.cafile={$ca}", '-r', $client, dirname(__DIR__, 3), $url, json_encode($connectTo, JSON_THROW_ON_ERROR)],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output];
    }

    /** @return array{0: string, 1: string} the CA certificate and the server's certificate and key (PEM files) */
    private function certificates(string $name): array
    {
        $this->directory = (string) tempnam(sys_get_temp_dir(), 'pam-connect-to-');
        unlink($this->directory);
        mkdir($this->directory, 0700);
        $config = $this->directory . '/openssl.cnf';
        file_put_contents($config, "[req]\ndistinguished_name = dn\n[dn]\n[ca]\nbasicConstraints = critical, CA:TRUE\nkeyUsage = critical, keyCertSign\n[leaf]\nbasicConstraints = critical, CA:FALSE\nsubjectAltName = DNS:{$name}\n");
        $options = ['config' => $config, 'digest_alg' => 'sha256', 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'private_key_bits' => 2048];

        $caKey = openssl_pkey_new($options);
        self::assertNotFalse($caKey);
        $caRequest = openssl_csr_new(['commonName' => 'PAM connectTo test CA'], $caKey, $options);
        self::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $caRequest);
        $caCertificate = openssl_csr_sign($caRequest, null, $caKey, 1, $options + ['x509_extensions' => 'ca'], 1);
        self::assertNotFalse($caCertificate);

        $key = openssl_pkey_new($options);
        self::assertNotFalse($key);
        $request = openssl_csr_new(['commonName' => $name], $key, $options);
        self::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $request);
        $certificate = openssl_csr_sign($request, $caCertificate, $caKey, 1, $options + ['x509_extensions' => 'leaf'], 2);
        self::assertNotFalse($certificate);

        self::assertTrue(openssl_x509_export($caCertificate, $caPem));
        self::assertTrue(openssl_x509_export($certificate, $certificatePem));
        self::assertTrue(openssl_pkey_export($key, $keyPem, null, $options));
        file_put_contents($this->directory . '/ca.pem', $caPem);
        file_put_contents($this->directory . '/server.pem', $certificatePem . $keyPem);

        return [$this->directory . '/ca.pem', $this->directory . '/server.pem'];
    }

    /** Starts ECHO_SERVER for `$connections` connections and returns the address it bound. */
    private function serve(string $address, int $connections, ?string $certificate = null): string
    {
        $arguments = [PHP_BINARY, '-r', self::ECHO_SERVER, $address, (string) $connections];
        if ($certificate !== null) {
            $arguments[] = $certificate;
        }
        $process = proc_open($arguments, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $this->processes[] = [$process, $pipes];
        $bound = trim((string) fgets($pipes[1]));
        if ($bound === '' || str_starts_with($bound, 'error')) {
            // Only now: reading its stderr waits for the server to exit.
            self::fail("The test server did not start: {$bound} " . stream_get_contents($pipes[2]));
        }

        return $bound;
    }

    private function port(string $bound): int
    {
        self::assertMatchesRegularExpression('/:\d+$/D', $bound);

        return (int) substr($bound, (int) strrpos($bound, ':') + 1);
    }
}
