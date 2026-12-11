<?php

declare(strict_types=1);

// A failed fread()/fwrite() becomes a RuntimeException that names the cause, and
// the notice PHP raises for it reaches neither the log nor the application's error
// handler: with a handler that turns notices into ErrorException, as Laravel and
// Symfony install, the exception type must stay the same (#500).

use Pam\Http\Client;
use Pam\Stream\Streams;
use Pam\Task\ProcessPool;

use function Pam\Async\read;

$handlerCalls = 0;
if (($argv[1] ?? '') === 'strict') {
    set_error_handler(static function (int $level, string $message) use (&$handlerCalls): bool {
        ++$handlerCalls;
        throw new ErrorException($message, 0, $level);
    });
}

/** @return array{class: string, message: string} */
function outcome(callable $operation): array
{
    try {
        $operation();
        return ['class' => '', 'message' => 'no exception'];
    } catch (Throwable $error) {
        return ['class' => $error::class, 'message' => $error->getMessage()];
    }
}

function closedPort(): int
{
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    $name = stream_socket_get_name($listener, false);
    fclose($listener);
    return (int) substr($name, strrpos($name, ':') + 1);
}

$results = [];

$results['pipe'] = outcome(static function (): void {
    $process = proc_open(['true'], [0 => ['pipe', 'r']], $pipes);
    while (proc_get_status($process)['running']) {
        usleep(10_000);
    }
    Streams::writable($pipes[0], 65_536)->write('hello', 1.0);
});

$port = closedPort();
$client = new Client(timeout: 3.0);
$results['refusedGet'] = outcome(static fn () => $client->request('GET', "http://127.0.0.1:{$port}/"));
$results['refusedPost'] = outcome(
    static fn () => $client->request('POST', "http://127.0.0.1:{$port}/", [], str_repeat('x', 65_536)),
);

$results['reset'] = outcome(static function (): void {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $connection = stream_socket_client('tcp://' . stream_socket_get_name($server, false));
    $peer = socket_import_stream(stream_socket_accept($server));
    // SO_LINGER 0: close() sends RST, so the next read fails with ECONNRESET.
    socket_set_option($peer, SOL_SOCKET, SO_LINGER, ['l_onoff' => 1, 'l_linger' => 0]);
    socket_close($peer);
    read($connection, 8192, 1.0);
});

// fread() on a directory fails with EISDIR and a notice.
$results['directory'] = outcome(static fn () => read(fopen(__DIR__, 'r'), 8192, 1.0));

// The child exits without reading its 1 MiB stdin: the pool still returns its result.
$process = outcome(static function () use (&$exitCode): void {
    $exitCode = (new ProcessPool())->run(['/bin/sh', '-c', 'exit 3'], str_repeat('x', 1 << 20))->exitCode;
});

// The application's handler is the active one again after the stream calls.
$callsBefore = $handlerCalls;
$handlerRestored = null;
if (($argv[1] ?? '') === 'strict') {
    $handlerRestored = false;
    try {
        trigger_error('fixture notice', E_USER_NOTICE);
    } catch (ErrorException) {
        $handlerRestored = $handlerCalls === $callsBefore + 1;
    }
}

echo json_encode([
    'results' => $results,
    'process' => $process,
    'processExitCode' => $exitCode ?? null,
    'handlerCallsDuringStreams' => $callsBefore,
    'handlerRestored' => $handlerRestored,
], JSON_THROW_ON_ERROR), PHP_EOL;
