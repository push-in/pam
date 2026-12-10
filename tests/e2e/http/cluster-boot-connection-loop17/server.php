<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

/*
 * The application opens a connection at boot, before the workers exist (a
 * database client, a cache warm-up). Each worker must get its own connection:
 * the shared one is disconnected before the fork and the first write fails,
 * so the client reconnects. Pam\Fork hooks run in every worker.
 */
$process = proc_open(
    ['python3', '-I', __DIR__ . '/backend.py'],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w']],
    $pipes,
    __DIR__,
);
if (!is_resource($process)) {
    fwrite(STDERR, "cannot start the backend\n");
    exit(1);
}
$backendPort = (int) fgets($pipes[1]);
// The pipes are done: a pipe left open at boot is closed before the workers
// fork (the backend lives until the process that started it ends).
fclose($pipes[0]);
fclose($pipes[1]);
$connect = static fn () => stream_socket_client('tcp://127.0.0.1:' . $backendPort, $errno, $error, 5);
$backend = $connect();
fwrite($backend, "boot\n");
fgets($backend);

// An adapter gives the runtime a WebSocket node id, which must differ per worker.
(new \Pam\WS\Server())->adapter(new \Pam\WS\InMemoryAdapter());

$forked = 0;
pam_on_fork(static function () use (&$forked): void {
    $forked = getmypid();
});

Server::create(static function (Request $request, Response $response) use (&$backend, &$forked, $connect): Response {
    $pid = getmypid();
    if ($request->path === '/ask') {
        $line = false;
        if (@fwrite($backend, "{$pid}\n") !== false) {
            $line = fgets($backend);
        }
        if ($line === false) { // disconnected before the fork: reconnect
            $backend = $connect();
            fwrite($backend, "{$pid}\n");
            $line = fgets($backend);
        }
        return $response->json(['pid' => $pid, 'reply' => trim((string) $line)]);
    }
    if ($request->path === '/state') {
        // ?hold=<ms> keeps this worker busy in PHP, so it cannot accept: the
        // test sends its other requests meanwhile and they reach the sibling.
        $hold = min(1000, max(0, (int) ($request->query()['hold'] ?? 0)));
        if ($hold > 0) {
            usleep($hold * 1000);
        }
        $node = (new \ReflectionProperty(\Pam\Internal\Runtime::class, 'nodeId'))->getValue();
        return $response->json(['pid' => $pid, 'forkHookRan' => $forked === $pid, 'node' => $node]);
    }
    return $response->send('ok');
})->listen((int) (getenv('PAM_PORT') ?: 3000));
