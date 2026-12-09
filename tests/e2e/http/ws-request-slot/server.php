<?php

declare(strict_types=1);

/*
 * maxConcurrentRequests=1: a WebSocket event takes the worker's only request
 * slot like an HTTP request (Rust's request_slots), so it never runs PHP in
 * the middle of a request suspended in \Pam\Async\delay, and waiters start
 * in arrival order.
 */

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;
use Pam\WS\Socket;

final class SlotState
{
    public static bool $holding = false;
    public static float $releasedAt = 0.0;
    public static int $marks = 0;
}

$port = (int) (getenv('PAM_PORT') ?: 3000);

$ws = new \Pam\WS\Server();
$ws->on('connection', static function (Socket $socket): void {
    $socket->emit('welcome', ['id' => $socket->id]);
    $socket->on('mark', static function () use ($socket): void {
        SlotState::$marks++;
        $socket->emit('marked', [
            'during' => SlotState::$holding,
            'at' => microtime(true),
            'releasedAt' => SlotState::$releasedAt,
        ]);
    });
});

Server::create(static function (Request $request, Response $response): Response {
    if ($request->path === '/hold') {
        SlotState::$holding = true;
        \Pam\Async\delay(0.4);
        SlotState::$holding = false;
        SlotState::$releasedAt = microtime(true);
        return $response->json(['marks' => SlotState::$marks]);
    }
    if ($request->path === '/probe') {
        return $response->json(['marks' => SlotState::$marks, 'holding' => SlotState::$holding]);
    }
    return $response->send('ok');
})->listen($port, options: ['maxConcurrentRequests' => 1]);
