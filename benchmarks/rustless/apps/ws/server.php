<?php

declare(strict_types=1);

// WebSocket echo app of the C vs Rust benchmark: `/ws`, event `echo`.

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;
use Pam\WS\Socket;

$port = (int) (getenv('PAM_PORT') ?: 3000);

$ws = new \Pam\WS\Server();
$ws->on('connection', static function (Socket $socket): void {
    $socket->on('echo', static fn (mixed $data) => $socket->emit('echo', $data));
});

Server::create(static fn (Request $request, Response $response): Response => $response->send('ok'))
    ->listen($port, '127.0.0.1', ['websocketCompression' => false, 'websocketMaxConnections' => 100000]);
