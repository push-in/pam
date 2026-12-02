<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

$port = (int) (getenv('PAM_PORT') ?: 3000);

Server::create(static function (Request $request, Response $response): mixed {
    return match ($request->path) {
        '/text' => $response->send('hello world'),
        '/json' => $response->json(['ok' => true, 'name' => 'pam', 'items' => [1, 2, 3]]),
        '/query' => $response->json($request->query()),
        '/echo' => $response
            ->header('x-echo-method', $request->method)
            ->send($request->body()),
        '/echo-json' => $response->json(['received' => $request->json()]),
        '/headers' => $response->json([
            'x-e2e-token' => $request->getHeader('X-E2E-Token'),
            'user-agent-present' => $request->getHeader('user-agent') !== null,
            'missing' => $request->getHeader('x-not-sent', 'default'),
        ]),
        '/created' => $response
            ->status(201)
            ->header('X-Custom', 'custom-value')
            ->header('Cache-Control', 'no-store')
            ->addHeader('X-Multi', 'one')
            ->addHeader('X-Multi', 'two')
            ->cookie('session', 'abc123', ['path' => '/', 'httponly' => true])
            ->send('created'),
        '/no-content' => $response->status(204)->send(null),
        '/return-string' => 'returned plain string',
        default => $response->status(404)->send('not found: ' . $request->path),
    };
})->listen($port);
