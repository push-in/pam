<?php

declare(strict_types=1);

// TLS app of the C vs Rust benchmark (h1 keep-alive, handshakes, h2, HTTP/3).
// run.sh writes cert.pem/key.pem (EC P-256) next to this file.

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

$port = (int) (getenv('PAM_PORT') ?: 3443);

Server::create(static fn (Request $request, Response $response): Response => $response->send('hello world'))
    ->listen($port, '127.0.0.1', [
        'tlsCert' => __DIR__ . '/cert.pem',
        'tlsKey' => __DIR__ . '/key.pem',
    ]);
