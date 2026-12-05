<?php

declare(strict_types=1);

// HTTP/1.1, h2c, admin-plane and ingress app of the C vs Rust benchmark.
// `close` is `text`; the client sends `Connection: close`.

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

$port = (int) (getenv('PAM_PORT') ?: 3000);
$products = [
    ['id' => 1, 'name' => 'Keyboard', 'price' => 49.9, 'tags' => ['input', 'usb']],
    ['id' => 2, 'name' => 'Mouse', 'price' => 19.9, 'tags' => ['input']],
    ['id' => 3, 'name' => 'Monitor', 'price' => 199.0, 'tags' => ['display']],
];

Server::create(static function (Request $request, Response $response) use ($products): Response {
    return match ($request->path) {
        '/json' => $response->json(['ok' => true, 'items' => $products]),
        default => $response->send('hello world'),
    };
})->listen($port, '127.0.0.1');
