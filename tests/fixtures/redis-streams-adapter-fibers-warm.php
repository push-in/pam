<?php

declare(strict_types=1);

/*
 * Pam\WS\RedisStreamsAdapter without phpredis, with a publish suspended in a
 * Fiber while the adapter is drained outside any Fiber (board #991): the
 * engine drains in dispatchWs, an HTTP request publishes from its Fiber. The
 * Redis server is a mock in tests/contracts/cli.py that answers XADD late.
 *
 * usage: redis-streams-adapter-fibers.php <port>
 */
$adapter = new \Pam\WS\RedisStreamsAdapter('127.0.0.1', (int) $argv[1], 'app', 2.0, maxRetries: 0);

// QA: the drain connection is already open (warm) when the Fiber publishes.
$first = iterator_to_array($adapter->poll(), false);

$published = null;
$fiber = new Fiber(static function () use ($adapter, &$published): void {
    try {
        $adapter->publish('broadcast', '{"event":"from-fiber"}');
        $published = 'ok';
    } catch (\Throwable $error) {
        $published = $error->getMessage() . ' / ' . $error->getPrevious()?->getMessage();
    }
});
$fiber->start(); // XADD sent; the Fiber waits for its reply

try {
    $messages = iterator_to_array($adapter->poll(), false);
} catch (\Throwable $error) {
    $messages = $error->getMessage() . ' / ' . $error->getPrevious()?->getMessage();
}
$suspendedDuringPoll = $fiber->isSuspended();

$deadline = microtime(true) + 5;
while (!$fiber->isTerminated() && microtime(true) < $deadline) {
    $fiber->resume();
}

echo json_encode([
    'first' => $first,
    'suspendedDuringPoll' => $suspendedDuringPoll,
    'messages' => $messages,
    'published' => $published,
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
