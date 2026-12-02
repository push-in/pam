<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

$port = (int) (getenv('PAM_PORT') ?: 3000);

// Client address behind a trusted proxy (X-Forwarded-For) and the per-client
// rate limit keyed on it.
Server::create(static function (Request $request, Response $response): mixed {
    return $response->send((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
})->listen($port, '127.0.0.1', [
    'trustedProxies' => ['127.0.0.1', '10.0.0.0/8'],
    'rateLimitPerSecond' => 2,
]);
