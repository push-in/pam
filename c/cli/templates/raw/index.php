<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;
__SOCKET_SETUP__
Server::create(static fn (Request $request, Response $response): Response => match ($request->path) {
    '/api/ping' => $response->json(['message' => 'pong']),
    default => $response->json(['error' => 'Not Found'], 404),
})->listen((int) (getenv('PAM_PORT') ?: 3000));
