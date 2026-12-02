<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

$port = (int) (getenv('PAM_PORT') ?: 3000);

Server::create(static function (Request $request, Response $response): Response {
    if ($request->path === '/slow') {
        \Pam\Async\delay(0.3);
        return $response->send('slow-done');
    }
    return $response->send('fast-' . ($request->getQuery('i') ?? 'x'));
})->listen($port);
