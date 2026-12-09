<?php

declare(strict_types=1);

/*
 * A WebSocket adapter that goes down (Redis or NATS unreachable): while the
 * file `adapter-down` exists in the case directory, publish() and poll()
 * throw, as the built-in adapters do once their reconnect attempts fail. A
 * channel the adapter refuses (`room:refused`) is the caller's error: a
 * LogicException, like the built-in adapters' InvalidArgumentException for
 * an invalid channel. Every publish() call is appended to published.jsonl.
 */
final class FlakyAdapter implements \Pam\WS\Adapter
{
    public function publish(string $channel, string $payload): void
    {
        file_put_contents(__DIR__ . '/published.jsonl', json_encode([$channel, $payload]) . "\n", FILE_APPEND);
        if ($channel === 'room:refused') {
            throw new \InvalidArgumentException('The adapter refuses this channel.');
        }
        if (self::down()) {
            throw new \RuntimeException('Adapter unreachable (publish).');
        }
    }

    public function poll(): iterable
    {
        if (self::down()) {
            throw new \RuntimeException('Adapter unreachable (poll).');
        }

        return [];
    }

    private static function down(): bool
    {
        clearstatcache(true, __DIR__ . '/adapter-down');

        return is_file(__DIR__ . '/adapter-down');
    }
}

$adapter = new FlakyAdapter();
require getenv('PAM_E2E_LIB') . '/ws-http-emit.php';
