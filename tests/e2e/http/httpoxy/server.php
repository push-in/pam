<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

// httpoxy (CVE-2016-5385): a client's "Proxy:" header must never become
// $_SERVER['HTTP_PROXY'], where HTTP clients look for the operator's proxy.
// The header itself stays readable, and the operator's HTTP_PROXY
// environment variable (set in this case's env file) is untouched.
$port = (int) (getenv('PAM_PORT') ?: 3000);

Server::create(static function (Request $request, Response $response): mixed {
    return $response->json([
        'serverHasProxy' => array_key_exists('HTTP_PROXY', $_SERVER),
        'header' => $request->getHeader('proxy'),
        'env' => getenv('HTTP_PROXY'),
        'forwardedFor' => $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null,
        'proxyAuthorization' => $_SERVER['HTTP_PROXY_AUTHORIZATION'] ?? null,
    ]);
})->listen($port);
