<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

// The Host PHP sees: applications glue it in front of REQUEST_URI to build
// the URL of the request.
Server::create(static function (Request $request, Response $response): mixed {
    return $response->json([
        'httpHost' => $_SERVER['HTTP_HOST'] ?? null,
        'protocol' => $_SERVER['SERVER_PROTOCOL'] ?? null,
    ]);
})->listen((int) (getenv('PAM_PORT') ?: 3000), '127.0.0.1');
