<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

$port = (int) (getenv('PAM_PORT') ?: 3000);

Server::create(static function (Request $request, Response $response): Response {
    return match ($request->path) {
        '/' => $response->send('ok'),
        '/info' => $response->send(sprintf(
            '%s scheme=%s',
            $_SERVER['SERVER_PROTOCOL'] ?? '-',
            $_SERVER['REQUEST_SCHEME'] ?? '-',
        )),
        // Symfony's runtime mode, on every protocol (push-in/pam-team#139).
        '/runtime-mode' => $response->send((string) ($_SERVER['APP_RUNTIME_MODE'] ?? '-')),
        '/slow' => (static function () use ($response): Response {
            \Pam\Async\delay(0.3);
            return $response->send('slow-done');
        })(),
        '/upload-size' => $response->json(['bytes' => strlen($request->body()), 'md5' => md5($request->body())]),
        '/chunks-delayed' => $response->stream((static function (): \Generator {
            for ($i = 0; $i < 3; $i++) {
                \Pam\Async\delay(0.05);
                yield "tick-{$i}\n";
            }
        })(), 'text/plain'),
        default => $response->status(404)->send('not found'),
    };
})->listen($port);
