<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

// A protocol client kept across requests, as a Redis connection in a
// singleton: /e reads the first line of its reply and throws.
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

Server::create(static function (Request $request, Response $response): Response {
    return match ($request->path) {
        '/b', '/e' => $response->send(getmypid() . ' ' . ProtocolClient::exchange(substr($request->path, 1))),
        // The response is sent; the shutdown function then throws halfway through a reply.
        '/shutdown' => (static function () use ($response): Response {
            register_shutdown_function(static fn (): string => ProtocolClient::exchange('e'));
            return $response->send(getmypid() . ' sent');
        })(),
        // An exception the application handles: its own 500, the worker stays.
        '/handled' => (static function () use ($response): Response {
            try {
                throw new LogicException('handled');
            } catch (LogicException) {
                return $response->status(500)->send('handled');
            }
        })(),
        default => $response->send('ok'),
    };
})->listen((int) (getenv('PAM_PORT') ?: 3000));
