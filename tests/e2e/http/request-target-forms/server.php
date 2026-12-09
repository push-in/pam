<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

// What PHP sees of the request target: REQUEST_URI is what applications glue
// after scheme://HTTP_HOST to build the URL of the request.
Server::create(static function (Request $request, Response $response): mixed {
    return $response->json([
        'path' => $request->path,
        'requestUri' => $_SERVER['REQUEST_URI'] ?? null,
        'httpHost' => $_SERVER['HTTP_HOST'] ?? null,
    ]);
})->listen((int) (getenv('PAM_PORT') ?: 3000), '127.0.0.1');
