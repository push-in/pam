<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;
use Pam\Signal\Signal;

$port = (int) (getenv('PAM_PORT') ?: 3000);

Server::create(static function (Request $request, Response $response): Response {
    try {
        return match ($request->path) {
            '/wait' => (static function () use ($response): Response {
                // SIGWINCH (28) from a detached helper shortly after the wait starts
                exec('(sleep 0.2; kill -WINCH ' . getmypid() . ') > /dev/null 2>&1 &');
                return $response->json(['signal' => Signal::wait(28, 5.0)]);
            })(),
            '/timeout' => $response->json(['signal' => Signal::wait(10, 0.1)]),
            '/forbidden' => $response->json(['signal' => Signal::wait(9, 1.0)]),
            default => $response->status(404)->send('not found'),
        };
    } catch (\Throwable $error) {
        return $response->status(500)->json(['error' => $error->getMessage()]);
    }
})->listen($port);
