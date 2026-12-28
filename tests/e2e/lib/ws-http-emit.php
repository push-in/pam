<?php

declare(strict_types=1);

/*
 * Shared app of the http/ws-http-emit* and http/ws-adapter-drain cases: HTTP
 * handlers that emit to WebSocket rooms, to one socket and to every socket of
 * the worker. Each welcome and each HTTP answer names the worker process
 * (pid), so a client knows which sockets live where the request ran. A case's
 * server.php may set $options (server options) and $adapter (a WebSocket
 * adapter) before requiring this file.
 */

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;
use Pam\WS\Socket;

$port = (int) (getenv('PAM_PORT') ?: 3000);
$options ??= [];
$adapter ??= null;

$ws = new \Pam\WS\Server();
if ($adapter instanceof \Pam\WS\Adapter) {
    $ws->adapter($adapter);
}
$ws->on('connection', static function (Socket $socket) use ($ws): void {
    $socket->emit('welcome', ['id' => $socket->id, 'pid' => getmypid()]);
    $socket->on('join', static function (string $room) use ($socket): void {
        $socket->join($room);
        $socket->emit('joined', $room);
    });
    $socket->on('echo', static fn (mixed $data) => $socket->emit('echo', $data));
    // A room emit from a WebSocket handler: it reaches the sender too.
    $socket->on('say', static fn (string $text) => $ws->to('r')->emit('said', $text));
    // The same emit without the sender ("to others").
    $socket->on('say-others', static fn (string $text) => $ws->to('r')->except($socket->id)->emit('said', $text));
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
        case '/emit-except':
            // `except` names the sockets left out (comma-separated). The emitter
            // that except() was called on keeps every socket: `all` reaches them.
            $to = $ws->to($room);
            $except = array_values(array_filter(explode(',', (string) $request->getQuery('except', ''))));
            $to->except(...$except)->emit('from-http', ['text' => $text, 'pid' => $pid]);
            $to->emit('all', ['text' => $text, 'pid' => $pid]);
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
        case '/emit-empty':
            try {
                $ws->to($room)->emit('', ['text' => $text]);
            } catch (\InvalidArgumentException) {
                return $response->json(['pid' => $pid, 'refused' => true]);
            }
            return $response->json(['pid' => $pid, 'refused' => false]);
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
})->listen($port, options: $options);
