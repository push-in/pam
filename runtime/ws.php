<?php

declare(strict_types=1);

namespace Pam\WS {
    use function Pam\Async\delay;
    use function Pam\Async\streamCall;

    interface Adapter
    {
        public function publish(string $channel, string $payload): void;

        /** @return iterable<array{channel: string, payload: string}> */
        public function poll(): iterable;
    }

    final class InMemoryAdapter implements Adapter
    {
        /** @var \SplQueue<array{channel: string, payload: string}> */
        private \SplQueue $messages;

        public function __construct(private readonly int $capacity = 10_000)
        {
            if ($capacity < 1) {
                throw new \InvalidArgumentException('Adapter capacity must be positive.');
            }
            $this->messages = new \SplQueue();
        }

        public function publish(string $channel, string $payload): void
        {
            self::validateChannel($channel);
            if ($this->messages->count() >= $this->capacity) {
                $this->messages->dequeue();
            }
            $this->messages->enqueue(['channel' => $channel, 'payload' => $payload]);
        }

        public function poll(): iterable
        {
            while (!$this->messages->isEmpty()) {
                yield $this->messages->dequeue();
            }
        }

        private static function validateChannel(string $channel): void
        {
            if ($channel === '' || strlen($channel) > 512 || str_contains($channel, "\0")) {
                throw new \InvalidArgumentException('Adapter channel must contain 1 to 512 safe bytes.');
            }
        }
    }

    /**
     * WebSocket events shared through a Redis (or Valkey) stream: XADD with
     * MAXLEN ~ on publish, XREAD from the last id this worker saw on poll.
     *
     * With the phpredis extension loaded it talks through \Redis; otherwise
     * through the runtime's own RESP client (Pam\Redis\Client), which the
     * official PAM builds always have. Both write and read the same stream
     * entries ({channel, payload}), so workers of either kind share a stream.
     */
    final class RedisStreamsAdapter implements Adapter
    {
        /**
         * Two connections, by caller: the engine drains the adapter outside
         * any Fiber (dispatchWs), while an HTTP request publishes from its
         * Fiber and can be suspended halfway through a command. Sharing one
         * socket would hand one caller the other's reply, and code outside a
         * Fiber cannot wait for a suspended one to finish.
         *
         * @var array{sync: \Redis|\Pam\Redis\Client|null, fiber: \Redis|\Pam\Redis\Client|null}
         */
        private array $connections = ['sync' => null, 'fiber' => null];
        private readonly bool $extension;
        private string $cursor = '$';
        private bool $cursorInitialized = false;
        /** One Fiber at a time on the Fiber connection. */
        private readonly \Pam\Async\Mutex $fiberLock;

        public function __construct(
            private readonly string $host = '127.0.0.1',
            private readonly int $port = 6379,
            private readonly string $stream = 'pam:ws',
            private readonly float $timeout = 1.0,
            private readonly ?string $username = null,
            #[\SensitiveParameter] private readonly ?string $password = null,
            private readonly int $database = 0,
            private readonly bool $tls = false,
            private readonly int $maxRetries = 3,
            private readonly int $maxStreamLength = 100_000,
        ) {
            if ($host === '' || str_contains($host, "\0") || $port < 1 || $port > 65535 || $timeout <= 0) {
                throw new \InvalidArgumentException('Redis host, port, and timeout are invalid.');
            }
            if ($stream === '' || strlen($stream) > 512 || str_contains($stream, "\0")) {
                throw new \InvalidArgumentException('Redis stream name is invalid.');
            }
            if ($database < 0 || $maxRetries < 0 || $maxStreamLength < 1) {
                throw new \InvalidArgumentException('Redis retry, database, and stream limits are invalid.');
            }
            // phpredis when loaded (its \Redis class is internal: no autoload).
            $this->extension = class_exists(\Redis::class, false);
            $this->fiberLock = new \Pam\Async\Mutex();
            // Fail fast at boot (unreachable server, credentials, database) and
            // take the stream's cursor, then let go of the socket: a connection
            // left open at boot turns off the post-boot zygote, and each worker
            // opens its own on first use (withRetry()).
            $this->connect()->close();
        }

        public function publish(string $channel, string $payload): void
        {
            $this->validateMessage($channel, $payload);
            $this->withRetry(function (\Redis|\Pam\Redis\Client $redis) use ($channel, $payload): void {
                $id = $redis instanceof \Redis
                    ? $redis->xAdd(
                        $this->stream,
                        '*',
                        ['channel' => $channel, 'payload' => $payload],
                        $this->maxStreamLength,
                        true,
                    )
                    : $redis->command([
                        'XADD', $this->stream, 'MAXLEN', '~', $this->maxStreamLength, '*',
                        'channel', $channel, 'payload', $payload,
                    ]);
                if (!is_string($id) || $id === '') {
                    throw new \RuntimeException('Redis rejected the WebSocket event.');
                }
            });
        }

        public function poll(): iterable
        {
            $entries = $this->withRetry(fn (\Redis|\Pam\Redis\Client $redis): array => $redis instanceof \Redis
                ? self::extensionEntries($redis->xRead([$this->stream => $this->cursor], 100, 1), $this->stream)
                // No BLOCK: the server drains on a timer and on events, so an
                // empty stream answers at once instead of holding the worker.
                : self::respEntries($redis->command(['XREAD', 'COUNT', 100, 'STREAMS', $this->stream, $this->cursor])));
            foreach ($entries as [$id, $fields]) {
                if (self::compareIds($id, $this->cursor) <= 0) {
                    continue; // already delivered by a read that finished first
                }
                $this->cursor = $id;
                $channel = $fields['channel'] ?? null;
                $payload = $fields['payload'] ?? null;
                if (is_string($channel) && is_string($payload)) {
                    yield ['channel' => $channel, 'payload' => $payload];
                }
            }
        }

        public function healthy(): bool
        {
            try {
                return $this->withRetry(static fn (\Redis|\Pam\Redis\Client $redis): bool => $redis instanceof \Redis
                    ? $redis->ping() !== false
                    : $redis->command(['PING']) === 'PONG');
            } catch (\Throwable) {
                return false;
            }
        }

        public function __destruct()
        {
            $this->disconnect('sync');
            $this->disconnect('fiber');
        }

        private function connect(): \Redis|\Pam\Redis\Client
        {
            $redis = $this->extension ? $this->connectExtension() : $this->connectClient();
            if (!$this->cursorInitialized) {
                $latest = $redis instanceof \Redis
                    ? self::extensionEntries([$this->stream => $redis->xRevRange($this->stream, '+', '-', 1)], $this->stream)
                    : self::respRange($redis->command(['XREVRANGE', $this->stream, '+', '-', 'COUNT', 1]));
                $this->cursor = $latest === [] ? '0-0' : $latest[0][0];
                $this->cursorInitialized = true;
            }
            return $redis;
        }

        private function connectExtension(): \Redis
        {
            $redis = new \Redis();
            $host = $this->tls ? 'tls://' . $this->host : $this->host;
            try {
                $connected = $redis->connect($host, $this->port, $this->timeout);
            } catch (\Throwable $error) {
                throw new \RuntimeException($this->unreachable($error->getMessage()));
            }
            if (!$connected) {
                throw new \RuntimeException($this->unreachable());
            }
            if ($this->password !== null) {
                $credentials = $this->username === null
                    ? $this->password
                    : [$this->username, $this->password];
                if (!$redis->auth($credentials)) {
                    $redis->close();
                    throw new \RuntimeException('Redis authentication failed.');
                }
            }
            if ($this->database !== 0 && !$redis->select($this->database)) {
                $redis->close();
                throw new \RuntimeException('Unable to select the Redis database.');
            }
            return $redis;
        }

        private function connectClient(): \Pam\Redis\Client
        {
            $client = new \Pam\Redis\Client(
                host: $this->host,
                port: $this->port,
                timeout: $this->timeout,
                password: $this->password,
                database: $this->database,
                username: $this->password === null ? null : $this->username,
                tls: $this->tls,
            );
            try {
                // The client connects lazily: a PING proves the server, the
                // credentials and the database now, as \Redis::connect() does.
                $pong = $client->command(['PING']);
            } catch (\Pam\Redis\RedisException $error) {
                $reply = $error->getMessage();
                throw new \RuntimeException(
                    preg_match('/^(?:WRONGPASS|NOAUTH)\b|^Redis authentication failed/', $reply) === 1
                        ? 'Redis authentication failed.'
                        : "Redis at {$this->address()} refused the connection: {$reply}",
                );
            } catch (\RuntimeException $error) {
                // The reason is in the message: a chained exception would print
                // a second stack trace for one unreachable server at boot.
                throw new \RuntimeException($this->unreachable($error->getMessage()));
            }
            if ($pong !== 'PONG') {
                $client->close();
                throw new \RuntimeException($this->unreachable('unexpected PING reply'));
            }
            return $client;
        }

        private function address(): string
        {
            return ($this->tls ? 'tls' : 'tcp') . "://{$this->host}:{$this->port}";
        }

        private function unreachable(string $reason = ''): string
        {
            $message = "Unable to connect to Redis at {$this->address()}";
            return $reason === '' ? "{$message}." : "{$message}: {$reason}";
        }

        /**
         * phpredis answers XREAD with [stream => [id => [field => value]]].
         *
         * @return list<array{string, array<array-key, mixed>}>
         */
        private static function extensionEntries(mixed $messages, string $stream): array
        {
            $streamMessages = is_array($messages) ? ($messages[$stream] ?? []) : [];
            $entries = [];
            foreach (is_array($streamMessages) ? $streamMessages : [] as $id => $fields) {
                if (is_string($id)) {
                    $entries[] = [$id, is_array($fields) ? $fields : []];
                }
            }
            return $entries;
        }

        /**
         * RESP2 XREAD: nil, or [[stream, [[id, [field, value, ...]], ...]]].
         *
         * @return list<array{string, array<string, string>}>
         */
        private static function respEntries(mixed $reply): array
        {
            if (!is_array($reply) || !is_array($reply[0] ?? null)) {
                return [];
            }
            return self::respRange($reply[0][1] ?? null);
        }

        /**
         * RESP2 XRANGE/XREVRANGE: [[id, [field, value, ...]], ...].
         *
         * @return list<array{string, array<string, string>}>
         */
        private static function respRange(mixed $reply): array
        {
            $entries = [];
            foreach (is_array($reply) ? $reply : [] as $entry) {
                if (!is_array($entry) || !is_string($entry[0] ?? null)) {
                    continue;
                }
                $fields = [];
                $pairs = is_array($entry[1] ?? null) ? array_values($entry[1]) : [];
                for ($index = 0; $index + 1 < count($pairs); $index += 2) {
                    if (is_string($pairs[$index]) && is_string($pairs[$index + 1])) {
                        $fields[$pairs[$index]] = $pairs[$index + 1];
                    }
                }
                $entries[] = [$entry[0], $fields];
            }
            return $entries;
        }

        /** Stream ids are "milliseconds-sequence"; "0-0" sorts first. */
        private static function compareIds(string $left, string $right): int
        {
            $leftParts = array_map('intval', explode('-', $left, 2) + [1 => '0']);
            $rightParts = array_map('intval', explode('-', $right, 2) + [1 => '0']);
            return $leftParts <=> $rightParts;
        }

        /** @param 'sync'|'fiber' $slot */
        private function disconnect(string $slot): void
        {
            $redis = $this->connections[$slot];
            $this->connections[$slot] = null;
            if ($redis !== null) {
                try {
                    $redis->close();
                } catch (\Throwable) {
                }
            }
        }

        /**
         * @template T
         * @param callable(\Redis|\Pam\Redis\Client): T $operation
         * @return T
         */
        private function withRetry(callable $operation): mixed
        {
            if (\Fiber::getCurrent() === null) {
                return $this->attempt('sync', $operation);
            }
            return $this->fiberLock->synchronized(fn (): mixed => $this->attempt('fiber', $operation));
        }

        /**
         * @template T
         * @param 'sync'|'fiber' $slot
         * @param callable(\Redis|\Pam\Redis\Client): T $operation
         * @return T
         */
        private function attempt(string $slot, callable $operation): mixed
        {
            $lastError = null;
            for ($attempt = 0; $attempt <= $this->maxRetries; ++$attempt) {
                try {
                    $redis = $this->connections[$slot] ??= $this->connect();
                    return $operation($redis);
                } catch (\Throwable $error) {
                    $lastError = $error;
                    $this->disconnect($slot);
                    if ($attempt < $this->maxRetries) {
                        delay(min(1.0, 0.05 * (2 ** $attempt)));
                    }
                }
            }
            throw new \RuntimeException(
                "Redis operation failed after reconnect attempts ({$this->address()}).",
                0,
                $lastError,
            );
        }

        private function validateMessage(string $channel, string $payload): void
        {
            if ($channel === '' || strlen($channel) > 512 || str_contains($channel, "\0")) {
                throw new \InvalidArgumentException('Redis event channel is invalid.');
            }
            if (strlen($payload) > 8 * 1024 * 1024) {
                throw new \LengthException('Redis event payload exceeds 8 MiB.');
            }
        }
    }

    final class NatsAdapter implements Adapter
    {
        /** @var resource|null */
        private $socket = null;
        private string $buffer = '';

        public function __construct(
            private readonly string $host = '127.0.0.1',
            private readonly int $port = 4222,
            private readonly string $subject = 'pam.ws',
            private readonly float $timeout = 1.0,
            private readonly bool $tls = false,
            #[\SensitiveParameter] private readonly ?string $token = null,
            private readonly ?string $username = null,
            #[\SensitiveParameter] private readonly ?string $password = null,
            private readonly int $maxRetries = 3,
            private readonly int $maxMessageBytes = 8 * 1024 * 1024,
        ) {
            if ($host === '' || $port < 1 || $port > 65535 || $timeout <= 0) {
                throw new \InvalidArgumentException('NATS host, port, and timeout are invalid.');
            }
            if (preg_match('/^[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*$/D', $subject) !== 1) {
                throw new \InvalidArgumentException('NATS subject contains unsupported characters.');
            }
            if ($maxRetries < 0 || $maxMessageBytes < 1) {
                throw new \InvalidArgumentException('NATS retry and message limits are invalid.');
            }
            // Subscribe at boot: a process that serves what it booted (one
            // worker, or each worker booting on its own) misses nothing.
            $this->connect();
            self::followForks($this);
        }

        public function publish(string $channel, string $payload): void
        {
            if ($channel === '' || strlen($channel) > 512 || str_contains($channel, "\0")) {
                throw new \InvalidArgumentException('NATS event channel is invalid.');
            }
            $message = json_encode(['channel' => $channel, 'payload' => $payload], JSON_THROW_ON_ERROR);
            if (strlen($message) > $this->maxMessageBytes) {
                throw new \LengthException('NATS event exceeds the configured message limit.');
            }
            $this->withRetry(fn () => $this->writeFrame(
                "PUB {$this->subject} " . strlen($message) . "\r\n{$message}\r\n",
            ));
        }

        public function poll(): iterable
        {
            $messages = $this->withRetry(function (): array {
                $this->readAvailable();
                return $this->parseFrames();
            });
            foreach ($messages as $message) {
                yield $message;
            }
        }

        public function healthy(): bool
        {
            return is_resource($this->socket) && !feof($this->socket);
        }

        public function __destruct()
        {
            $this->disconnect();
        }

        /**
         * NATS keeps no history, so a worker forked from a booted application
         * subscribes on its own connection as soon as it is forked, before it
         * accepts a socket: subscribing on the first poll would lose what was
         * published in between. The boot connection closes before the fork,
         * so it neither turns off the post-boot zygote nor ends up shared by
         * every worker. A worker that cannot reach NATS still starts, and the
         * first publish or poll reconnects, as after any outage.
         */
        private static function followForks(self $adapter): void
        {
            if (!class_exists(\Pam\Fork::class)) {
                return;
            }
            $reference = \WeakReference::create($adapter);
            \Pam\Fork::beforeFork(static function () use ($reference): void {
                $reference->get()?->disconnect();
            });
            \Pam\Fork::afterFork(static function () use ($reference): void {
                $adapter = $reference->get();
                if ($adapter === null) {
                    return;
                }
                try {
                    $adapter->connect();
                } catch (\Throwable $error) {
                    $adapter->disconnect();
                    \Pam\Observability\Telemetry::log('warning', 'NATS adapter could not subscribe after fork; it reconnects on first use', [
                        'exception' => $error::class,
                        'message' => $error->getMessage(),
                    ]);
                }
            });
        }

        private function connect(): void
        {
            $this->disconnect();
            $scheme = $this->tls ? 'tls' : 'tcp';
            $context = stream_context_create(['ssl' => [
                'peer_name' => $this->host,
                'verify_peer' => true,
                'verify_peer_name' => true,
            ]]);
            $socket = @stream_socket_client(
                "{$scheme}://{$this->host}:{$this->port}",
                $errorCode,
                $error,
                $this->timeout,
                STREAM_CLIENT_CONNECT,
                $context,
            );
            if ($socket === false) {
                throw new \RuntimeException("Unable to connect to NATS: {$errorCode} {$error}");
            }
            stream_set_blocking($socket, false);
            $this->socket = $socket;
            $this->buffer = '';
            $connect = ['verbose' => false, 'pedantic' => false, 'tls_required' => $this->tls];
            if ($this->token !== null) {
                $connect['auth_token'] = $this->token;
            }
            if ($this->username !== null) {
                $connect['user'] = $this->username;
            }
            if ($this->password !== null) {
                $connect['pass'] = $this->password;
            }
            $payload = json_encode($connect, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $this->writeFrame("CONNECT {$payload}\r\nSUB {$this->subject} 1\r\n");
        }

        private function disconnect(): void
        {
            if (is_resource($this->socket)) {
                fclose($this->socket);
            }
            $this->socket = null;
            $this->buffer = '';
        }

        /**
         * @template T
         * @param callable(): T $operation
         * @return T
         */
        private function withRetry(callable $operation): mixed
        {
            $lastError = null;
            for ($attempt = 0; $attempt <= $this->maxRetries; ++$attempt) {
                try {
                    if ($this->socket === null) {
                        $this->connect();
                    }
                    return $operation();
                } catch (\Throwable $error) {
                    $lastError = $error;
                    $this->disconnect();
                    if ($attempt < $this->maxRetries) {
                        delay(min(1.0, 0.05 * (2 ** $attempt)));
                    }
                }
            }
            throw new \RuntimeException('NATS operation failed after reconnect attempts.', 0, $lastError);
        }

        private function writeFrame(#[\SensitiveParameter] string $frame): void
        {
            $socket = $this->socket;
            if (!is_resource($socket)) {
                throw new \RuntimeException('NATS socket is disconnected.');
            }
            $offset = 0;
            $deadline = microtime(true) + $this->timeout;
            while ($offset < strlen($frame)) {
                [$written] = streamCall(static fn () => fwrite($socket, substr($frame, $offset, 64 * 1024)));
                if (is_int($written) && $written > 0) {
                    $offset += $written;
                    continue;
                }
                if (feof($socket) || microtime(true) >= $deadline) {
                    throw new \RuntimeException('NATS socket write failed or timed out.');
                }
                delay(0.001);
            }
        }

        private function readAvailable(): void
        {
            $socket = $this->socket;
            if (!is_resource($socket)) {
                throw new \RuntimeException('NATS socket is disconnected.');
            }
            $received = false;
            for ($read = 0; $read < 128; ++$read) {
                [$chunk] = streamCall(static fn () => fread($socket, 8192));
                if (!is_string($chunk) || $chunk === '') {
                    break;
                }
                $received = true;
                $this->buffer .= $chunk;
                if (strlen($this->buffer) > $this->maxMessageBytes + 64 * 1024) {
                    throw new \LengthException('NATS receive buffer exceeded its configured limit.');
                }
            }
            if (!$received && feof($socket)) {
                throw new \RuntimeException('NATS server disconnected.');
            }
        }

        /** @return list<array{channel: string, payload: string}> */
        private function parseFrames(): array
        {
            $messages = [];
            while (($lineEnd = strpos($this->buffer, "\r\n")) !== false) {
                $line = substr($this->buffer, 0, $lineEnd);
                if ($line === 'PING') {
                    $this->buffer = substr($this->buffer, $lineEnd + 2);
                    $this->writeFrame("PONG\r\n");
                    continue;
                }
                if (!str_starts_with($line, 'MSG ')) {
                    $this->buffer = substr($this->buffer, $lineEnd + 2);
                    if (str_starts_with($line, '-ERR')) {
                        throw new \RuntimeException('NATS server rejected the connection or command.');
                    }
                    continue;
                }
                $parts = preg_split('/\s+/', $line);
                $length = is_array($parts) ? (int) end($parts) : -1;
                if ($length < 0 || $length > $this->maxMessageBytes) {
                    throw new \LengthException('NATS message has an invalid payload length.');
                }
                $payloadStart = $lineEnd + 2;
                $frameLength = $payloadStart + $length + 2;
                if (strlen($this->buffer) < $frameLength) {
                    break;
                }
                $payload = substr($this->buffer, $payloadStart, $length);
                if (substr($this->buffer, $payloadStart + $length, 2) !== "\r\n") {
                    throw new \RuntimeException('NATS message framing is invalid.');
                }
                $this->buffer = substr($this->buffer, $frameLength);
                $decoded = json_decode($payload, true, 16, JSON_THROW_ON_ERROR);
                $channel = is_array($decoded) ? ($decoded['channel'] ?? null) : null;
                $messagePayload = is_array($decoded) ? ($decoded['payload'] ?? null) : null;
                if (is_string($channel) && is_string($messagePayload)) {
                    $messages[] = ['channel' => $channel, 'payload' => $messagePayload];
                }
            }
            return $messages;
        }
    }
}
