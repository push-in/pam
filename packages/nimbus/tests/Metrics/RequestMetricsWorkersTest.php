<?php

declare(strict_types=1);

namespace Nimbus\Tests\Metrics;

use Nimbus\Metrics\RequestMetrics;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * `pam start --workers 2 --task-workers 1` on Fixtures/workers-server.php: PAM boots the
 * application once and forks the three workers from it, so each worker must report its own
 * memory series. Runs when PAM_BINARY names a `pam` executable (2.2.43 or newer forks after boot).
 */
#[CoversClass(RequestMetrics::class)]
final class RequestMetricsWorkersTest extends TestCase
{
    /** @var resource|null */
    private $server = null;

    private string $log = '';

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server, 15);
            for ($i = 0; $i < 100 && proc_get_status($this->server)['running']; $i++) {
                usleep(50_000);
            }
            if (proc_get_status($this->server)['running']) {
                proc_terminate($this->server, 9);
            }
            proc_close($this->server);
        }
        if ($this->log !== '' && is_file($this->log)) {
            unlink($this->log);
        }
    }

    public function testEveryForkedWorkerReportsItsOwnMemorySeries(): void
    {
        $pam = getenv('PAM_BINARY');
        if (!is_string($pam) || $pam === '' || !is_executable($pam)) {
            self::markTestSkipped('Set PAM_BINARY to a pam executable to run the cluster test.');
        }
        [$port, $admin] = [self::freePort(), self::freePort()];
        $this->log = (string) tempnam(sys_get_temp_dir(), 'nimbus-metrics-');
        $server = proc_open(
            [$pam, 'start', __DIR__ . '/Fixtures/workers-server.php', '--workers', '2', '--task-workers', '1',
                '--admin-address', '127.0.0.1:' . $admin],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $this->log, 'w'], 2 => ['file', $this->log, 'w']],
            $pipes,
            null,
            ['PAM_PORT' => (string) $port, 'PAM_OPCACHE_FILE_CACHE' => '0'] + getenv(),
        );
        self::assertIsResource($server);
        $this->server = $server;

        $workers = [];
        for ($i = 0; $i < 400 && count($workers) < 2; $i++) {
            $body = self::get($port, '/');
            if ($body === null) {
                usleep(50_000);
                continue;
            }
            $decoded = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded, $body);
            $worker = $decoded['worker'] ?? null;
            self::assertIsString($worker, $body);
            $workers[$worker] = true;
        }
        self::assertSame(['1', '2'], self::sorted(array_map('strval', array_keys($workers))), 'Requests reached both HTTP workers. ' . $this->logTail());

        // The task worker reports after its first tick, about a second after it started.
        $text = '';
        for ($i = 0; $i < 100 && !str_contains($text, "nimbus_workers 3\n"); $i++) {
            usleep(100_000);
            $text = (string) self::get($port, '/metrics/app');
        }
        preg_match_all('/^nimbus_worker_resident_memory_bytes\{worker="([^"]+)"\} [1-9]\d*$/m', $text, $series);
        self::assertSame(['1', '2', '3'], self::sorted($series[1]), $text);
        self::assertStringContainsString("nimbus_workers 3\n", $text);
        self::assertStringContainsString("pam_cluster_workers 3\n", (string) self::get($admin, '/metrics'));
        // Ticks are not HTTP requests: only the GETs above have a duration.
        self::assertDoesNotMatchRegularExpression('/^http_server_request_duration_seconds_count\{http_request_method="POST"/m', $text);
    }

    private static function get(int $port, string $path): ?string
    {
        $socket = @stream_socket_client('tcp://127.0.0.1:' . $port, $code, $message, 1.0);
        if ($socket === false) {
            return null;
        }
        stream_set_timeout($socket, 5);
        fwrite($socket, "GET {$path} HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
        $response = (string) stream_get_contents($socket);
        fclose($socket);
        [$head, $body] = explode("\r\n\r\n", $response, 2) + [1 => ''];
        return str_starts_with($head, 'HTTP/1.1 200') ? $body : null;
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        return (int) substr($name, strrpos($name, ':') + 1);
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private static function sorted(array $values): array
    {
        sort($values);
        return $values;
    }

    private function logTail(): string
    {
        return 'Log: ' . substr((string) @file_get_contents($this->log), -2000);
    }
}
