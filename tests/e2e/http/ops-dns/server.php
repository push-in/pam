<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;
use Pam\Net\Dns;

$port = (int) (getenv('PAM_PORT') ?: 3000);

Server::create(static function (Request $request, Response $response): Response {
    try {
        return match ($request->path) {
            '/localhost' => $response->json(['addresses' => Dns::resolve('localhost')]),
            '/literal' => $response->json(['addresses' => Dns::resolve('127.0.0.1')]),
            '/missing' => $response->json(['addresses' => Dns::resolve('pam-e2e-no-such-host.invalid')]),
            default => $response->status(404)->send('not found'),
        };
    } catch (\Throwable $error) {
        return $response->status(500)->json(['error' => $error->getMessage()]);
    }
})->listen($port);
