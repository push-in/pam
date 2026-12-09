<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

/*
 * The server output goes to a file opened without O_APPEND (`> server.log`).
 * Each request writes one line through the STDERR and STDOUT constants and one
 * through a php://stderr handle opened at boot (a logger set up before the
 * workers fork): all three are dups of fd 1 or 2 and must keep sharing its
 * offset, or the workers write over each other's lines.
 */
$bootStderr = fopen('php://stderr', 'w');

Server::create(static function (Request $request, Response $response) use ($bootStderr): Response {
    if ($request->path === '/line') {
        $n = (int) ($request->query()['n'] ?? 0);
        $pid = getmypid();
        fwrite(STDERR, "e2e-stderr {$n} {$pid}\n");
        fwrite(STDOUT, "e2e-stdout {$n} {$pid}\n");
        fwrite($bootStderr, "e2e-boot {$n} {$pid}\n");
        return $response->send((string) $pid);
    }
    return $response->send('ok');
})->listen((int) (getenv('PAM_PORT') ?: 3000));
