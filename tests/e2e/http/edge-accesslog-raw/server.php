<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

$port = (int) (getenv('PAM_PORT') ?: 3000);

// accessLogRedactQuery: false (the query as received).
Server::create(static function (Request $request, Response $response): mixed {
    return match ($request->path) {
        '/fail' => $response->status(503)->send('unavailable'),
        default => $response->send('logged'),
    };
})->listen($port, '127.0.0.1', [
    'accessLog' => true,
    'accessLogRedactQuery' => false,
]);
