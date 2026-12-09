<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

// Every worker fails before it is ready, for a reason other than the port: an
// after-fork hook throws. The supervisor must stop with PAM-E004 (exit 70)
// instead of forking workers again until it is killed. The workers never bind
// the port, so this is the readiness check itself, not the busy-port path
// (PAM-E008).
// Linux only: on macOS the supervisor opens the shared listener and prints
// "pam: serving" before it forks.
\Pam\Fork::afterFork(static function (): void {
    throw new RuntimeException('this worker cannot start');
});

Server::create(static fn (Request $request, Response $response): Response => $response->send('unreachable'))
    ->listen(47611, '127.0.0.1');
