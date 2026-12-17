<?php

declare(strict_types=1);

namespace Pam\Octane\Tests;

use PHPUnit\Framework\TestCase;

/**
 * CacheResponse in front of PAM's real edge page cache: a JSON variant that
 * an XHR request stored is never served to a browser that asked for HTML.
 * Starts `pam start` (PAM_BINARY, or `pam` on PATH) with `responseCache`.
 */
final class EdgeCacheVaryTest extends TestCase
{
    /** @var resource|null */
    private $process = null;

    private string $directory = '';

    protected function tearDown(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process, 15);
            $deadline = microtime(true) + 10;
            while (proc_get_status($this->process)['running'] && microtime(true) < $deadline) {
                usleep(50_000);
            }
            if (proc_get_status($this->process)['running']) {
                proc_terminate($this->process, 9);
            }
            proc_close($this->process);
        }
        if ($this->directory !== '') {
            @unlink("{$this->directory}/server.php");
            @unlink("{$this->directory}/server.log");
            @rmdir($this->directory);
        }
    }

    public function testAnXhrVariantIsNotServedToABrowser(): void
    {
        $port = $this->serve();

        $xhr = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => '*/*'];
        $browser = ['Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8'];

        $first = $this->get($port, '/catalog', $xhr);
        self::assertSame('{"format":"json"}', $first['body']);
        self::assertSame('HIT', $this->get($port, '/catalog', $xhr)['headers']['x-pam-cache'] ?? null, 'the JSON variant is stored');

        $html = $this->get($port, '/catalog', $browser);
        self::assertSame('<p>html</p>', $html['body'], 'a browser gets HTML, not the stored JSON');
        self::assertNotSame('HIT', $html['headers']['x-pam-cache'] ?? null);

        $again = $this->get($port, '/catalog', $browser);
        self::assertSame('<p>html</p>', $again['body']);
        self::assertSame('HIT', $again['headers']['x-pam-cache'] ?? null, 'the HTML variant is stored on its own');
        self::assertSame('{"format":"json"}', $this->get($port, '/catalog', $xhr)['body']);
        self::assertSame('Accept, X-Requested-With, X-PJAX', $first['headers']['vary'] ?? null);
    }

    public function testAPjaxVariantIsNotServedToAnXhr(): void
    {
        $port = $this->serve();

        // Laravel's expectsJson() is false for a PJAX request even with
        // X-Requested-With and Accept: */*, so it gets HTML on the XHR's key.
        $pjax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => '*/*', 'X-PJAX' => 'true'];
        $xhr = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => '*/*'];

        self::assertSame('<p>html</p>', $this->get($port, '/catalog', $pjax)['body']);
        self::assertSame('HIT', $this->get($port, '/catalog', $pjax)['headers']['x-pam-cache'] ?? null, 'the PJAX variant is stored');

        $json = $this->get($port, '/catalog', $xhr);
        self::assertSame('{"format":"json"}', $json['body'], 'an XHR gets JSON, not the stored PJAX HTML');
        self::assertNotSame('HIT', $json['headers']['x-pam-cache'] ?? null);
        self::assertSame('HIT', $this->get($port, '/catalog', $xhr)['headers']['x-pam-cache'] ?? null, 'the XHR variant is stored on its own');
    }

    private function serve(): int
    {
        $binary = $this->binary();
        if ($binary === null) {
            self::markTestSkipped('The edge page cache needs the pam binary (PAM_BINARY or pam on PATH).');
        }
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($probe);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        $this->directory = sys_get_temp_dir().'/pam-octane-edge-vary-'.getmypid();
        @mkdir($this->directory, 0700, true);
        file_put_contents("{$this->directory}/server.php", $this->script());
        $environment = ['PAM_PORT' => (string) $port] + getenv();
        $process = proc_open(
            [$binary, 'start', "{$this->directory}/server.php", '--workers', '1'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', "{$this->directory}/server.log", 'a'], 2 => ['file', "{$this->directory}/server.log", 'a']],
            $pipes,
            $this->directory,
            $environment,
        );
        self::assertIsResource($process);
        $this->process = $process;

        $deadline = microtime(true) + 30;
        while (microtime(true) < $deadline) {
            if (!proc_get_status($process)['running']) {
                self::fail('pam start exited: '.file_get_contents("{$this->directory}/server.log"));
            }
            $socket = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $error, 0.2);
            if (is_resource($socket)) {
                fclose($socket);

                return $port;
            }
            usleep(100_000);
        }
        self::fail('pam start did not listen in 30 s: '.file_get_contents("{$this->directory}/server.log"));
    }

    private function binary(): ?string
    {
        $configured = getenv('PAM_BINARY');
        if (is_string($configured) && $configured !== '' && is_executable($configured)) {
            return $configured;
        }
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
            if ($directory !== '' && is_executable("{$directory}/pam")) {
                return "{$directory}/pam";
            }
        }

        return null;
    }

    /** The app: Laravel requests through the real middleware, answered as JSON or HTML by `expectsJson()`, as the exception handler does. */
    private function script(): string
    {
        $autoload = var_export(dirname(__DIR__).'/vendor/autoload.php', true);

        return <<<PHP
            <?php
            declare(strict_types=1);
            require {$autoload};

            use Illuminate\\Http\\JsonResponse;
            use Illuminate\\Http\\Request;
            use Illuminate\\Http\\Response;
            use Pam\\Octane\\Http\\Middleware\\CacheResponse;

            \\Pam\\Http\\Server::create(static function (\\Pam\\Http\\Request \$request, \\Pam\\Http\\Response \$response): mixed {
                \$server = [];
                foreach (\$request->headers() as \$name => \$values) {
                    \$server['HTTP_'.strtoupper(str_replace('-', '_', \$name))] = implode(', ', \$values);
                }
                \$laravel = Request::create(\$request->path, \$request->method, [], [], [], \$server);
                \$marked = (new CacheResponse())->handle(
                    \$laravel,
                    static fn (Request \$request) => \$request->expectsJson()
                        ? new JsonResponse(['format' => 'json'])
                        : new Response('<p>html</p>'),
                    '600',
                );
                \$response->status(\$marked->getStatusCode());
                foreach (\$marked->headers->allPreserveCaseWithoutCookies() as \$name => \$values) {
                    foreach (\$values as \$value) {
                        \$response->addHeader((string) \$name, (string) \$value);
                    }
                }

                return \$response->send((string) \$marked->getContent());
            })->listen((int) getenv('PAM_PORT'), '127.0.0.1', ['responseCache' => true]);
            PHP;
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function get(int $port, string $path, array $headers): array
    {
        $socket = stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $error, 5);
        self::assertIsResource($socket, "connecting to 127.0.0.1:{$port} failed ({$errno}): ".($error ?? 'no error message'));
        stream_set_timeout($socket, 10);
        $request = "GET {$path} HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n";
        foreach ($headers as $name => $value) {
            $request .= "{$name}: {$value}\r\n";
        }
        fwrite($socket, $request."\r\n");
        $raw = (string) stream_get_contents($socket);
        fclose($socket);

        [$head, $body] = explode("\r\n\r\n", $raw, 2) + ['', ''];
        $lines = explode("\r\n", $head);
        $status = (int) (explode(' ', (string) array_shift($lines))[1] ?? 0);
        $parsed = [];
        foreach ($lines as $line) {
            [$name, $value] = explode(':', $line, 2) + ['', ''];
            $parsed[strtolower(trim($name))] = trim($value);
        }
        if (str_contains(strtolower($parsed['transfer-encoding'] ?? ''), 'chunked')) {
            $body = self::unchunk($body);
        }

        return ['status' => $status, 'headers' => $parsed, 'body' => $body];
    }

    private static function unchunk(string $body): string
    {
        $out = '';
        while (($line = strpos($body, "\r\n")) !== false) {
            $size = hexdec(trim(substr($body, 0, $line)));
            if ($size === 0) {
                break;
            }
            $out .= substr($body, $line + 2, (int) $size);
            $body = substr($body, $line + 2 + (int) $size + 2);
        }

        return $out;
    }
}
