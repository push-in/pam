<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

$port = (int) (getenv('PAM_PORT') ?: 3000);

Server::create(static function (Request $request, Response $response): Response {
    return match ($request->path) {
        '/pid' => $response->send((string) getmypid()),
        '/worker' => $response->send((string) getenv('PAM_WORKER_ID')),
        // A hard crash: the worker dies with the request in flight.
        '/crash' => (static function () use ($response): Response {
            posix_kill(getmypid(), SIGKILL);
            return $response->send('unreachable');
        })(),
        '/slow' => (static function () use ($response): Response {
            \Pam\Async\delay(1.0);
            return $response->send('slow done');
        })(),
        default => $response->send('ok'),
    };
})->listen($port);
