<?php

declare(strict_types=1);

/*
 * Pam\WS\NatsAdapter across a fork (board #1011), driven through the Pam\Fork
 * phases the post-boot zygote runs: prepare() in the zygote, forked() in each
 * worker. The mock in tests/contracts/cli.py plays NATS.
 *
 * usage: nats-adapter-fork.php <port> deliver|down
 *  - deliver: the boot connection closes before the fork, and the worker
 *    subscribes on a connection of its own, which gets the next message;
 *  - down: NATS is gone by the fork; the worker still starts (no exception
 *    from the hook) and logs that it reconnects on first use.
 */

use Pam\WS\NatsAdapter;

use function Pam\Async\delay;

[, $port, $mode] = $argv;
$nats = new NatsAdapter(port: (int) $port, token: 'fork-token', maxRetries: 0);

$receive = static function () use ($nats): array {
    $deadline = microtime(true) + 3.0;
    while (microtime(true) < $deadline) {
        $messages = iterator_to_array($nats->poll(), false);
        if ($messages !== []) {
            return $messages;
        }
        delay(0.005);
    }
    return [];
};

$result = ['boot' => $receive()];
\Pam\Fork::prepare();
$result['healthyBeforeFork'] = $nats->healthy();
try {
    \Pam\Fork::forked();
    $result['forked'] = 'ok';
} catch (\Throwable $error) {
    $result['forked'] = $error::class . ': ' . $error->getMessage();
}
$result['healthyAfterFork'] = $nats->healthy();
if ($mode === 'deliver') {
    $result['worker'] = $receive();
}

echo json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;
