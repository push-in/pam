<?php

declare(strict_types=1);

/*
 * Two workers (`pam start --workers 2`) share a WebSocket adapter without an
 * external service: a JSON-lines file every worker appends to and reads from
 * its own offset. The heartbeat is far away, so a socket only hears what
 * another worker published when its worker drains the adapter on its own.
 */
final class FileAdapter implements \Pam\WS\Adapter
{
    private int $offset;

    public function __construct(private readonly string $path)
    {
        touch($path);
        clearstatcache(true, $path);
        $this->offset = (int) filesize($path);
    }

    public function publish(string $channel, string $payload): void
    {
        $line = json_encode(['channel' => $channel, 'payload' => $payload], JSON_THROW_ON_ERROR) . "\n";
        file_put_contents($this->path, $line, FILE_APPEND | LOCK_EX);
    }

    public function poll(): iterable
    {
        clearstatcache(true, $this->path);
        $size = (int) filesize($this->path);
        if ($size <= $this->offset) {
            return;
        }
        $data = (string) file_get_contents($this->path, false, null, $this->offset, $size - $this->offset);
        $end = strrpos($data, "\n");
        if ($end === false) {
            return;
        }
        $this->offset += $end + 1;
        foreach (explode("\n", substr($data, 0, $end)) as $line) {
            $message = json_decode($line, true, 8, JSON_THROW_ON_ERROR);
            yield ['channel' => (string) $message['channel'], 'payload' => (string) $message['payload']];
        }
    }
}

$adapter = new FileAdapter(__DIR__ . '/adapter.jsonl');
$options = ['websocketHeartbeatMs' => 60_000, 'websocketTimeoutMs' => 180_000];
require getenv('PAM_E2E_LIB') . '/ws-http-emit.php';
