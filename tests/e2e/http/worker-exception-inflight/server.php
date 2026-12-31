<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

// A protocol client kept across requests, as a Redis connection in a
// singleton: /e reads the first line of its reply and throws. /slow waits
// first, as a request waiting on a database, then uses the same client.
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

// The pattern that survives a client that disconnects mid-exchange: any
// Throwable (Pam\Http\RequestCancelled included) closes the connection, so
// no later request reads the rest of the reply.
final class ClosingClient
{
    /** @var resource|null */
    private static $socket = null;

    public static function exchange(string $command, float $pause = 0.0): string
    {
        self::$socket ??= stream_socket_client('tcp://127.0.0.1:' . trim((string) file_get_contents(__DIR__ . '/fake.port')));
        try {
            fwrite(self::$socket, "{$command}\n");
            $first = trim((string) fgets(self::$socket));
            if ($pause > 0) {
                \Pam\Async\delay($pause);
            }
            return $first . ' ' . trim((string) fgets(self::$socket));
        } catch (\Throwable $error) {
            fclose(self::$socket);
            self::$socket = null;
            throw $error;
        }
    }
}

Server::create(static function (Request $request, Response $response): Response {
    return match ($request->path) {
        '/b', '/e' => $response->send(getmypid() . ' ' . ProtocolClient::exchange(substr($request->path, 1))),
        '/slow' => (static function () use ($response): Response {
            \Pam\Async\delay(0.6);
            return $response->send(getmypid() . ' ' . ProtocolClient::exchange('s'));
        })(),
        '/cb' => $response->send(getmypid() . ' ' . ClosingClient::exchange('cb')),
        '/cpause' => $response->send(getmypid() . ' ' . ClosingClient::exchange('cp', 1.0)),
        default => $response->send('ok'),
    };
})->listen((int) (getenv('PAM_PORT') ?: 3000));
