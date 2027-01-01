<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

$port = (int) (getenv('PAM_PORT') ?: 3000);

// Echoes what the transport read, so a byte lost or mixed up between an idle
// connection's reads shows in the answer.
Server::create(static function (Request $request, Response $response): Response {
    $body = $request->body();
    return $response->json([
        'path' => $request->path,
        'header' => strlen((string) $request->getHeader('x-big', '')),
        'bytes' => strlen($body),
        'md5' => md5($body),
    ]);
})->listen($port);
