<?php

declare(strict_types=1);

namespace Nimbus\Tests\Notifications;

use Nimbus\Notifications\Http\HttpRequest;
use Nimbus\Notifications\Http\PamHttpClient;
use Nimbus\Tests\Notifications\Fixtures\LocalHttpServer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PamHttpClient::class)]
final class PamHttpClientTest extends TestCase
{
    private ?LocalHttpServer $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop();
    }

    public function testResolveBecomesTheRuntimeClientsConnectTo(): void
    {
        // The PAM runtime client itself, from runtime/ of this commit, in a PHP process of its
        // own (the tests of this package run against stubs of the runtime classes).
        $runtime = dirname(__DIR__, 4) . '/runtime';
        if (!is_file("{$runtime}/http_client.php")) {
            self::markTestSkipped('The PAM runtime sources are not next to this package.');
        }
        $this->server = new LocalHttpServer('127.0.0.1', '[::1]');
        $port = $this->server->port;
        $script = <<<'PHP'
            // Under the pam binary the runtime is already loaded.
            if (!class_exists('Pam\\Http\\Client', false)) {
                require $argv[1] . '/async.php';
                require $argv[1] . '/http_client.php';
            }
            // Only the package's classes: its Composer autoloader would also load the stubs.
            spl_autoload_register(static function (string $class) use ($argv): void {
                if (str_starts_with($class, 'Nimbus\\')) {
                    require $argv[2] . '/' . str_replace('\\', '/', substr($class, 7)) . '.php';
                }
            });
            $client = new Nimbus\Notifications\Http\PamHttpClient();
            echo json_encode(Nimbus\Notifications\Http\PamHttpClient::pinsAddresses()), "\n";
            foreach (json_decode($argv[3], true) as [$url, $resolve]) {
                try {
                    echo $client->send(new Nimbus\Notifications\Http\HttpRequest('POST', $url, resolve: $resolve))->status, "\n";
                } catch (Nimbus\Notifications\Http\HttpTransportException $failure) {
                    echo 'failed: ', $failure->getMessage(), "\n";
                }
            }
            PHP;
        $requests = [
            ["http://hooks.invalid:{$port}/close-v4", ['127.0.0.1']],
            ["http://hooks.invalid:{$port}/close-v6", ['::1']],
            ["http://hooks.invalid:{$port}/close-unpinned", []],
        ];
        $process = proc_open(
            [PHP_BINARY, '-r', $script, $runtime, dirname(__DIR__, 2) . '/src', json_encode($requests, JSON_THROW_ON_ERROR)],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $errors);

        // Pinned to each address in turn (the test server keeps a connection alive unless the
        // path starts with /close, and the PAM client reads to the end of the connection). The
        // host, .invalid, never resolves, so without a pin the request fails.
        $lines = explode("\n", trim($output));
        self::assertSame(['true', '200', '200'], array_slice($lines, 0, 3), $output . $errors);
        self::assertStringStartsWith('failed: HTTP request failed: Unable to connect to tcp://hooks.invalid:', $lines[3] ?? '');
        self::assertSame(['127.0.0.1 POST /close-v4', '[::1] POST /close-v6'], $this->server->requests());
    }

    public function testOnARuntimeThatCannotPinAPinnedRequestGoesToTheFallback(): void
    {
        // A Pam\Http\Client with the request() of PAM 2.2.41 and earlier, without connectTo.
        $script = <<<'PHP'
            namespace Pam\Http {
                // Under the pam binary the real runtime is loaded and cannot be replaced; the
                // classes are declared conditionally so that they are not bound at compile time.
                if (class_exists(Client::class, false)) {
                    echo "runtime loaded\n";
                    exit(0);
                } else {
                    final readonly class ClientResponse
                    {
                        public function __construct(public int $status, public array $headers, public string $body)
                        {
                        }
                    }
                    final class Client
                    {
                        public function __construct(float $timeout = 30.0, int $maxResponseBytes = 0, int $maxRedirects = 5)
                        {
                        }
                        public function request(string $method, string $url, array $headers = [], string $body = '', ?object $cancellation = null): ClientResponse
                        {
                            return new ClientResponse(200, [], "runtime {$url}");
                        }
                    }
                }
            }
            namespace {
                spl_autoload_register(static function (string $class) use ($argv): void {
                    if (str_starts_with($class, 'Nimbus\\')) {
                        require $argv[1] . '/' . str_replace('\\', '/', substr($class, 7)) . '.php';
                    }
                });
                use Nimbus\Notifications\Http\{HttpClient, HttpRequest, HttpResponse, PamHttpClient};
                $fallback = new class implements HttpClient {
                    public function send(HttpRequest $request): HttpResponse
                    {
                        return new HttpResponse(204, [], 'fallback ' . implode(',', $request->resolve));
                    }
                };
                echo json_encode(PamHttpClient::pinsAddresses()), "\n";
                $pinned = new HttpRequest('POST', 'https://hooks.example.test/in', resolve: ['203.0.113.7']);
                echo (new PamHttpClient($fallback))->send($pinned)->body, "\n";
                // Without a fallback the request resolves the host, as before 2.2.43.
                echo (new PamHttpClient())->send($pinned)->body, "\n";
                echo (new PamHttpClient($fallback))->send(new HttpRequest('POST', 'https://hooks.example.test/plain'))->body, "\n";
            }
            PHP;
        $process = proc_open(
            [PHP_BINARY, '-r', $script, dirname(__DIR__, 2) . '/src'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $errors);
        if ($output === "runtime loaded\n") {
            self::markTestSkipped('PHP_BINARY is pam, whose own runtime cannot be swapped for an older one.');
        }

        self::assertSame(
            "false\nfallback 203.0.113.7\nruntime https://hooks.example.test/in\nruntime https://hooks.example.test/plain\n",
            $output,
            $errors,
        );
    }
}
