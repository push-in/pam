<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

$port = (int) (getenv('PAM_PORT') ?: 3000);
// Exactly 1 MiB: 104857 * 10 + 6 bytes.
$payload = str_repeat('abcdefghij', 104857) . 'END-OK';

Server::create(static function (Request $request, Response $response) use ($payload): Response {
    return match ($request->path) {
        '/large' => $response->header('content-type', 'application/octet-stream')->send($payload),
        '/upload-size' => $response->json(['bytes' => strlen($request->body()), 'md5' => md5($request->body())]),
        default => $response->status(404)->send('not found'),
    };
})->listen($port);
