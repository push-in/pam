<?php

declare(strict_types=1);

namespace Nimbus\Tests\Notifications\Fixtures;

/**
 * A real HTTP server in a child process (local-http-server.php), listening on one port of
 * every given address, so tests can see which address a client connected to.
 */
final class LocalHttpServer
{
    public readonly int $port;
    /** @var resource */
    private $process;
    private readonly string $log;

    public function __construct(string ...$hosts)
    {
        $this->log = (string) tempnam(sys_get_temp_dir(), 'nimbus-http-');
        $this->port = self::freePort($hosts[0] ?? '127.0.0.1');
        $command = [PHP_BINARY, __DIR__ . '/local-http-server.php', $this->log];
        foreach ($hosts as $host) {
            $command[] = "tcp://{$host}:{$this->port}";
        }
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException('Cannot start the test HTTP server.');
        }
        $this->process = $process;
        if (trim((string) fgets($pipes[1])) !== 'ready') {
            $this->stop();
            throw new \RuntimeException('Test HTTP server failed: ' . stream_get_contents($pipes[2]));
        }
    }

    /** @return list<string> "<local address> <method> <target>" per request, in order. */
    public function requests(): array
    {
        $lines = file($this->log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        return $lines === false ? [] : $lines;
    }

    public function stop(): void
    {
        proc_terminate($this->process);
        proc_close($this->process);
        @unlink($this->log);
    }

    private static function freePort(string $host): int
    {
        $probe = stream_socket_server("tcp://{$host}:0");
        if ($probe === false) {
            throw new \RuntimeException("Cannot listen on {$host}.");
        }
        $name = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }
}
