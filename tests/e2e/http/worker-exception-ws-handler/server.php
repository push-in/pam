<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;
use Pam\WS\Socket;

$ws = new \Pam\WS\Server();
$ws->on('connection', static function (Socket $socket): void {
    $socket->emit('welcome', ['pid' => getmypid()]);
    $socket->on('q', static fn () => $socket->emit('answer', ['pid' => getmypid()]));
    $socket->on('boom', static function (): void {
        throw new RuntimeException('ws event handler failed');
    });
    $socket->on('arm', static function () use ($socket): void {
        $socket->on('disconnect', static function (): void {
            throw new RuntimeException('ws disconnect handler failed');
        });
        $socket->emit('armed', ['pid' => getmypid()]);
    });
});

Server::create(static fn (Request $request, Response $response): Response => $response->send('ok'))
    ->listen((int) (getenv('PAM_PORT') ?: 3000));
