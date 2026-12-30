<?php

declare(strict_types=1);

// A body sent as JSON reaches the application as it came: $_POST stays empty (PHP
// parses only form bodies into it), the raw body is intact and Request::json()
// decodes it, or throws for a body that is not JSON, so the application chooses
// the 4xx.
use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

$port = (int) (getenv('PAM_PORT') ?: 3000);

Server::create(static function (Request $request, Response $response): mixed {
    if ($request->path === '/parsed') {
        return $response->json(['parsed' => $_POST, 'raw' => $request->body()]);
    }
    if ($request->path === '/json') {
        try {
            return $response->json(['json' => $request->json()]);
        } catch (\JsonException) {
            return $response->json(['message' => 'The request body must be JSON.'], 422);
        }
    }
    return $response->status(404)->send('not found: ' . $request->path);
})->listen($port);
