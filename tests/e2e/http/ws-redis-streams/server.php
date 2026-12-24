<?php

declare(strict_types=1);

/*
 * Two workers (`pam start --workers 2`) share WebSocket events through
 * Pam\WS\RedisStreamsAdapter without the phpredis extension (board #991): the
 * official builds do not have it, so the adapter talks through the runtime's
 * own RESP client. The Redis server is redis_stub.py, started once for the
 * case by whichever process boots the application first.
 */

$lock = fopen(__DIR__ . '/redis.lock', 'c');
flock($lock, LOCK_EX);
$alive = static function (): bool {
    $port = @file_get_contents(__DIR__ . '/redis.port');
    if ($port === false) {
        return false;
    }
    $probe = @stream_socket_client('tcp://127.0.0.1:' . (int) $port, $code, $error, 1);
    if ($probe === false) {
        return false;
    }
    fclose($probe);
    return true;
};
if (!$alive()) {
    @unlink(__DIR__ . '/redis.port');
    // No pipe to the stub stays open: a pipe left open at boot changes how
    // the workers fork.
    $null = ['file', '/dev/null', 'r'];
    $stub = proc_open(['python3', '-I', '-B', __DIR__ . '/redis_stub.py', __DIR__], [0 => $null, 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    if ($stub === false) {
        fwrite(STDERR, "cannot start redis_stub.py\n");
        exit(1);
    }
    $deadline = microtime(true) + 10;
    while (!$alive() && microtime(true) < $deadline) {
        usleep(20_000);
    }
}
flock($lock, LOCK_UN);
fclose($lock);

$adapter = new \Pam\WS\RedisStreamsAdapter(
    '127.0.0.1',
    (int) file_get_contents(__DIR__ . '/redis.port'),
    'e2e:ws',
    password: 'secret',
    maxRetries: 0,
);
$options = ['websocketHeartbeatMs' => 60_000, 'websocketTimeoutMs' => 180_000];
require getenv('PAM_E2E_LIB') . '/ws-http-emit.php';
