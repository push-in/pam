<?php

declare(strict_types=1);

// No binary handler: a binary frame is one of the client's protocol errors.
use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;
use Pam\WS\Socket;

$ws = new \Pam\WS\Server();
$ws->on('connection', static function (Socket $socket): void {
    $socket->emit('welcome', ['id' => $socket->id]);
    $socket->on('echo', static fn (mixed $data) => $socket->emit('echo', $data));
    $socket->on('boom', static fn () => throw new \RuntimeException('handler failed'));
});

Server::create(static fn (Request $request, Response $response) => $response->send('ok'))
    ->listen((int) (getenv('PAM_PORT') ?: 3000));
