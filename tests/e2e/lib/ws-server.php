<?php

declare(strict_types=1);

/*
 * Shared WebSocket app of the http/ws-* cases. A case's server.php sets
 * $options (server options) and requires this file.
 */

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;
use Pam\WS\Socket;

$port = (int) (getenv('PAM_PORT') ?: 3000);
$options ??= [];

$ws = new \Pam\WS\Server();
$ws->on('connection', static function (Socket $socket, array $context) use ($ws): void {
    $socket->emit('welcome', ['id' => $socket->id, 'resumeToken' => $socket->resumeToken]);
    $socket->on('echo', static fn (mixed $data) => $socket->emit('echo', $data));
    $socket->on('ack', static fn (mixed $data, $ack) => $ack->send(['got' => $data]));
    $socket->on('binary', static fn (string $bytes) => $socket->emitBinary(strrev($bytes)));
    $socket->on('size', static fn (int $bytes) => $socket->emit('size', str_repeat('s', $bytes)));
    $socket->on('join', static fn (string $room) => $socket->join($room));
    $socket->on('leave', static fn (string $room) => $socket->leave($room));
    $socket->on('room', static fn (array $d) => $ws->to($d['room'])->emit('room', $d['message']));
    $socket->on('all', static fn (mixed $d) => $ws->emit('all', $d));
    $socket->on('bye', static fn () => $socket->close('bye'));
    $socket->on('context', static fn () => $socket->emit('context', $context));
    $socket->on('flood', static function (int $count) use ($socket): void {
        for ($i = 0; $i < $count; $i++) {
            $socket->emit('flood', $i);
        }
    });
    $socket->on('disconnect', static fn () => $ws->to('watchers')->emit('left', $socket->id));
});

Server::create(static fn (Request $request, Response $response) => $response->send('ok'))
    ->listen($port, options: $options);
