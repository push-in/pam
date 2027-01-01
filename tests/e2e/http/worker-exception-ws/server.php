<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;
use Pam\WS\Socket;

// The protocol client of the worker-exception-* cases, shared by HTTP
// requests and WebSocket events: /e reads the first line of its reply and
// throws, so whatever PHP uses the client next reads the rest.
final class ProtocolClient
{
    /** @var resource|null */
    private static $socket = null;

    public static function exchange(string $command): string
    {
        self::$socket ??= stream_socket_client('tcp://127.0.0.1:' . trim((string) file_get_contents(__DIR__ . '/fake.port')));
        fwrite(self::$socket, "{$command}\n");
        $first = trim((string) fgets(self::$socket));
        if ($command === 'e') {
            throw new RuntimeException('protocol read interrupted');
        }
        return $first . ' ' . trim((string) fgets(self::$socket));
    }
}

$ws = new \Pam\WS\Server();
$ws->on('connection', static function (Socket $socket): void {
    $socket->emit('welcome', ['pid' => getmypid()]);
    $socket->on('q', static fn () => $socket->emit('answer', ['pid' => getmypid(), 'reply' => ProtocolClient::exchange('w')]));
});

Server::create(static fn (Request $request, Response $response): Response => match ($request->path) {
    '/b', '/e' => $response->send(getmypid() . ' ' . ProtocolClient::exchange(substr($request->path, 1))),
    default => $response->send('ok'),
})->listen((int) (getenv('PAM_PORT') ?: 3000));
