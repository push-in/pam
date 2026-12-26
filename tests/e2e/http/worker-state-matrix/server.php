<?php

declare(strict_types=1);

use Pam\Http\Response;
use Pam\Http\Server;

require __DIR__ . '/probes.php';

$port = (int) (getenv('PAM_PORT') ?: 3000);

// Native mode, the one the framework bridges use: superglobals, header(),
// http_response_code(), echo and sessions belong to the request.
Server::createNative(static function (Response $response): Response {
    [$status, $body] = matrix_dispatch((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
    return $response->status($status)->header('Content-Type', 'application/json')->send($body);
})->listen($port);
