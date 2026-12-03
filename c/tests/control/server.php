<?php

declare(strict_types=1);

/*
 * App of c/tests/control/control_it.py: pools, the admin plane and the
 * ingress (routes of tests/fixtures/server.php used by tests/cluster.rs,
 * without its Composer dependencies).
 */

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;
use Pam\WS\Socket;

$port = (int) (getenv('PAM_TEST_PORT') ?: 3000);

$ws = new \Pam\WS\Server();
$ws->on('connection', static function (Socket $socket): void {
    $socket->emit('welcome', ['pool' => getenv('PAM_WORKER_POOL') ?: null]);
    $socket->on('echo', static fn (mixed $data) => $socket->emit('echo', $data));
});

Server::create(static function (Request $request, Response $response): Response {
    $pool = getenv('PAM_WORKER_POOL') ?: null;
    return match ($request->path) {
        '/pool', '/api/pool', '/api/admin/pool', '/a/very-long-prefix/x' => $response->json([
            'pool' => $pool,
            'path' => $request->path,
            'forwardedFor' => $request->getHeader('x-forwarded-for'),
            'forwardedProto' => $request->getHeader('x-forwarded-proto'),
            'workerPool' => $request->getHeader('x-pam-worker-pool'),
        ]),
        '/echo' => $response->send($request->body()),
        '/chunks' => $response->stream((static function (): \Generator {
            for ($i = 0; $i < 3; $i++) {
                yield "chunk-{$i}\n";
            }
        })(), 'text/plain'),
        '/big' => $response->send(str_repeat('x', 1 << 20)),
        // the worker states of the admin plane: Busy while PHP runs
        '/delay' => (static function () use ($response): Response {
            \Pam\Async\delay(1.5);
            return $response->send('delayed');
        })(),
        '/block' => (static function () use ($response): Response {
            usleep(1_500_000);
            return $response->send('blocked');
        })(),
        '/slow' => (static function () use ($response): Response {
            \Pam\Async\delay(0.3);
            return $response->send('slow done');
        })(),
        default => $response->json(['message' => 'pong', 'pool' => $pool]),
    };
})->listen($port);
