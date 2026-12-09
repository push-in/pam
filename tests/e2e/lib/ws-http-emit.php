<?php

declare(strict_types=1);

/*
 * Shared app of the http/ws-http-emit* cases: HTTP handlers that emit to
 * WebSocket rooms, to one socket and to every socket of the worker. Each
 * welcome and each HTTP answer names the worker process (pid), so a client
 * knows which sockets live where the request ran.
 */

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;
use Pam\WS\Socket;

$port = (int) (getenv('PAM_PORT') ?: 3000);

$ws = new \Pam\WS\Server();
$ws->on('connection', static function (Socket $socket): void {
    $socket->emit('welcome', ['id' => $socket->id, 'pid' => getmypid()]);
    $socket->on('join', static function (string $room) use ($socket): void {
        $socket->join($room);
        $socket->emit('joined', $room);
    });
    $socket->on('echo', static fn (mixed $data) => $socket->emit('echo', $data));
    // Data JSON cannot encode: the emit throws inside this handler, and the
    // client still gets what was emitted before it plus the event's `error`.
    $socket->on('bad', static function () use ($socket): void {
        $socket->emit('fine', 'before');
        $socket->emit('bad', "\xff");
    });
});

Server::create(static function (Request $request, Response $response) use ($ws): Response {
    $room = (string) $request->getQuery('room', 'r');
    $text = (string) $request->getQuery('text', '');
    $pid = getmypid();
    switch ($request->path) {
        case '/emit':
            $ws->to($room)->emit('from-http', ['text' => $text, 'pid' => $pid]);
            return $response->json(['pid' => $pid]);
        case '/emit-after-await':
            // emitted from a resumed request (the fiber suspended on a timer)
            \Pam\Async\delay(0.05);
            $ws->to($room)->emit('from-http', ['text' => $text, 'pid' => $pid]);
            return $response->json(['pid' => $pid]);
        case '/broadcast':
            $ws->emit('everyone', ['text' => $text, 'pid' => $pid]);
            return $response->json(['pid' => $pid]);
        case '/socket':
            (new Socket((string) $request->getQuery('id', '')))->emit('direct', $text);
            return $response->json(['pid' => $pid]);
        case '/kick':
            (new Socket((string) $request->getQuery('id', '')))->close('kicked over HTTP');
            return $response->json(['pid' => $pid]);
        case '/emit-bad':
            try {
                $ws->to($room)->emit('from-http', "\xff");
            } catch (\JsonException) {
                // the emit that cannot be encoded fails alone
            }
            $ws->to($room)->emit('from-http', ['text' => $text, 'pid' => $pid]);
            return $response->json(['pid' => $pid]);
        case '/pid':
            return $response->json(['pid' => $pid]);
        case '/hold':
            // Blocks the whole worker (usleep, not a fiber delay): a connection
            // opened meanwhile can only be accepted by another worker.
            usleep(min(2000, max(0, (int) $request->getQuery('ms', '0'))) * 1000);
            return $response->json(['pid' => $pid]);
        default:
            return $response->send('ok');
    }
})->listen($port);
