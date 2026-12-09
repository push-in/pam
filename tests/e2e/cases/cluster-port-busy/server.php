<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

// Another program already listens on the port: a socket without SO_REUSEPORT,
// held by a child process (a socket this script left open would be
// disconnected before the workers fork). The cluster's workers cannot bind
// it, so the supervisor must stop with PAM-E004 (exit 70) instead of forking
// workers again until it is killed. The holder exits when its stdin closes.
$holder = proc_open(
    ['python3', '-I', '-c', 'import socket, sys
s = socket.socket()
s.bind(("127.0.0.1", 0))
s.listen(1)
print(s.getsockname()[1], flush=True)
sys.stdin.read()'],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w']],
    $pipes,
);
$port = is_resource($holder) ? (int) fgets($pipes[1]) : 0;
if ($port <= 0) {
    fwrite(STDERR, "cannot start the process that holds the port\n");
    exit(1);
}

Server::create(static fn (Request $request, Response $response): Response => $response->send('unreachable'))
    ->listen($port, '127.0.0.1');
