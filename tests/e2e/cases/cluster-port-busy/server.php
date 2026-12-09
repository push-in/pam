<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

// Another program already listens on the port: a socket without SO_REUSEPORT.
// The cluster's workers cannot bind it, so the supervisor must stop with
// PAM-E004 (exit 70) instead of forking workers again until it is killed.
$busy = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($busy === false) {
    fwrite(STDERR, "cannot open the blocking socket: {$error}\n");
    exit(1);
}
$port = (int) substr((string) strrchr((string) stream_socket_get_name($busy, false), ':'), 1);

Server::create(static fn (Request $request, Response $response): Response => $response->send('unreachable'))
    ->listen($port, '127.0.0.1');
