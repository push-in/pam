<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

$port = (int) (getenv('PAM_PORT') ?: 3000);
$body64k = str_repeat('x', 65536);
Server::create(static function (Request $request, Response $response) use ($body64k): Response {
    return match ($request->path) {
        '/json' => $response->json(['ok' => true, 'path' => $request->path, 'n' => 42]),
        '/64k' => $response->send($body64k),
        default => $response->send('ok'),
    };
})->listen($port, '127.0.0.1', [
    'tlsCert' => __DIR__ . '/cert.pem',
    'tlsKey' => __DIR__ . '/key.pem',
]);
