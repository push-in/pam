<?php

declare(strict_types=1);

/*
 * Two workers (`pam start --workers 2`) share WebSocket events through
 * Pam\WS\NatsAdapter (board #1011). The adapter subscribes at boot, closes
 * that connection before the post-boot zygote forks, and each worker
 * subscribes again right after its fork. The NATS server is nats_stub.py,
 * started once for the case by whichever process boots the application first.
 */

$lock = fopen(__DIR__ . '/nats.lock', 'c');
flock($lock, LOCK_EX);
$alive = static function (): bool {
    $port = @file_get_contents(__DIR__ . '/nats.port');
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
    @unlink(__DIR__ . '/nats.port');
    // No pipe to the stub stays open: a pipe left open at boot changes how
    // the workers fork.
    $null = ['file', '/dev/null', 'r'];
    $stub = proc_open(['python3', '-I', '-B', __DIR__ . '/nats_stub.py', __DIR__], [0 => $null, 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    if ($stub === false) {
        fwrite(STDERR, "cannot start nats_stub.py\n");
        exit(1);
    }
    $deadline = microtime(true) + 10;
    while (!$alive() && microtime(true) < $deadline) {
        usleep(20_000);
    }
}
flock($lock, LOCK_UN);
fclose($lock);

$adapter = new \Pam\WS\NatsAdapter(
    '127.0.0.1',
    (int) file_get_contents(__DIR__ . '/nats.port'),
    'e2e.ws',
    token: 'secret',
    maxRetries: 0,
);
$options = ['websocketHeartbeatMs' => 60_000, 'websocketTimeoutMs' => 180_000];
require getenv('PAM_E2E_LIB') . '/ws-http-emit.php';
