<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

/*
 * The application starts a helper at boot and talks to it over pipes, before
 * the workers exist. Shared by the workers, one request could read the answer
 * meant for another: the pipes are closed before the fork, so a worker reads
 * EOF (and writes EPIPE) instead.
 */
$helper = proc_open(['python3', '-I', '-u', __DIR__ . '/helper.py'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes, __DIR__);
if (!is_resource($helper)) {
    fwrite(STDERR, "cannot start the helper\n");
    exit(1);
}

Server::create(static function (Request $request, Response $response) use ($pipes): Response {
    if ($request->path === '/ask') {
        $token = bin2hex(random_bytes(8));
        $line = @fwrite($pipes[0], "{$token}\n") ? fgets($pipes[1]) : false;
        return $response->json(['pid' => getmypid(), 'sent' => $token, 'got' => $line === false ? null : rtrim($line)]);
    }
    return $response->send('ok');
})->listen((int) (getenv('PAM_PORT') ?: 3000));
