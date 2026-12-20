<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

$port = (int) (getenv('PAM_PORT') ?: 3000);

// accessLogRedactQuery as a list: it replaces the default names, and each
// name is compared the way PHP reads it ('.', ' ' and '[' as '_').
Server::create(static function (Request $request, Response $response): mixed {
    return match ($request->path) {
        '/fail' => $response->status(503)->send('unavailable'),
        default => $response->send('logged'),
    };
})->listen($port, '127.0.0.1', [
    'accessLog' => true,
    'accessLogRedactQuery' => ['API.Key', 'Session Id'],
]);
