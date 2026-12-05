<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

$port = (int) (getenv('PAM_PORT') ?: 3000);

// No corsOrigins: CORS preflights reach the application, whose own CORS
// middleware answers them (PAM 2.2.28).
Server::create(static function (Request $request, Response $response): mixed {
    if ($request->method === 'OPTIONS' && $request->path === '/preflight') {
        return $response->status(204)
            ->header('Access-Control-Allow-Origin', 'https://app.example')
            ->header('Access-Control-Allow-Methods', 'PUT')
            ->header('X-Preflight', 'application')
            ->send('');
    }
    return $response->send($request->method . ' ' . $request->path);
})->listen($port, '127.0.0.1', ['telemetryHeaders' => true]);
