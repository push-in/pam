<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

// /hold keeps its worker's loop busy (synchronous work), so connections a
// sibling hands to it wait in its inbox until it is done.
Server::create(static fn (Request $request, Response $response): Response => match ($request->path) {
    '/e' => throw new RuntimeException('unhandled'),
    '/hold' => (static function () use ($response): Response {
        usleep(700_000);
        return $response->send((string) getmypid());
    })(),
    default => $response->send('ok'),
})->listen((int) (getenv('PAM_PORT') ?: 3000));
