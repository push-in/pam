<?php

declare(strict_types=1);

/*
 * Pam\WS\RedisStreamsAdapter with phpredis (board #991): a stand-in \Redis
 * class records what the adapter asks of the extension and answers like it.
 * The official builds have no phpredis; there the adapter uses
 * Pam\Redis\Client (tests/e2e/http/ws-redis-streams).
 */
final class Redis
{
    /** @var list<array{string, list<mixed>}> */
    public static array $calls = [];

    public function connect(string $host, int $port, float $timeout): bool
    {
        self::$calls[] = ['connect', [$host, $port, $timeout]];
        return $port !== 1;
    }

    public function auth(mixed $credentials): bool
    {
        self::$calls[] = ['auth', [$credentials]];
        return true;
    }

    public function select(int $database): bool
    {
        self::$calls[] = ['select', [$database]];
        return true;
    }

    public function xRevRange(string $stream, string $end, string $start, int $count): array
    {
        self::$calls[] = ['xRevRange', [$stream, $end, $start, $count]];
        return ['5-0' => ['channel' => 'old', 'payload' => '{}']];
    }

    public function xAdd(string $stream, string $id, array $fields, int $maxLength, bool $approximate): string
    {
        self::$calls[] = ['xAdd', [$stream, $id, $fields, $maxLength, $approximate]];
        return '6-0';
    }

    public function xRead(array $streams, int $count, int $block): array
    {
        self::$calls[] = ['xRead', [$streams, $count, $block]];
        return ['app' => [
            '6-0' => ['channel' => 'room:r', 'payload' => '{"event":"e"}'],
            '7-0' => ['channel' => 'broken'],
        ]];
    }

    public function ping(): bool
    {
        self::$calls[] = ['ping', []];
        return true;
    }

    public function close(): bool
    {
        self::$calls[] = ['close', []];
        return true;
    }
}

$adapter = new \Pam\WS\RedisStreamsAdapter('redis.internal', 6390, 'app', 0.5, 'user', 'secret', 2, maxStreamLength: 50);
$adapter->publish('broadcast', '{"event":"x"}');
$messages = iterator_to_array($adapter->poll(), false);
$healthy = $adapter->healthy();
try {
    new \Pam\WS\RedisStreamsAdapter('127.0.0.1', 1, 'app');
    $unreachable = 'no exception';
} catch (\RuntimeException $error) {
    $unreachable = $error->getMessage();
}

echo json_encode([
    'calls' => Redis::$calls,
    'messages' => $messages,
    'healthy' => $healthy,
    'unreachable' => $unreachable,
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
