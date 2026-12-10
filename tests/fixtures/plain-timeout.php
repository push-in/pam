<?php

declare(strict_types=1);

// A handler without a framework: the runtime itself answers and logs
// Pam\Http\RequestTimedOut. The stuck check gets a password, which the log
// must not carry (push-in/pam-team#338).

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

function verify_login(string $user, string $password): bool
{
    // A check that keeps the CPU past requestTimeoutMs.
    $spins = 0;
    while ($spins >= 0) {
        $spins = ($spins + 1) & 0x3fffffff;
    }

    return $user === $password;
}

Server::create(static fn (Request $request, Response $response): Response => $request->path === '/login'
    ? $response->send(verify_login('alice', 'Tr0ub4dor&3') ? 'in' : 'out')
    : $response->json(['message' => 'pong']))->listen((int) getenv('PAM_TEST_PORT'), '127.0.0.1', [
    'requestTimeoutMs' => (int) (getenv('PAM_TEST_REQUEST_TIMEOUT') ?: 30_000),
]);
