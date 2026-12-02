<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

$port = (int) (getenv('PAM_PORT') ?: 3000);

// Prometheus endpoint (token protected, custom path) and route metrics.
Server::create(static function (Request $request, Response $response): mixed {
    return match ($request->path) {
        '/users/42' => $response->header('X-Pam-Route-Template', '/users/{id}')->send('user'),
        default => $response->status(404)->send('not found: ' . $request->path),
    };
})->listen($port, '127.0.0.1', [
    'metricsPath' => '/_metrics',
    'metricsToken' => 'metrics-e2e-token',
    'routeMetrics' => true,
]);
