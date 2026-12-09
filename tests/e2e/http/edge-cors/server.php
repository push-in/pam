<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

$port = (int) (getenv('PAM_PORT') ?: 3000);

// CORS (preflight answered by the server, headers on every response) and
// telemetry headers (X-Request-Id, traceparent, Server-Timing).
Server::create(static function (Request $request, Response $response): mixed {
    return match ($request->path) {
        '/vary' => $response->header('Vary', 'Accept-Language')->send('varied'),
        '/request-id' => $response->send((string) ($_SERVER['PAM_REQUEST_ID'] ?? '')),
        default => $response->send($request->method . ' ' . $request->path),
    };
})->listen($port, '127.0.0.1', [
    'corsOrigins' => ['https://app.test'],
    'telemetryHeaders' => true,
]);
