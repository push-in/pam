<?php

declare(strict_types=1);

namespace Pam\Http {
    final class Request
    {
        /**
         * @param array<string, mixed> $query
         * @param array<string, list<string>> $headers
         * @param array<string, string> $routeParameters
         */
        public function __construct(
            public readonly string $method,
            public readonly string $path,
            #[\SensitiveParameter] private readonly array $query,
            #[\SensitiveParameter] private readonly array $headers,
            #[\SensitiveParameter] private readonly string $body,
            private readonly array $routeParameters = [],
        ) {
        }

        public function getQuery(string $key, mixed $default = null): mixed
        {
            return $this->query[$key] ?? $default;
        }

        /** @return array<string, mixed> */
        public function query(): array
        {
            return $this->query;
        }

        public function getHeader(string $name, ?string $default = null): ?string
        {
            $values = $this->headers[strtolower($name)] ?? [];
            return $values === [] ? $default : implode(', ', $values);
        }

        /** @return array<string, list<string>> */
        public function headers(): array
        {
            return $this->headers;
        }

        public function body(): string
        {
            return $this->body;
        }

        public function json(): mixed
        {
            try {
                return json_decode($this->body, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $error) {
                // Thrown from here, not from json_decode(), whose frame
                // would carry the body in the trace arguments.
                throw new \JsonException($error->getMessage(), $error->getCode());
            }
        }

        public function route(string $key, ?string $default = null): ?string
        {
            return $this->routeParameters[$key] ?? $default;
        }

        /** @return array<string, string> */
        public function routeParameters(): array
        {
            return $this->routeParameters;
        }

        /** @param array<string, string> $parameters */
        public function withRouteParameters(array $parameters): self
        {
            return new self(
                $this->method,
                $this->path,
                $this->query,
                $this->headers,
                $this->body,
                $parameters,
            );
        }
    }

    final class Response
    {
        private static int $activeOutputStreams = 0;

        private const STREAM_CHUNK_BYTES = 64 * 1024;

        private int $statusCode = 200;

        /** @var array<string, list<string>> */
        private array $headers = [];

        private string $body = '';

        /** @var list<string> */
        private array $chunks = [];

        private bool $streamStarted = false;

        public function status(int $statusCode): self
        {
            if ($statusCode < 100 || $statusCode > 599) {
                throw new \InvalidArgumentException('HTTP status must be between 100 and 599.');
            }

            $this->statusCode = $statusCode;
            return $this;
        }

        public function header(string $name, #[\SensitiveParameter] string $value): self
        {
            $this->headers[self::normalizeHeaderName($name)] = [self::validateHeaderValue($value)];
            return $this;
        }

        public function addHeader(string $name, #[\SensitiveParameter] string $value): self
        {
            $this->headers[self::normalizeHeaderName($name)][] = self::validateHeaderValue($value);
            return $this;
        }

        /** @param array<string, scalar|null> $options */
        public function cookie(string $name, #[\SensitiveParameter] string $value = '', array $options = []): self
        {
            $parts = [rawurlencode($name) . '=' . rawurlencode($value)];
            foreach ($options as $key => $option) {
                if ($option === false || $option === null) {
                    continue;
                }
                $label = match (strtolower($key)) {
                    'expires' => 'Expires',
                    'max-age' => 'Max-Age',
                    'domain' => 'Domain',
                    'path' => 'Path',
                    'samesite' => 'SameSite',
                    'secure' => 'Secure',
                    'httponly' => 'HttpOnly',
                    default => throw new \InvalidArgumentException("Unsupported cookie option {$key}."),
                };
                $parts[] = $option === true ? $label : $label . '=' . (string) $option;
            }
            return $this->addHeader('set-cookie', implode('; ', $parts));
        }

        public function send(string|int|float|bool|null $body): self
        {
            $this->body = match (true) {
                $body === null => '',
                is_bool($body) => $body ? 'true' : 'false',
                default => (string) $body,
            };

            if (!in_array($this->statusCode, [204, 304], true)) {
                $this->headers['content-type'] ??= ['text/plain; charset=utf-8'];
            }
            return $this;
        }

        /**
         * Encodes $data as the JSON body. The status changes only when $statusCode is given, so
         * `->status(201)->json($data)` keeps 201, as `send()` does.
         */
        public function json(#[\SensitiveParameter] mixed $data, ?int $statusCode = null): self
        {
            if ($statusCode !== null) {
                $this->status($statusCode);
            }
            $this->header('content-type', 'application/json; charset=utf-8');
            try {
                $this->body = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            } catch (\JsonException $error) {
                // Thrown from here, not from json_encode(), whose frame
                // would carry $data in the trace arguments.
                throw new \JsonException($error->getMessage(), $error->getCode());
            }
            return $this;
        }

        /** @param iterable<string|int|float|bool|null> $chunks */
        public function stream(iterable $chunks, string $contentType = 'application/octet-stream'): self
        {
            $this->header('content-type', $contentType);
            foreach ($chunks as $chunk) {
                $normalized = match (true) {
                    $chunk === null => '',
                    is_bool($chunk) => $chunk ? 'true' : 'false',
                    default => (string) $chunk,
                };
                $this->writeChunk($normalized);
            }
            return $this;
        }

        /**
         * Stream everything the producer writes to PHP's output as response
         * chunks. Chunk writes can suspend the request Fiber for client
         * backpressure while PHP is inside the output handler; the dispatcher
         * keeps the output-buffer stack intact for exactly that window.
         */
        public function streamOutput(callable $producer, int $chunkBytes = 64 * 1024): self
        {
            if ($chunkBytes < 1) {
                throw new \InvalidArgumentException('Output chunk size must be positive.');
            }
            $outputLevel = ob_get_level();
            ++self::$activeOutputStreams;
            try {
                ob_start(
                    function (string $buffer): string {
                        $this->writeChunk($buffer);
                        return '';
                    },
                    $chunkBytes,
                );
                $producer();
                if (ob_get_level() > $outputLevel) {
                    ob_end_flush();
                }
            } finally {
                while (ob_get_level() > $outputLevel) {
                    ob_end_clean();
                }
                --self::$activeOutputStreams;
            }
            return $this;
        }

        public static function isStreamingOutput(): bool
        {
            return self::$activeOutputStreams > 0;
        }

        public function writeChunk(string $chunk): self
        {
            if ($chunk === '') {
                return $this;
            }

            $length = strlen($chunk);
            for ($offset = 0; $offset < $length; $offset += self::STREAM_CHUNK_BYTES) {
                $this->emitChunk(substr($chunk, $offset, self::STREAM_CHUNK_BYTES));
            }
            return $this;
        }

        /** @param iterable<mixed> $events */
        public function sse(iterable $events): self
        {
            $this->header('cache-control', 'no-cache');
            $this->header('connection', 'keep-alive');
            $formatted = (static function () use ($events): \Generator {
                foreach ($events as $event) {
                    $payload = is_string($event)
                        ? $event
                        : json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                    foreach (preg_split('/\R/u', $payload) ?: [$payload] as $line) {
                        yield "data: {$line}\n";
                    }
                    yield "\n";
                }
            })();
            return $this->stream($formatted, 'text/event-stream; charset=utf-8');
        }

        public function isEmpty(): bool
        {
            return $this->body === '';
        }

        /** @return array{status: int, headers: array<string, list<string>>, body: string, chunks: list<string>} */
        public function export(): array
        {
            return [
                'status' => $this->statusCode,
                'headers' => $this->headers,
                'body' => $this->body,
                'chunks' => $this->chunks,
            ];
        }

        private function emitChunk(string $chunk): void
        {
            if (\Pam\Internal\Runtime::responseSent()) {
                return;
            }
            if (!\Pam\Async\NativeOperation::available()) {
                $this->chunks[] = $chunk;
                return;
            }

            $payload = ['chunk' => base64_encode($chunk)];
            if (!$this->streamStarted) {
                // The headers leave with the first chunk, as under PHP-FPM.
                \Pam\Internal\Runtime::sendStreamHeaders($this);
                $payload['response'] = $this->export();
                $this->streamStarted = true;
            }
            \Pam\Async\NativeOperation::execute(
                \Pam\Async\OperationKind::ResponseChunk,
                $payload,
                86_400.0,
            );
        }

        private static function normalizeHeaderName(string $name): string
        {
            $name = strtolower($name);
            if ($name === '' || preg_match('/^[!#$%&\'*+.^_`|~0-9a-z-]+$/D', $name) !== 1) {
                throw new \InvalidArgumentException('HTTP header name is invalid.');
            }
            return $name;
        }

        private static function validateHeaderValue(#[\SensitiveParameter] string $value): string
        {
            if (str_contains($value, "\r") || str_contains($value, "\n") || str_contains($value, "\0")) {
                throw new \InvalidArgumentException('HTTP header value contains forbidden bytes.');
            }
            return $value;
        }
    }

    final class Server
    {
        private readonly \Closure $handler;

        public function __construct(callable $handler, private readonly bool $native = false)
        {
            $this->handler = \Closure::fromCallable($handler);
        }

        public static function create(callable $handler): self
        {
            return new self($handler, false);
        }

        /**
         * Register a runtime-aware handler that reads the request from the SAPI
         * environment and receives only the PAM response transport.
         *
         * @param callable(Response):mixed $handler
         */
        public static function createNative(callable $handler): self
        {
            return new self($handler, true);
        }

        /**
         * Without a port, the server listens on the address `pam start --listen`
         * gave the cluster, read from `PAM_HOST` and `PAM_PORT` (127.0.0.1:3000
         * when neither is set). A port given here always wins.
         *
         * @param array<string, mixed> $options
         */
        public function listen(
            ?int $port = null,
            ?string $host = null,
            array $options = [],
        ): void {
            if ($port === null) {
                [$defaultHost, $port] = \Pam\Internal\Runtime::listenAddress();
                $host ??= $defaultHost;
            }
            $host ??= '127.0.0.1';
            if ($this->native) {
                \Pam\Internal\Runtime::registerNativeHttpHandler($this->handler);
            } else {
                \Pam\Internal\Runtime::registerHttpHandler($this->handler);
            }
            \Pam\Internal\Runtime::listen($port, $host, $options);
        }
    }

    /**
     * Thrown into a request when its client disconnects, where the request waits (I/O,
     * `Pam\Async\delay()`). Catch it to tell a client that left from a handler that failed.
     * Cleanup that waits again (in a finally, a catch or a destructor) gets it again at each
     * wait, so I/O after a disconnect is best effort; after 64 of them the runtime drops the
     * request and PHP force-closes its Fiber.
     */
    class RequestCancelled extends \RuntimeException
    {
    }

    /**
     * Thrown into PHP code that keeps the worker's thread past the request's
     * `requestTimeoutMs` (a CPU loop, a retry loop around sleeps): the client has its 504
     * already. It is an `\Error`, so `catch (\Exception)` lets it through, and the request's
     * `finally` blocks and cleanups run. Code that swallows it and keeps the thread a second
     * longer is stopped with a fatal error, and the worker then serves nothing more with PHP.
     */
    final class RequestTimedOut extends \Error
    {
    }
}

namespace Pam\WS {
    /** @internal What a queued WebSocket message is, for the engine. */
    enum OutboundMessageKind: int
    {
        case Event = 1;
        case Acknowledgement = 2;
        case Binary = 3;
        case Close = 4;
    }

    /** @internal Who a queued WebSocket message goes to, for the engine. */
    enum OutboundTarget: int
    {
        case Socket = 1;
        case Broadcast = 2;
        case Room = 3;
    }

    final class Socket
    {
        public function __construct(
            public readonly string $id,
            public readonly ?string $resumeToken = null,
        ) {
        }

        public function on(string $event, callable $handler): self
        {
            \Pam\Internal\Runtime::onSocketEvent($this->id, $event, $handler);
            return $this;
        }

        public function emit(string $event, mixed $data = null): self
        {
            \Pam\Internal\Runtime::emitToSocket($this->id, $event, $data);
            return $this;
        }

        public function emitBinary(string $data): self
        {
            \Pam\Internal\Runtime::emitBinaryToSocket($this->id, $data);
            return $this;
        }

        public function join(string $room): self
        {
            \Pam\Internal\Runtime::joinRoom($this->id, $room);
            return $this;
        }

        public function leave(string $room): self
        {
            \Pam\Internal\Runtime::leaveRoom($this->id, $room);
            return $this;
        }

        public function close(string $reason = 'closed by application'): void
        {
            \Pam\Internal\Runtime::closeSocket($this->id, $reason);
        }
    }

    final class Acknowledgement
    {
        private bool $sent = false;

        public function __construct(
            private readonly string $socketId,
            private readonly string|int|null $messageId,
        ) {
        }

        public function send(mixed $data = null): void
        {
            if ($this->sent || $this->messageId === null) {
                return;
            }
            $this->sent = true;
            \Pam\Internal\Runtime::acknowledge($this->socketId, $this->messageId, $data);
        }
    }

    final class RoomEmitter
    {
        /**
         * @param list<string> $except socket IDs that do not get this emitter's events
         */
        public function __construct(
            private readonly string $room,
            private readonly array $except = [],
        ) {
        }

        /**
         * The same room without the given sockets, on this worker and, through
         * the adapter, on the other workers and nodes: the "to others" emit of
         * a socket that already applied its own change. Returns a new emitter;
         * this one keeps its sockets.
         */
        public function except(string ...$socketIds): self
        {
            return new self($this->room, array_values(array_unique([...$this->except, ...$socketIds])));
        }

        public function emit(string $event, mixed $data = null): self
        {
            \Pam\Internal\Runtime::emitToRoom($this->room, $event, $data, $this->except);
            return $this;
        }
    }

    final class Server
    {
        public function on(string $event, callable $handler): self
        {
            \Pam\Internal\Runtime::onServerEvent($event, $handler);
            return $this;
        }

        public function emit(string $event, mixed $data = null): self
        {
            \Pam\Internal\Runtime::broadcast($event, $data);
            return $this;
        }

        public function to(string $room): RoomEmitter
        {
            return new RoomEmitter($room);
        }

        public function auth(callable $authenticator): self
        {
            \Pam\Internal\Runtime::registerSocketAuthenticator($authenticator);
            return $this;
        }

        public function adapter(Adapter $adapter): self
        {
            \Pam\Internal\Runtime::registerSocketAdapter($adapter);
            return $this;
        }
    }
}

namespace Pam\Internal {
    use Pam\Http\Request;
    use Pam\Http\Response;
    use Pam\Http\Psr15\Pipeline;
    use Pam\Http\Psr7\ServerRequest as PsrServerRequest;
    use Pam\Http\Psr7\Stream as PsrStream;
    use Pam\Http\Psr7\UploadedFile as PsrUploadedFile;
    use Pam\Http\Psr7\Uri as PsrUri;
    use Pam\WS\OutboundTarget;
    use Pam\WS\OutboundMessageKind;
    use Pam\WS\Acknowledgement;
    use Pam\WS\Adapter;
    use Pam\WS\Socket;
    use Psr\Http\Message\ResponseInterface as PsrResponseInterface;
    use Psr\Http\Server\MiddlewareInterface;
    use Psr\Http\Server\RequestHandlerInterface;

    enum InboundEventKind: int
    {
        case Connection = 1;
        case Message = 2;
        case Disconnect = 3;
        case Binary = 4;
        case Tick = 5;
    }

    enum HttpDispatchState: int
    {
        case Complete = 1;
        case Suspended = 2;
    }

    /** How far a native handler's response got while the handler still runs. */
    enum NativeResponseState
    {
        /** Nothing went out: the response leaves when the handler returns. */
        case Pending;
        /** flush() sent its headers and a first chunk. */
        case Streaming;
        /** fastcgi_finish_request() ended it: later output is dropped. */
        case Finished;
    }

    enum RouteKind: int
    {
        case Legacy = 1;
        case Psr = 2;
        case WebSocket = 3;
        case Framework = 4;
        case Raw = 5;
    }

    /** The runtime's own cancellation; code outside the runtime catches `Pam\Http\RequestCancelled`. */
    final class HttpRequestCancelled extends \Pam\Http\RequestCancelled
    {
    }

    /**
     * A WebSocket message the client got wrong (not JSON, not an object, no
     * event, no handler for its event, a bad acknowledgement id, binary with
     * no handler). The client's mistake, not the application's: it is logged
     * as a warning, and too many of them close the socket.
     */
    final class WebSocketProtocolError extends \RuntimeException
    {
    }

    final class PendingHttpDispatch
    {
        /** @var array<string, mixed> */
        public array $globals = [];

        /** @var list<string> */
        public array $nativeHeaders = [];

        public int $statusCode = 200;
        public bool $native = false;
        public string $output = '';
        public string $sessionId = '';
        /** ext/session's SID constant while the dispatch was suspended. */
        public string $sid = '';
        public bool $resumeSession = false;
        public ?int $outputBufferBaseLevel = null;
        /** The request's own output buffers are parked while it is suspended. */
        public bool $outputParked = false;
        /** So is its header_register_callback() callback. */
        public bool $headerCallbackParked = false;
        /** Its streamed response is under way: the headers are out. */
        public bool $headersSent = false;
        /** Where the dispatch step in progress opened its capture buffer. */
        public int $captureLevel = 0;
        /** A native handler's response: flush() streams it, fastcgi_finish_request() ends it. */
        public ?\Pam\Http\Response $response = null;
        public NativeResponseState $responseState = NativeResponseState::Pending;
        /** What flush() calls during its steps: see pam_native_flush_handler(). */
        public ?\Closure $flushHandler = null;

        /** @param \Fiber<\Throwable, mixed, string, \Pam\Async\Suspension|null> $fiber */
        public function __construct(
            public readonly string $requestId,
            public readonly \Fiber $fiber,
        ) {
        }
    }

    final class Runtime
    {
        /** How many waits of a cancelled request's cleanup are cancelled before it is dropped. */
        private const CANCEL_ATTEMPTS = 64;

        /**
         * The name ob_list_handlers() gives the capture buffer's handler.
         * Integrations look for it too (pushinbr/pam-leaf finds the capture
         * buffer by it), so it does not change.
         */
        private const CAPTURE_HANDLER = 'Pam\\Internal\\Runtime::captureOutput';
        /** A native handler failed after its response started: the server aborts it. */
        private const RESPONSE_ABORTED = "\x89PAM\x04";

        /**
         * The capture buffer's handler, made once so ob_start() does not
         * resolve a callable string on every dispatch step. PHP 8.5 names a
         * first-class callable after its method in ob_list_handlers(); 8.4
         * names it Closure::__invoke, so there the string stays.
         *
         * @var (\Closure(string): string)|callable-string|null
         */
        private static \Closure|string|null $captureHandler = null;

        /** @var array<string, array<string, callable>> */
        private static array $routes = [];

        /** @var array<string, mixed>|null */
        private static ?array $server = null;

        /** @var array<string, callable> */
        private static array $serverHandlers = [];

        /** @var array<string, array<string, callable>> */
        private static array $socketHandlers = [];

        /** @var array<string, true> */
        private static array $connectedSockets = [];

        /** @var array<string, array<string, true>> */
        private static array $rooms = [];

        /** Client protocol errors a socket may make within the window; the next one closes it with 1008. */
        private const WS_PROTOCOL_ERROR_LIMIT = 10;

        private const WS_PROTOCOL_ERROR_WINDOW_NS = 60_000_000_000;

        /** Bytes of a client's event name that reach a log line or an error message. */
        private const WS_EVENT_NAME_LOG_BYTES = 128;

        /** @var array<string, list<int|float>> hrtime(true) of each recent protocol error, per socket */
        private static array $wsProtocolErrors = [];

        /** @var array<string, true> sockets closed for protocol errors, until they disconnect */
        private static array $wsClosedForProtocolErrors = [];

        /** @var list<string> JSON of each command queued during a WebSocket event */
        private static array $outbound = [];

        private static bool $dispatchingWs = false;

        private static ?bool $nativeWsOutbound = null;

        private static float $adapterPausedUntil = 0.0;

        private static int $adapterFailures = 0;

        private static float $adapterPublishPausedUntil = 0.0;

        private static int $adapterPublishFailures = 0;

        /** Events since the last publish failure that reached only this worker's sockets. */
        private static int $adapterLocalOnly = 0;

        private static mixed $socketAuthenticator = null;

        private static ?Adapter $socketAdapter = null;

        private static bool $warnedSocketsWithoutAdapter = false;

        /** Whether an unhandled exception retires this worker; false once it did. */
        private static ?bool $retireOnException = null;

        private static string $nodeId = '';

        private static mixed $psrHandler = null;

        private static ?\Closure $httpHandler = null;

        private static ?\Closure $nativeHttpHandler = null;

        /** @var list<array{method: string, path: string, kind: int}> */
        private static array $routeMetadata = [];

        /** @var list<MiddlewareInterface|\Closure> */
        private static array $middleware = [];

        private static int $completedDispatches = 0;

        private static ?bool $nativeEncoder = null;
        /** Whether the server sends fastcgi_finish_request()'s response during the call. */
        private static ?bool $nativeResponseEnd = null;

        private static ?bool $nativeReset = null;
        private static ?bool $nativeHeadersSent = null;
        private static ?bool $nativeSid = null;
        private static ?bool $nativeOutput = null;
        private static ?bool $nativeFlush = null;
        private static ?int $outputStreamBytes = null;
        private static ?bool $nativeHeaderCallback = null;
        private static ?bool $nativeParseStr = null;

        /**
         * Per-request settings read from the server options once:
         * [leakDetectionSampleRate, leakThresholdBytes, gcCollectCyclesEvery, gcMemCachesEvery].
         *
         * @var array{int, int, int, int}|null
         */
        private static ?array $requestConfig = null;

        /** @var array<string, PendingHttpDispatch> */
        private static array $httpDispatches = [];

        /**
         * $_ENV at the worker's first request: every request starts from it,
         * as under PHP-FPM, where a request's changes end with it.
         *
         * @var array<array-key, mixed>|null
         */
        private static ?array $workerEnv = null;

        public static function registerRoute(string $method, string $path, callable $handler): void
        {
            $method = strtoupper($method);
            if ($path === '' || $path[0] !== '/') {
                throw new \InvalidArgumentException('Route paths must start with /.');
            }

            self::$routes[$method][$path] = $handler;
        }

        public static function registerPsrHandler(mixed $handler): void
        {
            if (!interface_exists(RequestHandlerInterface::class)) {
                throw new \LogicException('Install psr/http-server-handler to use PSR-15 handlers.');
            }
            if (!$handler instanceof RequestHandlerInterface && !is_callable($handler)) {
                throw new \InvalidArgumentException('A PSR handler must be callable or implement RequestHandlerInterface.');
            }
            self::$psrHandler = $handler instanceof RequestHandlerInterface
                ? $handler
                : \Closure::fromCallable($handler);
        }

        public static function registerHttpHandler(callable $handler): void
        {
            if (self::$httpHandler !== null || self::$nativeHttpHandler !== null) {
                throw new \LogicException('An HTTP application handler is already registered.');
            }
            self::$httpHandler = \Closure::fromCallable($handler);
        }

        public static function registerNativeHttpHandler(callable $handler): void
        {
            if (self::$httpHandler !== null || self::$nativeHttpHandler !== null) {
                throw new \LogicException('An HTTP application handler is already registered.');
            }
            self::$nativeHttpHandler = \Closure::fromCallable($handler);
        }

        public static function describeRoute(string $method, string $path): void
        {
            $method = strtoupper($method);
            if ($method === '' || $path === '' || $path[0] !== '/') {
                throw new \InvalidArgumentException('Route metadata requires a method and an absolute path.');
            }
            self::$routeMetadata[] = [
                'method' => $method,
                'path' => $path,
                'kind' => RouteKind::Framework->value,
            ];
        }

        public static function registerMiddleware(mixed $middleware): void
        {
            if (!interface_exists(MiddlewareInterface::class)) {
                throw new \LogicException('Install psr/http-server-middleware to use PSR-15 middleware.');
            }
            if (!$middleware instanceof MiddlewareInterface && !is_callable($middleware)) {
                throw new \InvalidArgumentException('Middleware must be callable or implement MiddlewareInterface.');
            }
            self::$middleware[] = $middleware instanceof MiddlewareInterface
                ? $middleware
                : \Closure::fromCallable($middleware);
        }

        /**
         * The address a server without an explicit port listens on: `PAM_HOST`
         * and `PAM_PORT`, which `pam start --listen` sets for its workers.
         *
         * @return array{string, int}
         */
        public static function listenAddress(): array
        {
            $host = getenv('PAM_HOST');
            $host = is_string($host) && $host !== '' ? $host : '127.0.0.1';
            $port = getenv('PAM_PORT');
            if (!is_string($port) || $port === '') {
                return [$host, 3000];
            }
            if (preg_match('/^[0-9]{1,5}$/D', $port) !== 1 || (int) $port < 1 || (int) $port > 65535) {
                throw new \InvalidArgumentException(
                    sprintf('PAM_PORT must be a port number between 1 and 65535, got "%s".', $port),
                );
            }
            return [$host, (int) $port];
        }

        /**
         * pam_handle_requests(): the native handler on the address of the
         * server, registered by the entrypoint before the server starts.
         *
         * @param array<array-key, mixed> $options
         */
        public static function handleRequests(callable $handler, array $options): void
        {
            foreach (array_keys($options) as $name) {
                if ($name !== 'maxRequests') {
                    throw new \ValueError(sprintf(
                        'pam_handle_requests(): unknown option "%s"; the only option is "maxRequests".',
                        $name,
                    ));
                }
            }
            $maxRequests = $options['maxRequests'] ?? 0;
            if (!is_int($maxRequests) || $maxRequests < 0) {
                throw new \ValueError('pam_handle_requests(): option "maxRequests" must be an integer of 0 or more.');
            }
            if (self::$workerEnv !== null) {
                throw new \LogicException(
                    'pam_handle_requests() was called while the server serves a request; '
                    . 'call it once, from the entrypoint script, before the server starts.',
                );
            }
            // One request at a time per worker, as under PHP-FPM and FrankenPHP:
            // a framework's kernel, container and request stack are not safe
            // for a second request that starts while the first one waits on PAM
            // (flush(), a Pam\Async call).
            $listenOptions = ['maxConcurrentRequests' => 1];
            if ($maxRequests > 0) {
                $listenOptions['maxRequests'] = $maxRequests;
            }
            \Pam\Http\Server::createNative($handler)->listen(options: $listenOptions);
        }

        /** @param array<string, mixed> $options */
        public static function listen(int $port, string $host, array $options = []): void
        {
            if ($port < 1 || $port > 65535) {
                throw new \InvalidArgumentException('Port must be between 1 and 65535.');
            }
            if ($host === '') {
                throw new \InvalidArgumentException('Host cannot be empty.');
            }

            $responseStreamQueueCapacity = self::integerOption(
                $options,
                'responseStreamQueueCapacity',
                16,
            );
            $maxResponseBytes = self::integerOption(
                $options,
                'maxResponseBytes',
                256 * 1024 * 1024,
            );
            $maxResponseChunkBytes = self::integerOption(
                $options,
                'maxResponseChunkBytes',
                1024 * 1024,
            );
            if ($maxResponseChunkBytes > $maxResponseBytes) {
                throw new \InvalidArgumentException(
                    'maxResponseChunkBytes cannot exceed maxResponseBytes.',
                );
            }

            self::$server = [
                'host' => $host,
                'port' => $port,
                'maxBodyBytes' => self::integerOption($options, 'maxBodyBytes', 2 * 1024 * 1024),
                'maxHeaderBytes' => self::integerOption($options, 'maxHeaderBytes', 32 * 1024),
                'maxHeaders' => self::integerOption($options, 'maxHeaders', 100),
                'requestTimeoutMs' => self::integerOption($options, 'requestTimeoutMs', 30_000),
                'maxConcurrentRequests' => self::integerOption($options, 'maxConcurrentRequests', 4096),
                // 0: derived from the open file limit by the runtime.
                'maxConnections' => self::integerOption($options, 'maxConnections', 0, true),
                'maxInflightBodyBytes' => self::integerOption(
                    $options,
                    'maxInflightBodyBytes',
                    self::defaultInflightBodyBytes(),
                    true,
                ),
                'phpExecutorQueueCapacity' => self::integerOption($options, 'phpExecutorQueueCapacity', 1_024),
                'responseStreamQueueCapacity' => $responseStreamQueueCapacity,
                'maxResponseBytes' => $maxResponseBytes,
                'maxResponseChunkBytes' => $maxResponseChunkBytes,
                'headerReadTimeoutMs' => self::integerOption($options, 'headerReadTimeoutMs', 10_000),
                // HTTP/2 (h2c and TLS ALPN): streams per connection and flow-control windows.
                'http2MaxConcurrentStreams' => self::integerOption($options, 'http2MaxConcurrentStreams', 256),
                'http2StreamWindowBytes' => self::integerOption($options, 'http2StreamWindowBytes', 1024 * 1024),
                'http2ConnectionWindowBytes' => self::integerOption($options, 'http2ConnectionWindowBytes', 4 * 1024 * 1024),
                'bodyReadTimeoutMs' => self::integerOption($options, 'bodyReadTimeoutMs', 30_000),
                'rateLimitPerSecond' => self::integerOption($options, 'rateLimitPerSecond', 0, true),
                'rateLimitIpv6Prefix' => self::rateLimitIpv6PrefixOption($options),
                'corsOrigins' => self::stringListOption($options, 'corsOrigins'),
                'trustedProxies' => self::stringListOption($options, 'trustedProxies'),
                'metricsPath' => self::stringOption($options, 'metricsPath', '/metrics'),
                'metricsToken' => self::nullableStringOption($options, 'metricsToken'),
                'metricsPublic' => self::booleanOption($options, 'metricsPublic', false),
                'tlsCert' => self::nullableStringOption($options, 'tlsCert'),
                'tlsKey' => self::nullableStringOption($options, 'tlsKey'),
                'http3' => self::booleanOption($options, 'http3', true),
                'websocketOrigins' => self::stringListOption($options, 'websocketOrigins'),
                'websocketMaxConnections' => self::integerOption($options, 'websocketMaxConnections', 10_000),
                'websocketMaxMessageBytes' => self::integerOption($options, 'websocketMaxMessageBytes', 1024 * 1024),
                'websocketQueueCapacity' => self::integerOption($options, 'websocketQueueCapacity', 256),
                'websocketHeartbeatMs' => self::integerOption($options, 'websocketHeartbeatMs', 15_000),
                'websocketTimeoutMs' => self::integerOption($options, 'websocketTimeoutMs', 45_000),
                'websocketCompression' => self::booleanOption($options, 'websocketCompression', true),
                'websocketAdapterPollMs' => self::adapterPollOption($options),
                'exposeErrors' => self::booleanOption($options, 'exposeErrors', false),
                'telemetryHeaders' => self::booleanOption($options, 'telemetryHeaders', false),
                'accessLog' => self::booleanOption($options, 'accessLog', false),
                'accessLogSampleRate' => self::integerOption($options, 'accessLogSampleRate', 1),
                // null: the core's default list of sensitive query parameters
                'accessLogRedactQuery' => self::accessLogRedactQueryOption($options),
                'routeMetrics' => self::booleanOption($options, 'routeMetrics', false),
                'routeMetricsMaxEntries' => self::integerOption($options, 'routeMetricsMaxEntries', 256),
                'responseCachePaths' => self::absolutePathListOption($options, 'responseCachePaths'),
                'responseCacheVaryHeaders' => self::stringListOption($options, 'responseCacheVaryHeaders'),
                'responseCacheTtlMs' => self::integerOption($options, 'responseCacheTtlMs', 30_000),
                'responseCacheStaleWhileRevalidateMs' => self::integerOption($options, 'responseCacheStaleWhileRevalidateMs', 0, true),
                'responseCacheMaxEntries' => self::integerOption($options, 'responseCacheMaxEntries', 1_024),
                'responseCacheMaxBytes' => self::integerOption($options, 'responseCacheMaxBytes', 64 * 1024 * 1024),
                'responseCachePurgePath' => self::nullableStringOption($options, 'responseCachePurgePath'),
                'responseCachePurgeSecret' => self::nullableStringOption($options, 'responseCachePurgeSecret'),
                'responseCacheTagHeader' => self::stringOption($options, 'responseCacheTagHeader', 'x-pam-cache-tags'),
                'responseCache' => self::booleanOption($options, 'responseCache', false),
                'responseCacheAllowCookies' => self::booleanOption($options, 'responseCacheAllowCookies', false),
                'responseCacheAllowAuthorization' => self::booleanOption($options, 'responseCacheAllowAuthorization', false),
                'responseCacheIgnoredQueryParams' => self::stringListOption($options, 'responseCacheIgnoredQueryParams'),
                'responseCacheStatuses' => self::statusListOption($options, 'responseCacheStatuses', [200, 203, 204, 300, 301, 308, 404, 410]),
                'responseCacheMaxObjectBytes' => self::integerOption($options, 'responseCacheMaxObjectBytes', 8 * 1024 * 1024),
                'responseCacheMaxTtlMs' => self::integerOption($options, 'responseCacheMaxTtlMs', 7 * 24 * 3600 * 1000),
                'responseCacheCompress' => self::booleanOption($options, 'responseCacheCompress', true),
                'responseCacheStatusHeader' => self::booleanOption($options, 'responseCacheStatusHeader', true),
                'responseCacheInvalidationLog' => self::nullableStringOption($options, 'responseCacheInvalidationLog'),
                // pam start workers: recycled after this many requests, like
                // --max-requests (the lower of the two wins); 0: no own limit.
                'maxRequests' => self::integerOption($options, 'maxRequests', 0, true),
                'gcCollectCyclesEvery' => self::integerOption($options, 'gcCollectCyclesEvery', 256, true),
                'gcMemCachesEvery' => self::integerOption($options, 'gcMemCachesEvery', 1024, true),
                'leakDetectionSampleRate' => self::integerOption(
                    $options,
                    'leakDetectionSampleRate',
                    1024,
                    true,
                ),
                'leakThresholdBytes' => self::integerOption(
                    $options,
                    'leakThresholdBytes',
                    8 * 1024 * 1024,
                ),
                'websocketResumeSecret' => self::nullableStringOption($options, 'websocketResumeSecret'),
                'websocketResumeTtlSeconds' => self::integerOption($options, 'websocketResumeTtlSeconds', 86_400),
                // The transport streams multipart uploads to disk with PHP's
                // own upload settings.
                'uploads' => self::uploadLimits(),
            ];
            self::$requestConfig = null;
            if (!self::$server['exposeErrors']) {
                // Without php.ini (pam -n, a bare embed SDK) PHP displays
                // errors, and in server mode they land in response bodies with
                // file paths (audit B4). They still reach the error log.
                ini_set('display_errors', '0');
                ini_set('log_errors', '1');
            }
        }

        /**
         * The MAX_FILE_SIZE field read like PHP's strtoll(): its leading
         * digits count ("2x" is 2). 0 sets no limit; a negative value is
         * returned as -1 and refuses any file with data.
         */
        private static function multipartFormMaxBytes(string $value): int
        {
            if (preg_match('/^[ \t\n\v\f\r]*([+-]?)0*([0-9]*)/', $value, $matches) !== 1 || $matches[2] === '') {
                return 0;
            }
            if ($matches[1] === '-') {
                return -1;
            }
            // Saturated at PHP_INT_MAX: no file is that large.
            return strlen($matches[2]) > 18 ? PHP_INT_MAX : (int) $matches[2];
        }

        /** PHP's max_multipart_body_parts; -1 (the default) means max_input_vars + max_file_uploads. */
        private static function multipartPartLimit(): int
        {
            $configured = ini_get('max_multipart_body_parts');
            $parts = is_string($configured) && trim($configured) !== '' ? (int) $configured : -1;
            if ($parts < 0) {
                $parts = max(0, (int) ini_get('max_input_vars')) + max(0, (int) ini_get('max_file_uploads'));
            }
            return $parts;
        }

        /** @return array{enabled: bool, maxFileBytes: int, maxPostBytes: int, maxFiles: int, maxParts: int, temporaryDirectory: string} */
        private static function uploadLimits(): array
        {
            $bytes = static function (string $name): int {
                $value = ini_get($name);
                if (!is_string($value) || trim($value) === '') {
                    return 0;
                }

                return max(0, (int) @ini_parse_quantity($value));
            };
            $directory = ini_get('upload_tmp_dir');

            return [
                'enabled' => filter_var(ini_get('file_uploads'), FILTER_VALIDATE_BOOL),
                'maxFileBytes' => $bytes('upload_max_filesize'),
                'maxPostBytes' => $bytes('post_max_size'),
                'maxFiles' => max(0, (int) ini_get('max_file_uploads')),
                'maxParts' => self::multipartPartLimit(),
                'temporaryDirectory' => is_string($directory) && $directory !== ''
                    ? $directory
                    : sys_get_temp_dir(),
            ];
        }

        /**
         * true drops the query from logged targets, false keeps it raw, a
         * list of parameter names filters their values.
         *
         * @param array<string, mixed> $options
         * @return bool|list<string>|null
         */
        private static function accessLogRedactQueryOption(array $options): bool|array|null
        {
            $value = $options['accessLogRedactQuery'] ?? null;
            if ($value === null || is_bool($value)) {
                return $value;
            }
            $names = is_array($value) ? self::stringListOption($options, 'accessLogRedactQuery') : null;
            if ($names === null || in_array('', $names, true)) {
                throw new \InvalidArgumentException('accessLogRedactQuery must be a boolean or a list of parameter names.');
            }
            return $names;
        }

        /** @param array<string, mixed> $options */
        private static function booleanOption(array $options, string $key, bool $default): bool
        {
            $value = $options[$key] ?? $default;
            if (!is_bool($value)) {
                throw new \InvalidArgumentException("{$key} must be a boolean.");
            }
            return $value;
        }

        /**
         * @param array<string, mixed> $options
         * @return list<string>
         */
        private static function absolutePathListOption(array $options, string $key): array
        {
            $values = self::stringListOption($options, $key);
            foreach ($values as $value) {
                if ($value === '' || $value[0] !== '/') {
                    throw new \InvalidArgumentException("{$key} entries must be absolute HTTP paths.");
                }
            }

            return array_values(array_unique($values));
        }

        /**
         * A quarter of memory_limit: every request of a worker shares that
         * limit, and the body of a request PHP holds (suspended requests
         * keep theirs) is copied by parsing. 0 (no budget) without a limit.
         */
        private static function defaultInflightBodyBytes(): int
        {
            $limit = (string) ini_get('memory_limit');
            $bytes = function_exists('ini_parse_quantity')
                ? @ini_parse_quantity($limit)
                : (int) $limit;
            return $bytes > 0 ? intdiv($bytes, 4) : 0;
        }

        /**
         * How often a worker that holds a WebSocket session drains the adapter
         * (milliseconds): 0, or 10 and up; 0 drains only on events and heartbeats.
         *
         * @param array<string, mixed> $options
         */
        private static function adapterPollOption(array $options): int
        {
            $value = $options['websocketAdapterPollMs'] ?? 100;
            if (!is_int($value) || $value < 0 || ($value > 0 && $value < 10)) {
                throw new \InvalidArgumentException('websocketAdapterPollMs must be 0 or at least 10.');
            }
            return $value;
        }

        /**
         * Leading bits of an IPv6 client address that rateLimitPerSecond keys on
         * (32 to 128, default 56): one bucket per customer network, not per
         * address. IPv4 clients are always keyed by address.
         *
         * @param array<string, mixed> $options
         */
        private static function rateLimitIpv6PrefixOption(array $options): int
        {
            $value = $options['rateLimitIpv6Prefix'] ?? 56;
            if (!is_int($value) || $value < 32 || $value > 128) {
                throw new \InvalidArgumentException('rateLimitIpv6Prefix must be an integer from 32 to 128.');
            }
            return $value;
        }

        /** @param array<string, mixed> $options */
        private static function integerOption(
            array $options,
            string $key,
            int $default,
            bool $allowZero = false,
        ): int {
            $value = $options[$key] ?? $default;
            if (!is_int($value) || ($allowZero ? $value < 0 : $value <= 0)) {
                throw new \InvalidArgumentException("{$key} must be a positive integer.");
            }
            return $value;
        }

        /** @return array{int, int, int, int} */
        private static function requestConfig(): array
        {
            return self::$requestConfig ??= [
                self::serverInteger('leakDetectionSampleRate', 1024),
                self::serverInteger('leakThresholdBytes', 8 * 1024 * 1024),
                self::serverInteger('gcCollectCyclesEvery', 256),
                self::serverInteger('gcMemCachesEvery', 1024),
            ];
        }

        private static function serverInteger(string $key, int $default): int
        {
            $value = self::$server[$key] ?? $default;
            return is_int($value) ? $value : $default;
        }

        /**
         * @param array<string, mixed> $options
         * @return list<string>
         */
        /**
         * @param array<string, mixed> $options
         * @param list<int> $default
         * @return list<int>
         */
        private static function statusListOption(array $options, string $key, array $default): array
        {
            $value = $options[$key] ?? $default;
            if (!is_array($value)) {
                throw new \InvalidArgumentException("{$key} must be a list of HTTP status codes.");
            }
            $result = [];
            foreach ($value as $item) {
                if (is_string($item) && ctype_digit($item)) {
                    $item = (int) $item;
                }
                if (!is_int($item) || $item < 100 || $item > 599) {
                    throw new \InvalidArgumentException("{$key} must be a list of HTTP status codes.");
                }
                $result[] = $item;
            }
            return $result;
        }

        /**
         * @param array<string, mixed> $options
         * @return list<string>
         */
        private static function stringListOption(array $options, string $key): array
        {
            $value = $options[$key] ?? [];
            if (!is_array($value)) {
                throw new \InvalidArgumentException("{$key} must be a list of strings.");
            }
            $result = [];
            foreach ($value as $item) {
                if (!is_string($item)) {
                    throw new \InvalidArgumentException("{$key} must be a list of strings.");
                }
                $result[] = $item;
            }
            return $result;
        }

        /** @param array<string, mixed> $options */
        private static function stringOption(array $options, string $key, string $default): string
        {
            $value = $options[$key] ?? $default;
            if (!is_string($value) || $value === '') {
                throw new \InvalidArgumentException("{$key} must be a non-empty string.");
            }
            return $value;
        }

        /** @param array<string, mixed> $options */
        private static function nullableStringOption(array $options, string $key): ?string
        {
            $value = $options[$key] ?? null;
            if ($value !== null && (!is_string($value) || $value === '')) {
                throw new \InvalidArgumentException("{$key} must be a non-empty string or null.");
            }
            return $value;
        }

        public static function serverConfig(): string
        {
            if (self::$server === null) {
                return 'null';
            }
            // The adapter may be registered after listen(): the server reads
            // this once the application script finished.
            self::warnSocketsWithoutAdapter();
            return json_encode(
                self::$server + ['websocketAdapter' => self::$socketAdapter !== null],
                JSON_THROW_ON_ERROR,
            );
        }

        /**
         * Without an adapter an event reaches only the sockets of the worker
         * that emits it, and `pam start` runs one worker per core by default:
         * most events are lost without an error. One warning per server, from
         * the process that boots the application once (the zygote, or a
         * PAM_WORKERS cluster before it forks) or else from worker 1.
         */
        private static function warnSocketsWithoutAdapter(): void
        {
            if (
                self::$warnedSocketsWithoutAdapter
                || self::$socketAdapter !== null
                || !isset(self::$serverHandlers['connection'])
            ) {
                return;
            }
            $workers = max((int) getenv('PAM_WORKER_COUNT'), (int) getenv('PAM_WORKERS'));
            $worker = getenv('PAM_WORKER_ID');
            if ($workers < 2 || !in_array($worker, [false, '', '1'], true) || getenv('PAM_TASK_WORKER') === '1') {
                return;
            }
            self::$warnedSocketsWithoutAdapter = true;
            \Pam\Observability\Telemetry::log(
                'warning',
                'WebSocket events reach only the sockets of the worker that emits them: {workers} workers and no adapter. '
                . "Share them through Redis or NATS: (new \\Pam\\WS\\Server())->adapter(new \\Pam\\WS\\RedisStreamsAdapter('127.0.0.1', 6379, 'app'))",
                ['workers' => $workers],
            );
        }

        public static function runtimeInfo(): string
        {
            $extensions = get_loaded_extensions();
            sort($extensions);

            return json_encode([
                'phpVersion' => PHP_VERSION,
                'phpVersionId' => PHP_VERSION_ID,
                'sapi' => PHP_SAPI,
                'zendVersion' => zend_version(),
                'nativeAbiVersion' => \Pam\Native\Api::abiVersion(),
                'zts' => (bool) PHP_ZTS,
                'debug' => (bool) PHP_DEBUG,
                'integerSize' => PHP_INT_SIZE,
                'iniLoaded' => php_ini_loaded_file() ?: null,
                'iniScanned' => array_values(array_filter(array_map(
                    static fn (string $path): string => trim($path),
                    explode(',', (string) php_ini_scanned_files()),
                ))),
                'extensions' => $extensions,
                'composerAutoloaded' => class_exists(
                    \Composer\Autoload\ClassLoader::class,
                    false,
                ),
                'xdebugLoaded' => extension_loaded('xdebug'),
                'opcacheLoaded' => extension_loaded('Zend OPcache'),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        }

        public static function runtimeMetrics(): string
        {
            return json_encode([
                'fibers' => \Pam\Async\Scheduler::pendingCount(),
                'memoryBytes' => memory_get_usage(true),
                'peakMemoryBytes' => memory_get_peak_usage(true),
                'httpDispatches' => count(self::$httpDispatches),
                ...\Pam\Runtime\LeakDetector::metrics(),
            ], JSON_THROW_ON_ERROR);
        }

        public static function runtimeDiagnostics(): string
        {
            $snapshot = \Pam\Diagnostics\Diagnostics::snapshot();
            $snapshot = [
                'schemaVersion' => 1,
                'surfaceCode' => 1,
                'capturedAtUnixMs' => (int) floor(microtime(true) * 1000),
                ...$snapshot,
            ];
            $snapshot['connections'] = [
                'httpDispatches' => count(self::$httpDispatches),
                'websockets' => count(self::$connectedSockets),
                'rooms' => count(self::$rooms),
            ];
            return json_encode(
                $snapshot,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
            );
        }

        public static function routesInfo(): string
        {
            $routes = self::$routeMetadata;
            foreach (self::$routes as $method => $methodRoutes) {
                foreach (array_keys($methodRoutes) as $path) {
                    $routes[] = [
                        'method' => $method,
                        'path' => $path,
                        'kind' => RouteKind::Legacy->value,
                    ];
                }
            }
            if (self::$psrHandler !== null) {
                $routes[] = [
                    'method' => '*',
                    'path' => '*',
                    'kind' => RouteKind::Psr->value,
                ];
            } elseif ((self::$httpHandler !== null || self::$nativeHttpHandler !== null)
                && self::$routeMetadata === []) {
                $routes[] = [
                    'method' => '*',
                    'path' => '*',
                    'kind' => RouteKind::Raw->value,
                ];
            }
            if (isset(self::$serverHandlers['connection'])) {
                $routes[] = [
                    'method' => 'WS',
                    'path' => '/ws',
                    'kind' => RouteKind::WebSocket->value,
                ];
            }
            return json_encode($routes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        }

        /**
         * The native server passes $headers, $context and $server as arrays
         * built by the extension (no JSON); embedders may pass JSON strings.
         *
         * @param string|array<string, list<string>> $headers
         * @param string|array<string, mixed> $context
         * @param array<string, scalar|null>|null $server prebuilt $_SERVER (native dispatch)
         */
        public static function beginHttpDispatch(
            string $method,
            #[\SensitiveParameter] string $target,
            #[\SensitiveParameter] string|array $headers,
            #[\SensitiveParameter] string $body,
            #[\SensitiveParameter] string|array $context = '{}',
            string $requestId = '',
            #[\SensitiveParameter] ?array $server = null,
        ): string {
            // Protocol errors answer 500 instead of throwing: an exception
            // escaping to the C boundary has no PHP frame to land in, turns
            // into a fatal error and recycles the whole worker (audit A1).
            if ($requestId === '') {
                return self::internalDispatchError(
                    new \InvalidArgumentException('HTTP dispatch request IDs cannot be empty.'),
                );
            }
            if (isset(self::$httpDispatches[$requestId])) {
                return self::internalDispatchError(
                    new \LogicException("HTTP dispatch {$requestId} already exists."),
                );
            }

            /** @var \Fiber<\Throwable, mixed, string, \Pam\Async\Suspension|null> $fiber */
            $fiber = new \Fiber(static function () use (
                $method,
                $target,
                $headers,
                $body,
                $context,
                $requestId,
                $server,
            ): string {
                $currentFiber = \Fiber::getCurrent();
                if ($currentFiber === null) {
                    throw new \LogicException('The HTTP dispatcher must execute inside a Fiber.');
                }
                \Pam\Async\FiberContext::setMany([
                    'pam.request_id' => $requestId,
                    'pam.native_root_fiber_id' => spl_object_id($currentFiber),
                ]);
                return self::executeHttp($method, $target, $headers, $body, $context, $server, $requestId);
            });
            $dispatch = new PendingHttpDispatch($requestId, $fiber);
            // The native server reads binary suspensions; embedders get JSON.
            $dispatch->native = $server !== null;
            self::$httpDispatches[$requestId] = $dispatch;

            return self::advanceHttpDispatch($dispatch);
        }

        public static function resumeHttpDispatch(string $requestId, string $resultJson = 'null'): string
        {
            $dispatch = self::$httpDispatches[$requestId] ?? null;
            if ($dispatch === null) {
                return self::internalDispatchError(
                    new \OutOfBoundsException("HTTP dispatch {$requestId} does not exist."),
                );
            }
            if (!$dispatch->fiber->isSuspended()) {
                return self::internalDispatchError(
                    new \LogicException("HTTP dispatch {$requestId} is not suspended."),
                );
            }

            \Pam\Diagnostics\Channel::publish(
                \Pam\Diagnostics\EventKind::FiberResume,
                ['requestId' => $requestId],
            );
            try {
                $result = match ($resultJson) {
                    // The answers to a stream wait, the most frequent resume.
                    '{"timedOut":false}' => ['timedOut' => false],
                    '{"timedOut":true}' => ['timedOut' => true],
                    default => json_decode($resultJson, true, 64, JSON_THROW_ON_ERROR),
                };
            } catch (\JsonException $error) {
                // Hand the protocol error to the suspended request instead of
                // throwing past the C boundary.
                return self::advanceHttpDispatch($dispatch, $error);
            }
            return self::advanceHttpDispatch($dispatch, resumeValue: $result);
        }

        /**
         * The functions a request registered with register_shutdown_function(),
         * run when it ends, in order (ADR 0050). Its response is sent: what they
         * print is dropped, and a function that throws is logged, as an
         * unhandled request exception, and does not stop the next one.
         *
         * @param list<array{callable, list<mixed>}> $functions
         */
        public static function runShutdownFunctions(string $requestId, array $functions): void
        {
            $level = ob_get_level();
            ob_start();
            try {
                foreach ($functions as [$function, $arguments]) {
                    try {
                        $function(...$arguments);
                    } catch (\Throwable $error) {
                        \Pam\Observability\Telemetry::log('error', 'Unhandled shutdown function exception', [
                            'requestId' => $requestId,
                            'exception' => $error::class,
                            'message' => $error->getMessage(),
                            'file' => $error->getFile(),
                            'line' => $error->getLine(),
                        ]);
                        self::retireWorkerAfter($error);
                    }
                }
            } finally {
                while (ob_get_level() > $level) {
                    ob_end_clean();
                }
            }
        }

        public static function cancelHttpDispatch(string $requestId): void
        {
            $dispatch = self::$httpDispatches[$requestId] ?? null;
            if ($dispatch === null) {
                return;
            }

            if ($dispatch->fiber->isSuspended()) {
                // The server forgets the request after this call, so nothing would resume a
                // Fiber that suspends again while it unwinds (I/O in a finally, a catch or a
                // destructor: a lock release, a session write, a rollback). Cancel those
                // waits too, so cleanup fails fast and the Fiber ends here.
                for ($attempt = 0; $attempt < self::CANCEL_ATTEMPTS; $attempt++) {
                    self::advanceHttpDispatch(
                        $dispatch,
                        new HttpRequestCancelled("HTTP dispatch {$requestId} was cancelled."),
                    );
                    if ($dispatch->fiber->isTerminated()) {
                        return;
                    }
                }
                // Code that keeps catching the cancellation and waiting: forget the request.
                [$file, $line] = self::applicationWaitSite($dispatch->fiber);
                \Pam\Observability\Telemetry::log('warning', 'HTTP request dropped: it caught every cancellation and waited again', [
                    'requestId' => $requestId,
                    'cancellations' => self::CANCEL_ATTEMPTS,
                    'file' => $file,
                    'line' => $line,
                ]);
            }
            $suspended = $dispatch->fiber->isSuspended();

            unset(self::$httpDispatches[$requestId]);
            if ($dispatch->outputParked) {
                pam_native_output_drop($requestId);
            }
            if ($dispatch->headerCallbackParked) {
                // Freed by the reset of clearHttpEnvironment() below.
                pam_native_header_callback_unpark($requestId);
            }
            \Pam\Async\Scheduler::reset($requestId);
            self::clearHttpEnvironment();
            unset($dispatch);
            if ($suspended) {
                self::releaseDroppedFibers();
            }
            self::collectRequestMemory();
        }

        /**
         * Where a suspended request waits, in the application's code: the first
         * frame outside PAM's runtime (the call to delay(), read(), ...).
         *
         * @param \Fiber<\Throwable, mixed, string, \Pam\Async\Suspension|null> $fiber
         * @return array{string, int}
         */
        private static function applicationWaitSite(\Fiber $fiber): array
        {
            $fiber = new \ReflectionFiber($fiber);
            $runtime = __DIR__ . DIRECTORY_SEPARATOR;
            foreach ($fiber->getTrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
                $file = $frame['file'] ?? '';
                if ($file !== '' && !str_starts_with($file, $runtime)) {
                    return [$file, $frame['line'] ?? 0];
                }
            }
            return [$fiber->getExecutingFile() ?? '', $fiber->getExecutingLine() ?? 0];
        }

        /**
         * Frees the Fiber of a request dropped while suspended. A suspended Fiber
         * whose own stack refers to it (Fiber::getCurrent() in a local variable,
         * as delay() and the dispatcher keep) is a reference cycle: nothing frees
         * it, its stack included, until the next cycle collection, up to
         * gcCollectCyclesEvery requests later, and that collection may run in the
         * middle of another request. Collecting here force-closes it now, between
         * requests: its finally blocks run, and a suspension there throws instead
         * of waiting. What they print is discarded and what they throw is logged.
         */
        private static function releaseDroppedFibers(): void
        {
            $level = ob_get_level();
            ob_start();
            try {
                // The Fiber's unwinding, or a destructor the collection runs, can throw.
                gc_collect_cycles();
            } catch (\Throwable $error) { // @phpstan-ignore catch.neverThrown
                \Pam\Observability\Telemetry::log('error', 'Unhandled exception while closing a dropped HTTP request', [
                    'exception' => $error::class,
                    'message' => $error->getMessage(),
                    'file' => $error->getFile(),
                    'line' => $error->getLine(),
                ]);
            } finally {
                while (ob_get_level() > $level) {
                    ob_end_clean();
                }
            }
        }

        /**
         * @param string|array<string, list<string>> $headers
         * @param string|array<string, mixed> $context
         * @param array<string, scalar|null>|null $server
         */
        private static function executeHttp(
            string $method,
            #[\SensitiveParameter] string $target,
            #[\SensitiveParameter] string|array $headers,
            #[\SensitiveParameter] string $body,
            #[\SensitiveParameter] string|array $context,
            #[\SensitiveParameter] ?array $server = null,
            string $requestId = '',
        ): string {
            $request = null;
            $method = strtoupper($method);
            $response = new Response();
            $temporaryUploads = [];
            $outputLevel = ob_get_level();
            $responseCompleted = false;

            try {
                if ($server !== null && is_array($headers) && is_array($context)) {
                    // Native dispatch: the extension already parsed the target,
                    // lowercased the headers and built $_SERVER.
                    $path = is_string($context['path'] ?? null) ? $context['path'] : '/';
                    $queryString = is_string($server['QUERY_STRING'] ?? null) ? $server['QUERY_STRING'] : '';
                    $multipart = isset($context['multipartJson']) && is_string($context['multipartJson'])
                        ? json_decode($context['multipartJson'], true, 31, JSON_THROW_ON_ERROR)
                        : null;
                } else {
                    [$path, $queryString] = self::splitTarget($target);
                    $headers = self::normalizeHeaders(
                        is_array($headers) ? $headers : self::decodeObject($headers, 512),
                    );
                    $context = is_array($context) ? $context : self::decodeObject($context, 32);
                    $multipart = $context['multipart'] ?? null;
                    $server = null;
                }
                $query = $queryString === '' ? [] : self::parseQuery($queryString);
                if (!is_array($multipart) && !isset($headers['cookie']) && !isset($headers['content-type'])) {
                    // Nothing to parse: what requestData() returns for such a request.
                    $cookies = $files = $psrUploads = [];
                    $parsedBody = null;
                } else {
                    [$cookies, $parsedBody, $files, $psrUploads, $temporaryUploads] = self::requestData(
                        $headers,
                        $body,
                        is_array($multipart) ? $multipart : null,
                    );
                }
                self::populateSuperglobals(
                    $method,
                    $target,
                    $query,
                    $headers,
                    $cookies,
                    $parsedBody,
                    $files,
                    $context,
                    $server,
                    $queryString,
                );
                $leakSampleRate = (self::$requestConfig ?? self::requestConfig())[0];
                $sampleLeaks = $leakSampleRate > 0
                    && count(self::$httpDispatches) === 1
                    && (self::$completedDispatches + 1) % $leakSampleRate === 0;
                $profileRequestId = isset($context['requestId']) && is_string($context['requestId'])
                    ? $context['requestId']
                    : null;
                if ($profileRequestId === null) {
                    $fiberRequestId = \Pam\Async\FiberContext::get('pam.request_id', '');
                    $profileRequestId = is_string($fiberRequestId) ? $fiberRequestId : '';
                }
                $requestScope = \Pam\Runtime\RequestScope::open($profileRequestId, $sampleLeaks);
                \Pam\Diagnostics\Profiler::begin($profileRequestId);
                if (\Pam\Diagnostics\Channel::enabled()) {
                    \Pam\Diagnostics\Channel::publish(
                        \Pam\Diagnostics\EventKind::RequestStart,
                        ['method' => $method, 'target' => $target],
                    );
                }
                if ($cookies !== []) {
                    $incomingSessionId = $cookies[session_name()] ?? null;
                    if (is_string($incomingSessionId) && session_status() === PHP_SESSION_NONE) {
                        session_id($incomingSessionId);
                    }
                }
                $request = self::$nativeHttpHandler === null
                    ? new Request($method, $path, $query, $headers, $body)
                    : null;
                $handler = self::$routes[$method][$path] ?? null;

                if (self::$psrHandler !== null) {
                    $psrResponse = self::dispatchPsr(
                        $method,
                        $target,
                        $headers,
                        $body,
                        $query,
                        $cookies,
                        $parsedBody,
                        $psrUploads,
                    );
                    $serialized = self::encodeHttpResponse(
                        self::validatePsrResponse(self::mergeNativePsrHeaders(self::exportPsrResponse($psrResponse))),
                    );
                } elseif (self::$nativeHttpHandler !== null) {
                    if ($server !== null && isset(self::$httpDispatches[$requestId])) {
                        self::$httpDispatches[$requestId]->response = $response;
                    }
                    $result = (self::$nativeHttpHandler)($response);
                    if ($result instanceof Response) {
                        $response = $result;
                    } elseif ($result !== null && $response->isEmpty()) {
                        $response->send($result);
                    }
                } elseif (self::$httpHandler !== null) {
                    $result = (self::$httpHandler)($request, $response);
                    if ($result instanceof Response) {
                        $response = $result;
                    } elseif ($result !== null && $response->isEmpty()) {
                        $response->send($result);
                    }
                } elseif ($handler === null) {
                    $response->json(['error' => 'Route not found'], 404);
                } else {
                    $result = $handler($request, $response);
                    if ($result instanceof Response) {
                        $response = $result;
                    } elseif ($result !== null && $response->isEmpty()) {
                        $response->send($result);
                    }
                }

                if (!isset($serialized)) {
                    if (self::responseSent()) {
                        // fastcgi_finish_request() sent the response, and the
                        // server drops what the handler returns.
                        $serialized = self::encodeHttpResponse(['status' => 200, 'headers' => [], 'body' => '']);
                    } else {
                        self::mergeNativeHeaders($response);
                        $serialized = self::encodeHttpResponse($response->export());
                    }
                }
                $responseCompleted = true;
            } catch (\Pam\Http\RequestTimedOut $error) {
                $serialized = self::timedOutResponse($error);
            } catch (HttpRequestCancelled $error) {
                $serialized = self::encodeHttpResponse([
                    'status' => 499,
                    'headers' => ['content-type' => ['application/json; charset=utf-8']],
                    'body' => json_encode(
                        ['error' => 'Request Cancelled', 'message' => $error->getMessage()],
                        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
                    ),
                    'chunks' => [],
                ]);
            } catch (\Throwable $error) {
                \Pam\Observability\Telemetry::log('error', 'Unhandled request exception', [
                    'exception' => $error::class,
                    'message' => $error->getMessage(),
                    'file' => $error->getFile(),
                    'line' => $error->getLine(),
                ]);
                self::retireWorkerAfter($error);
                $exposeErrors = (bool) (self::$server['exposeErrors'] ?? false);
                $serialized = self::encodeHttpResponse([
                    'status' => 500,
                    'headers' => ['content-type' => ['application/json; charset=utf-8']],
                    'body' => json_encode(
                        [
                            'error' => 'Internal Server Error',
                            'message' => $exposeErrors
                                ? $error->getMessage()
                                : 'The request failed. Use the request ID to inspect server logs.',
                        ],
                        // The message often copies the request: bytes that are
                        // not UTF-8 become U+FFFD instead of a JsonException.
                        JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE,
                    ),
                    'chunks' => [],
                ]);
            } finally {
                if (\Pam\Diagnostics\Channel::enabled()) {
                    \Pam\Diagnostics\Channel::publish(
                        \Pam\Diagnostics\EventKind::Cleanup,
                        ['requestId' => $profileRequestId ?? null],
                    );
                }
                if (isset($requestScope)) {
                    $requestScope->end((self::$requestConfig ?? self::requestConfig())[1]);
                }
                // Buffers the application left open belong to a completed
                // response: like FPM at the end of a request, they are
                // flushed through their handlers into the body. A failed
                // request has its own body, so its output is dropped.
                while (ob_get_level() > $outputLevel) {
                    if (!($responseCompleted ? ob_end_flush() : ob_end_clean())) {
                        break;
                    }
                }
                self::unmarkNativeHeadersSent();
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_write_close();
                }
                session_id('');
                self::replaceSid('');
                // The native dispatch boundary resets the SAPI header bag and
                // response code immediately before every logical request.
                $_GET = $_POST = $_COOKIE = $_FILES = $_REQUEST = $_SERVER = [];
                // Undefined, as PHP leaves it until session_start(): code
                // that tests isset($_SESSION) (CodeIgniter 4 stores the
                // previous URL in the session then) must not see a session
                // in every request after the first one. Emptied first, so
                // a reference to it kept across requests (&$_SESSION) does
                // not keep this client's session data.
                $_SESSION = [];
                unset($GLOBALS['_SESSION']);
                $_ENV = self::$workerEnv ?? $_ENV;
                \Pam\Observability\Telemetry::endRequestBeforeContextClear();
                if (isset($profileRequestId)) {
                    \Pam\Diagnostics\Profiler::finish($profileRequestId);
                }
                if (\Pam\Diagnostics\Channel::enabled()) {
                    \Pam\Diagnostics\Channel::publish(
                        \Pam\Diagnostics\EventKind::RequestEnd,
                        ['requestId' => $profileRequestId ?? null],
                    );
                }
                \Pam\Async\Scheduler::reset();
                \Pam\Async\FiberContext::clear();
                foreach ($temporaryUploads as $temporaryUpload) {
                    @unlink($temporaryUpload);
                }
                unset($request, $response, $handler, $result, $psrResponse, $requestScope);
            }

            if (
                !$responseCompleted
                && $server !== null
                && (self::$httpDispatches[$requestId] ?? null)?->responseState === NativeResponseState::Streaming
            ) {
                // The status and part of the body are out: an error body would
                // join them and end as a success. Like PHP-FPM and FrankenPHP,
                // the response is cut instead, and the error stays in the log.
                return self::RESPONSE_ABORTED;
            }
            return $serialized;
        }

        private static function flushHandler(string $requestId): \Closure
        {
            return static function (string $output) use ($requestId): void {
                self::flushNativeOutput($requestId, $output);
            };
        }

        /**
         * flush() in a native handler, with what reached the SAPI and the
         * capture buffer since the previous one: as under PHP-FPM, the
         * response starts there, its headers (header(), setcookie(),
         * http_response_code()) leave with this first chunk, and each later
         * flush() sends another, waiting for the client when it is slow. The
         * application's own output buffers keep their content, as flush()
         * leaves them under PHP-FPM too.
         */
        private static function flushNativeOutput(string $requestId, string $output): void
        {
            $dispatch = self::$httpDispatches[$requestId] ?? null;
            if ($dispatch === null) {
                return;
            }
            // Output of earlier steps (before a wait) comes first.
            $output = $dispatch->output . $output;
            $dispatch->output = '';
            if ($output === '') {
                return;
            }
            $response = $dispatch->response;
            if ($response === null || !\Pam\Async\NativeOperation::available()) {
                // A flush() outside the request's own Fiber (a child Fiber, an
                // event loop callback) cannot wait for the client: the output
                // waits for the next flush() or the end of the request.
                $dispatch->output = $output;
                return;
            }
            if (
                $dispatch->responseState === NativeResponseState::Pending
                && !isset($response->export()['headers']['content-type'])
                && !self::nativeContentTypeSet()
            ) {
                // The default of a buffered response's printed body (mergeCapturedOutput()).
                $response->header('content-type', 'text/plain; charset=utf-8');
            }
            $response->writeChunk($output);
        }

        /**
         * PAM_OUTPUT_STREAM_BYTES: how much output a native handler step holds
         * before it starts a chunked response by itself (1 MiB; 0 turns it off).
         */
        private static function outputStreamBytes(): int
        {
            $value = getenv('PAM_OUTPUT_STREAM_BYTES');
            if ($value === false || $value === '') {
                return 1_048_576;
            }
            return ctype_digit($value) ? (int) $value : 1_048_576;
        }

        private static function nativeContentTypeSet(): bool
        {
            foreach (headers_list() as $header) {
                if (strncasecmp($header, 'content-type:', 13) === 0) {
                    return true;
                }
            }
            return false;
        }

        /**
         * @internal The output handler of a dispatch step's capture buffer:
         * PHP's default handler, under a name the runtime can find in the
         * output stack after the application closed buffers.
         */
        public static function captureOutput(string $buffer): string
        {
            return $buffer;
        }

        /**
         * @internal fastcgi_finish_request() for the native handler: what the
         * request wrote (every output buffer flushed through its handler, as
         * FPM does), its header() and http_response_code() go to the client
         * now, and the handler runs on with the worker's slot. Output after
         * this is dropped. False outside a native handler's request, after a
         * first call, inside Response::streamOutput(), and when the response
         * cannot be encoded (it then goes out when the handler returns).
         */
        public static function finishResponse(): bool
        {
            $dispatch = self::currentHttpDispatch();
            if (
                $dispatch === null
                || !$dispatch->native
                || $dispatch->response === null
                || $dispatch->responseState === NativeResponseState::Finished
                || Response::isStreamingOutput()
                || !\Pam\Async\NativeOperation::available()
            ) {
                return false;
            }
            $level = $dispatch->captureLevel;
            $captureOpen = (ob_list_handlers()[$level] ?? null) === self::CAPTURE_HANDLER;
            $requestLevel = $captureOpen ? $level + 1 : $level;
            while (ob_get_level() > $requestLevel) {
                if (!ob_end_flush()) {
                    break;
                }
            }
            $output = $dispatch->output;
            if (self::$nativeOutput) {
                // What reached the SAPI was written before what is still buffered.
                $output .= pam_native_sapi_capture(false);
                pam_native_sapi_capture(true);
            }
            if ($captureOpen && ob_get_level() > $level) {
                $output .= (string) ob_get_contents();
                ob_clean();
            }
            $response = clone $dispatch->response;
            try {
                self::mergeNativeHeaders($response);
                $encoded = self::encodeHttpResponse(self::withCapturedOutput($response->export(), $output));
            } catch (\UnexpectedValueException | \InvalidArgumentException) {
                // The handler's return answers with the same error.
                $dispatch->output = $output;
                return false;
            }
            $dispatch->output = '';
            $dispatch->responseState = NativeResponseState::Finished;
            self::$nativeResponseEnd ??= function_exists('pam_native_response_end');
            if (self::$nativeResponseEnd && pam_native_response_end($dispatch->requestId, $encoded)) {
                // Sent during this call: the handler goes on in the same step,
                // without a suspension and a second dispatch step.
                return true;
            }
            \Pam\Async\NativeOperation::execute(
                \Pam\Async\OperationKind::ResponseEnd,
                ['encoded' => $encoded],
                86_400.0,
            );
            return true;
        }

        /** @internal Whether fastcgi_finish_request() already sent this request's response. */
        public static function responseSent(): bool
        {
            return self::currentHttpDispatch()?->responseState === NativeResponseState::Finished;
        }

        private static function currentHttpDispatch(): ?PendingHttpDispatch
        {
            if (self::$httpDispatches === []) {
                return null;
            }
            $requestId = \Pam\Async\FiberContext::get('pam.request_id');
            return is_string($requestId) ? self::$httpDispatches[$requestId] ?? null : null;
        }

        private static function advanceHttpDispatch(
            PendingHttpDispatch $dispatch,
            ?\Throwable $interruption = null,
            mixed $resumeValue = null,
        ): string {
            if ($dispatch->globals !== []) {
                self::restoreHttpEnvironment($dispatch);
            }

            // Each step runs inside a capture buffer. Natively, output that
            // passes below it (an application that ends every buffer, as
            // Symfony's and Leaf's Response::send() do) is captured from the
            // SAPI too, and the request's own buffers, parked while it was
            // suspended, go back on top.
            self::$nativeOutput ??= function_exists('pam_native_output_park');
            $outputLevel = $dispatch->outputBufferBaseLevel ?? ob_get_level();
            $dispatch->captureLevel = $outputLevel;
            // A native handler's flush() sends what it printed as a response chunk.
            $flushing = self::$nativeOutput
                && $dispatch->native
                && self::$nativeHttpHandler !== null
                && (self::$nativeFlush ??= function_exists('pam_native_flush_handler'));
            // So does a large body without flush() (readfile(), a file response),
            // once this many bytes wait: it leaves in chunks instead of growing in
            // the worker's memory. Up to that size the capture buffer
            // holds the output, as PHP-FPM's output_buffering does.
            $streamBytes = $flushing ? (self::$outputStreamBytes ??= self::outputStreamBytes()) : 0;
            if ($dispatch->outputBufferBaseLevel === null) {
                ob_start(self::$captureHandler ??= PHP_VERSION_ID >= 80500
                    ? self::captureOutput(...)
                    : self::CAPTURE_HANDLER, $streamBytes);
                if ($dispatch->outputParked) {
                    pam_native_output_unpark($dispatch->requestId);
                    $dispatch->outputParked = false;
                }
            }
            if (self::$nativeOutput) {
                pam_native_sapi_capture(true);
                if ($flushing) {
                    pam_native_flush_handler(
                        $dispatch->flushHandler ??= self::flushHandler($dispatch->requestId),
                        $outputLevel,
                        $streamBytes,
                    );
                }
            }
            $suspension = null;
            try {
                $suspension = match (true) {
                    $interruption !== null => $dispatch->fiber->throw($interruption),
                    !$dispatch->fiber->isStarted() => $dispatch->fiber->start(),
                    default => $dispatch->fiber->resume($resumeValue),
                };
                if (
                    $dispatch->fiber->isSuspended()
                    && $suspension === null
                    && class_exists(\Revolt\EventLoop::class)
                ) {
                    \Revolt\EventLoop::run();
                }
            } catch (\Throwable $error) {
                $serialized = self::internalDispatchError($error);
                self::retireWorkerAfter($error);
            } finally {
                if ($flushing) {
                    pam_native_flush_handler(null, 0);
                }
                $preserveOutputBuffers = $dispatch->fiber->isSuspended()
                    && (
                        \Pam\Http\Response::isStreamingOutput()
                        || (
                            class_exists(\Pam\Laravel\ResponseFactory::class, false)
                            && \Pam\Laravel\ResponseFactory::isStreaming()
                        )
                    );
                if ($preserveOutputBuffers) {
                    $dispatch->outputBufferBaseLevel ??= $outputLevel;
                    if (self::$nativeOutput) {
                        $dispatch->output .= pam_native_sapi_capture(false);
                    }
                } else {
                    // The capture buffer is gone if the application ended it.
                    $captureOpen = (ob_list_handlers()[$outputLevel] ?? null) === self::CAPTURE_HANDLER;
                    $requestLevel = $captureOpen ? $outputLevel + 1 : $outputLevel;
                    if (
                        self::$nativeOutput
                        && $dispatch->fiber->isSuspended()
                        && ob_get_level() > $requestLevel
                    ) {
                        $dispatch->outputParked = pam_native_output_park($dispatch->requestId, $requestLevel) > 0;
                    }
                    while (ob_get_level() > $requestLevel) {
                        $nestedOutput = ob_get_clean();
                        if ($nestedOutput !== '') {
                            echo $nestedOutput;
                        }
                    }
                    $capturedOutput = $captureOpen && ob_get_level() > $outputLevel ? ob_get_clean() : '';
                    // What reached the SAPI was written before what is still buffered.
                    if (self::$nativeOutput) {
                        $dispatch->output .= pam_native_sapi_capture(false);
                    }
                    if ($capturedOutput !== '') {
                        $dispatch->output .= $capturedOutput;
                    }
                    $dispatch->outputBufferBaseLevel = null;
                }
                if ($dispatch->responseState === NativeResponseState::Finished) {
                    // Like FPM after fastcgi_finish_request(): nobody reads it.
                    $dispatch->output = '';
                }
            }

            if ($dispatch->fiber->isSuspended()) {
                if (!$suspension instanceof \Pam\Async\Suspension) {
                    return self::advanceHttpDispatch(
                        $dispatch,
                        new \LogicException(
                            'Only Pam async operations may suspend an HTTP request Fiber.',
                        ),
                    );
                }
                self::captureHttpEnvironment($dispatch);
                \Pam\Diagnostics\Channel::publish(
                    \Pam\Diagnostics\EventKind::FiberSuspend,
                    [
                        'requestId' => $dispatch->requestId,
                        'operationKind' => $suspension->kind->value,
                    ],
                );

                if ($dispatch->native && $suspension->kind === \Pam\Async\OperationKind::ResponseEnd) {
                    // fastcgi_finish_request(): the response, encoded as a completed one.
                    $encoded = $suspension->payload['encoded'] ?? '';
                    return "\x89PAM\x03" . (is_string($encoded) ? $encoded : '');
                }
                if ($dispatch->native && $suspension->socket >= 0) {
                    // One socket wait: kind byte (1 read, 2 write), descriptor, timeout.
                    return "\x89PAM\x02" . pack(
                        'CVP',
                        $suspension->socketWrite ? 2 : 1,
                        $suspension->socket,
                        is_finite($suspension->resumeAt)
                            ? Duration::micros($suspension->resumeAt - microtime(true))
                            : PHP_INT_MAX,
                    );
                }
                return json_encode([
                    'state' => HttpDispatchState::Suspended->value,
                    'operation' => $suspension->export(),
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            }

            if (!isset($serialized)) {
                $return = $dispatch->fiber->getReturn();
                $serialized = $return === self::RESPONSE_ABORTED
                    ? null
                    : self::mergeCapturedOutput($return, $dispatch->output);
            }

            unset(self::$httpDispatches[$dispatch->requestId]);
            self::clearHttpEnvironment();
            self::collectRequestMemory();

            return $serialized === null ? self::RESPONSE_ABORTED : "\x89PAM\x01".$serialized;
        }

        private static function captureHttpEnvironment(PendingHttpDispatch $dispatch): void
        {
            $dispatch->resumeSession = session_status() === PHP_SESSION_ACTIVE;
            $sessionId = session_id();
            $dispatch->sessionId = is_string($sessionId) ? $sessionId : '';
            if ($dispatch->resumeSession) {
                session_write_close();
            }
            $dispatch->sid = self::replaceSid('');
            $dispatch->globals = [
                '_GET' => $_GET,
                '_POST' => $_POST,
                '_COOKIE' => $_COOKIE,
                '_FILES' => $_FILES,
                '_REQUEST' => $_REQUEST,
                '_SERVER' => $_SERVER,
                '_ENV' => $_ENV,
            ];
            if (array_key_exists('_SESSION', $GLOBALS)) {
                $dispatch->globals['_SESSION'] = $GLOBALS['_SESSION'];
            }
            $dispatch->nativeHeaders = headers_list();
            $statusCode = http_response_code();
            $dispatch->statusCode = is_int($statusCode) ? $statusCode : 200;
            $dispatch->headersSent = headers_sent();
            // Its header callback too, or a request that runs meanwhile would call it.
            self::$nativeHeaderCallback ??= function_exists('pam_native_send_header_callback');
            if (self::$nativeHeaderCallback) {
                $dispatch->headerCallbackParked = pam_native_header_callback_park($dispatch->requestId);
            }
            self::clearHttpEnvironment();
        }

        private static function restoreHttpEnvironment(PendingHttpDispatch $dispatch): void
        {
            $_GET = is_array($dispatch->globals['_GET'] ?? null) ? $dispatch->globals['_GET'] : [];
            $_POST = is_array($dispatch->globals['_POST'] ?? null) ? $dispatch->globals['_POST'] : [];
            $_COOKIE = is_array($dispatch->globals['_COOKIE'] ?? null) ? $dispatch->globals['_COOKIE'] : [];
            $_FILES = is_array($dispatch->globals['_FILES'] ?? null) ? $dispatch->globals['_FILES'] : [];
            $_REQUEST = is_array($dispatch->globals['_REQUEST'] ?? null) ? $dispatch->globals['_REQUEST'] : [];
            $_SERVER = is_array($dispatch->globals['_SERVER'] ?? null) ? $dispatch->globals['_SERVER'] : [];
            if (array_key_exists('_SESSION', $dispatch->globals)) {
                $_SESSION = $dispatch->globals['_SESSION'];
            } else {
                unset($GLOBALS['_SESSION']);
            }
            $_ENV = is_array($dispatch->globals['_ENV'] ?? null) ? $dispatch->globals['_ENV'] : (self::$workerEnv ?? []);

            self::resetNativeResponse();
            foreach ($dispatch->nativeHeaders as $header) {
                header($header, false);
            }
            http_response_code($dispatch->statusCode);
            // Its own callback back; none if it had none when it suspended, since the
            // worker's one, which the reset put back, already ran for it.
            if (self::$nativeHeaderCallback === true) {
                pam_native_header_callback_unpark($dispatch->requestId);
                $dispatch->headerCallbackParked = false;
            }

            if ($dispatch->sessionId !== '') {
                session_id($dispatch->sessionId);
            }
            self::replaceSid($dispatch->sid);
            if ($dispatch->resumeSession && session_status() === PHP_SESSION_NONE) {
                session_start();
            }
            // Last: session_start() refuses to run once the headers are sent.
            if ($dispatch->headersSent) {
                self::markNativeHeadersSent();
            }
        }

        /**
         * `php-pam-<pid namespace>-<pid>-`, the prefix of the transport's
         * streamed uploads: files a worker could not delete at the end of the
         * request (it exited on a wedged request or crashed) are deleted by
         * the next worker or by the cluster master.
         */
        private static function temporaryUploadPrefix(): string
        {
            static $prefix = null;
            static $pid = null;
            // A worker forked from a booted zygote must not reuse the
            // zygote's PID in its prefix.
            if ($prefix === null || $pid !== getmypid()) {
                $pid = getmypid();
                $namespace = @readlink('/proc/self/ns/pid');
                $namespace = is_string($namespace) ? preg_replace('/\D+/', '', $namespace) : '';
                $prefix = 'php-pam-' . ($namespace === '' || $namespace === null ? '0' : $namespace)
                    . '-' . getmypid() . '-';
            }
            return $prefix;
        }

        /**
         * Resets the SAPI header bag, the raw `HTTP/` status line and the
         * response code. header_remove() keeps a status line sent with
         * header('HTTP/1.1 ...') (Symfony's Response::send() does), and on
         * PHP 8.5 http_response_code() then warns, which an application error
         * handler turns into a failed request.
         */
        private static function resetNativeResponse(int $statusCode = 200): void
        {
            self::$nativeReset ??= function_exists('pam_native_reset_response');
            if (self::$nativeReset) {
                pam_native_reset_response($statusCode);
                return;
            }
            header_remove();
            @http_response_code($statusCode);
        }

        private static function clearHttpEnvironment(): void
        {
            self::unmarkNativeHeadersSent();
            $sessionStatus = session_status();
            if ($sessionStatus === PHP_SESSION_ACTIVE) {
                session_write_close();
                $sessionStatus = session_status();
            }
            if ($sessionStatus === PHP_SESSION_NONE && session_id() !== '') {
                session_id('');
            }
            self::replaceSid('');
            $_GET = $_POST = $_COOKIE = $_FILES = $_REQUEST = $_SERVER = $_SESSION = [];
            unset($GLOBALS['_SESSION']);
            $_ENV = self::$workerEnv ?? $_ENV;
            self::resetNativeResponse();
        }

        /**
         * Replaces the value of ext/session's SID constant and returns the
         * previous one. The session extension defines SID on the first
         * session_start() and keeps it until the end of the PHP request,
         * which, in a worker, spans many logical requests: without this, a
         * request that prints SID without starting a session shows the
         * previous client's session ID (session.use_only_cookies=0). Only
         * the native SAPI can change a constant; elsewhere every logical
         * request is its own PHP request.
         */
        private static function replaceSid(string $value): string
        {
            self::$nativeSid ??= function_exists('pam_native_set_sid');
            return self::$nativeSid ? pam_native_set_sid($value) : '';
        }

        /**
         * parse_str(), without adding the variable names to the request's
         * interned strings under the native SAPI. Without OPcache that table
         * is only freed at the end of the PHP request, which a worker never
         * reaches, so every unique query or form key stayed in memory.
         *
         * @return array<array-key, mixed>
         */
        private static function parseUrlEncoded(#[\SensitiveParameter] string $input): array
        {
            self::$nativeParseStr ??= function_exists('pam_native_parse_str');
            if (self::$nativeParseStr) {
                return pam_native_parse_str($input);
            }
            $parsed = [];
            parse_str($input, $parsed);
            return $parsed;
        }

        private static function mergeCapturedOutput(string $serialized, string $output): string
        {
            if ($output === '') {
                return $serialized;
            }
            $response = self::decodeHttpResponse($serialized);
            if ($response['body'] !== '' || $response['chunks'] !== []) {
                return $serialized;
            }
            return self::encodeHttpResponse(self::withCapturedOutput($response, $output));
        }

        /**
         * What the handler printed is the body of a response that has none,
         * as plain text unless a content type was set.
         *
         * @param array{status:int,headers:array<string,list<string>>,body:string,chunks?:list<string>} $response
         * @return array{status:int,headers:array<string,list<string>>,body:string,chunks?:list<string>}
         */
        private static function withCapturedOutput(array $response, string $output): array
        {
            if ($output === '' || $response['body'] !== '' || ($response['chunks'] ?? []) !== []) {
                return $response;
            }
            $response['body'] = $output;
            $response['headers']['content-type'] ??= ['text/plain; charset=utf-8'];
            return $response;
        }

        /** @param array{status:int,headers:array<string,list<string>>,body:string,chunks?:list<string>} $response */
        private static function encodeHttpResponse(array $response): string
        {
            $status = $response['status'];
            $headers = $response['headers'];
            $body = $response['body'];
            $chunks = $response['chunks'] ?? [];
            self::$nativeEncoder ??= function_exists('pam_native_encode_http_response');
            if (self::$nativeEncoder) {
                // Same bytes as below; null when a limit or value needs the
                // PHP path (and its exceptions).
                $encoded = \pam_native_encode_http_response($status, $headers, $body, $chunks);
                if ($encoded !== null) {
                    return $encoded;
                }
            }
            if ($status < 100 || $status > 999 || count($headers) > 65535) {
                throw new \UnexpectedValueException('HTTP response metadata exceeds the native protocol limits.');
            }
            $encoded = pack('nn', $status, count($headers));
            foreach ($headers as $name => $values) {
                $name = (string) $name;
                if (strlen($name) > 65535 || count($values) > 65535) {
                    throw new \UnexpectedValueException('HTTP header exceeds the native protocol limits.');
                }
                $encoded .= pack('n', strlen($name)).$name.pack('n', count($values));
                foreach ($values as $value) {
                    $value = (string) $value;
                    $encoded .= pack('N', strlen($value)).$value;
                }
            }
            $encoded .= pack('N', strlen($body)).$body.pack('N', count($chunks));
            foreach ($chunks as $chunk) {
                $chunk = (string) $chunk;
                $encoded .= pack('N', strlen($chunk)).$chunk;
            }
            return $encoded;
        }

        /** @return array{status:int,headers:array<string,list<string>>,body:string,chunks:list<string>} */
        private static function decodeHttpResponse(string $encoded): array
        {
            $offset = 0;
            $take = static function (int $length) use ($encoded, &$offset): string {
                if ($length < 0 || $offset + $length > strlen($encoded)) {
                    throw new \UnexpectedValueException('Truncated native HTTP response.');
                }
                $value = substr($encoded, $offset, $length);
                $offset += $length;
                return $value;
            };
            $unpackInteger = static function (string $format, string $value): int {
                $unpacked = unpack($format, $value);
                if ($unpacked === false) {
                    throw new \UnexpectedValueException('Invalid native HTTP response integer.');
                }

                return (int) $unpacked['value'];
            };
            $u16 = static fn (): int => $unpackInteger('nvalue', $take(2));
            $u32 = static fn (): int => $unpackInteger('Nvalue', $take(4));
            $status = $u16();
            $headers = [];
            $headerCount = $u16();
            for ($headerIndex = 0; $headerIndex < $headerCount; ++$headerIndex) {
                $name = $take($u16());
                $values = [];
                $valueCount = $u16();
                for ($valueIndex = 0; $valueIndex < $valueCount; ++$valueIndex) {
                    $values[] = $take($u32());
                }
                $headers[$name] = $values;
            }
            $body = $take($u32());
            $chunks = [];
            $chunkCount = $u32();
            for ($chunkIndex = 0; $chunkIndex < $chunkCount; ++$chunkIndex) {
                $chunks[] = $take($u32());
            }
            return compact('status', 'headers', 'body', 'chunks');
        }

        /**
         * The 504 of a request whose code kept the thread past `requestTimeoutMs` and got
         * `Pam\Http\RequestTimedOut` (an HTTP/1 client already has the watchdog's), logged
         * with where the code was when it was stopped.
         */
        private static function timedOutResponse(\Pam\Http\RequestTimedOut $error): string
        {
            \Pam\Observability\Telemetry::log('error', 'Request stopped after its timeout', [
                'exception' => $error::class,
                'message' => $error->getMessage(),
                'file' => $error->getFile(),
                'line' => $error->getLine(),
                'trace' => self::traceWithoutArguments($error),
            ]);
            return self::encodeHttpResponse([
                'status' => 504,
                'headers' => ['content-type' => ['application/json; charset=utf-8']],
                'body' => json_encode(
                    ['error' => 'Gateway Timeout', 'message' => 'request execution exceeded its timeout'],
                    JSON_THROW_ON_ERROR,
                ),
                'chunks' => [],
            ]);
        }

        /**
         * A trace's frames without their arguments: with `zend.exception_ignore_args`
         * off, `getTraceAsString()` carries argument values (a password passed to the
         * code that was stopped) into the log (CWE-532).
         */
        private static function traceWithoutArguments(\Throwable $error): string
        {
            $frames = [];
            foreach ($error->getTrace() as $index => $frame) {
                $where = isset($frame['file']) ? $frame['file'] . '(' . ($frame['line'] ?? 0) . ')' : '[internal function]';
                $call = ($frame['class'] ?? '') . ($frame['type'] ?? '') . $frame['function'];
                $frames[] = "#{$index} {$where}: {$call}()";
            }
            $frames[] = '#' . count($frames) . ' {main}';

            return implode("\n", $frames);
        }

        /**
         * An exception that reached the runtime unhandled left the application
         * where it stopped: a protocol client it keeps across requests (a Redis
         * connection, a socket in a static property) may still hold the rest
         * of a reply, which the next request, of another user, would read as
         * its own. Under `pam start --recycle-worker-on-exception`
         * (PAM_RECYCLE_WORKER_ON_EXCEPTION=1) the worker then runs no more of
         * them: the server cancels the requests it holds, refuses new ones
         * and replaces it. An exception the
         * application turned into a response (its error page) never gets here.
         */
        private static function retireWorkerAfter(\Throwable $error): void
        {
            self::$retireOnException ??= getenv('PAM_WORKER') === '1'
                && getenv('PAM_RECYCLE_WORKER_ON_EXCEPTION') === '1'
                && function_exists('pam_native_retire_worker');
            if (!self::$retireOnException) {
                return;
            }
            self::$retireOnException = false;
            pam_native_retire_worker();
            \Pam\Observability\Telemetry::log('warning', 'Worker is replaced after an unhandled {exception}', [
                'exception' => $error::class,
            ]);
        }

        private static function internalDispatchError(\Throwable $error): string
        {
            \Pam\Observability\Telemetry::log('error', 'HTTP dispatch protocol failure', [
                'exception' => $error::class,
                'message' => $error->getMessage(),
            ]);
            return self::encodeHttpResponse([
                'status' => 500,
                'headers' => ['content-type' => ['application/json; charset=utf-8']],
                'body' => json_encode(
                    ['error' => 'Internal Server Error', 'message' => 'The request dispatch failed.'],
                    JSON_THROW_ON_ERROR,
                ),
                'chunks' => [],
            ]);
        }

        /**
         * @param array<string, mixed> $headers
         * @return array<string, list<string>>
         */
        private static function normalizeHeaders(#[\SensitiveParameter] array $headers): array
        {
            $normalized = [];
            foreach ($headers as $name => $values) {
                $values = is_array($values) ? $values : [$values];
                $normalizedValues = [];
                foreach ($values as $value) {
                    if (!is_scalar($value) && !$value instanceof \Stringable) {
                        throw new \InvalidArgumentException('HTTP header values must be scalar.');
                    }
                    $normalizedValues[] = (string) $value;
                }
                // A numeric name ("123") is a valid token, but PHP made its key an int.
                $normalized[strtolower((string) $name)] = $normalizedValues;
            }
            return $normalized;
        }

        /** @return array<string, mixed> */
        private static function decodeObject(#[\SensitiveParameter] string $json, int $depth): array
        {
            $decoded = json_decode($json, true, max(1, $depth), JSON_THROW_ON_ERROR);
            if (!is_array($decoded)) {
                throw new \InvalidArgumentException('Expected a JSON object.');
            }
            $result = [];
            foreach ($decoded as $key => $value) {
                if (is_string($key)) {
                    $result[$key] = $value;
                }
            }
            return $result;
        }

        /** @return array<string, mixed> */
        private static function parseQuery(#[\SensitiveParameter] string $queryString): array
        {
            $parsed = self::parseUrlEncoded($queryString);
            $result = [];
            foreach ($parsed as $key => $value) {
                if (is_string($key)) {
                    $result[$key] = $value;
                }
            }
            return $result;
        }

        /**
         * @param array<string, list<string>> $headers
         * @param array<array-key, mixed>|null $multipart
         * @return array{
         *   array<string, string>,
         *   array<array-key, mixed>|null,
         *   array<string, array<string, int|string>>,
         *   array<string, \Psr\Http\Message\UploadedFileInterface>,
         *   list<string>
         * }
         */
        private static function requestData(
            #[\SensitiveParameter] array $headers,
            #[\SensitiveParameter] string $body,
            #[\SensitiveParameter] ?array $multipart = null,
        ): array {
            $cookies = [];
            foreach ($headers['cookie'] ?? [] as $line) {
                foreach (explode(';', $line) as $pair) {
                    [$name, $value] = array_pad(explode('=', trim($pair), 2), 2, '');
                    if ($name !== '') {
                        $cookies[rawurldecode($name)] = rawurldecode($value);
                    }
                }
            }

            $parsedBody = null;
            $files = [];
            $uploads = [];
            $temporaryUploads = [];
            $contentType = $headers['content-type'][0] ?? '';
            $normalizedContentType = strtolower($contentType);
            // Only form bodies are parsed, as PHP parses them into $_POST. A JSON body
            // is left to the application (Request::json(), a framework's body parser):
            // decoding it here cost every JSON request a json_decode() it may never use
            // (334 us for 16 KiB), and put fields in $_POST that no other server does.
            if (str_starts_with($normalizedContentType, 'application/x-www-form-urlencoded')) {
                $parsedBody = self::parseUrlEncoded($body);
            } elseif ($multipart !== null) {
                // The transport already streamed the body: files are on disk.
                [$parsedBody, $files, $uploads, $temporaryUploads] = self::streamedMultipart($multipart);
            } elseif (str_starts_with($normalizedContentType, 'multipart/form-data')) {
                [$parsedBody, $files, $uploads, $temporaryUploads] = self::parseMultipart($contentType, $body);
            }

            return [$cookies, $parsedBody, $files, $uploads, $temporaryUploads];
        }

        /** @return array{
         *   array<array-key, mixed>,
         *   array<string, array<string, int|string>>,
         *   array<string, \Psr\Http\Message\UploadedFileInterface>,
         *   list<string>
         * }
         */
        private static function parseMultipart(string $contentType, #[\SensitiveParameter] string $body): array
        {
            if (preg_match('/boundary=(?:"([^"]+)"|([^;]+))/i', $contentType, $matches) !== 1) {
                throw new \InvalidArgumentException('Multipart request is missing its boundary.');
            }
            $boundary = $matches[1] !== '' ? $matches[1] : trim($matches[2]);
            $delimiter = '--' . $boundary;
            $fieldPairs = [];
            $files = [];
            $uploads = [];
            $temporaryUploads = [];
            // The limits the transport applies to a streamed body: PHP stops
            // at max_multipart_body_parts and skips files beyond
            // max_file_uploads (a buffered body is a PUT, a PATCH or HTTP/2).
            $maxParts = self::multipartPartLimit();
            $maxFiles = max(0, (int) ini_get('max_file_uploads'));
            // upload_max_filesize and the MAX_FILE_SIZE field sent before
            // the file (UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE).
            $maxFileBytes = self::uploadLimits()['maxFileBytes'];
            $formMaxBytes = 0;
            $nesting = self::inputNestingLimit();
            $parts = 0;
            $stored = 0;
            $skipping = false;

            // Offsets instead of explode(): a large upload is copied once,
            // in bounded slices, straight into its temporary file.
            $length = strlen($body);
            $position = strpos($body, $delimiter);
            while ($position !== false) {
                $position += strlen($delimiter);
                if ($position + 2 <= $length && substr_compare($body, '--', $position, 2) === 0) {
                    break;
                }
                if ($position + 2 <= $length && substr_compare($body, "\r\n", $position, 2) === 0) {
                    $position += 2;
                } elseif ($position < $length && $body[$position] === "\n") {
                    ++$position;
                }
                $next = strpos($body, "\r\n" . $delimiter, $position);
                $partEnd = $next;
                $nextDelimiter = $next === false ? false : $next + 2;
                if ($next === false) {
                    $nextDelimiter = strpos($body, $delimiter, $position);
                    if ($nextDelimiter === false) {
                        break;
                    }
                    $partEnd = $nextDelimiter;
                }
                if ($maxParts > 0 && ++$parts > $maxParts) {
                    break;
                }
                $headerEnd = strpos($body, "\r\n\r\n", $position);
                if ($headerEnd === false || $headerEnd > $partEnd) {
                    $position = $nextDelimiter;
                    continue;
                }
                $partHeaders = [];
                foreach (explode("\r\n", substr($body, $position, $headerEnd - $position)) as $line) {
                    if (!str_contains($line, ':')) {
                        continue;
                    }
                    [$name, $value] = explode(':', $line, 2);
                    // Like PHP's multipart_buffer_headers(), only the
                    // leading spaces of a value are dropped.
                    $partHeaders[strtolower(trim($name))] = ltrim($value, " \t\n\r\v\f");
                }
                $contentStart = $headerEnd + 4;
                $contentLength = $partEnd - $contentStart;
                $position = $nextDelimiter;

                $disposition = $partHeaders['content-disposition'] ?? '';
                if (preg_match('/(?:^|;)\s*name="([^"]+)"/', $disposition, $nameMatch) !== 1) {
                    continue;
                }
                $name = $nameMatch[1];
                if (preg_match('/(?:^|;)\s*filename="([^"]*)"/', $disposition, $filenameMatch) !== 1) {
                    $value = substr($body, $contentStart, $contentLength);
                    if (strcasecmp($name, 'MAX_FILE_SIZE') === 0) {
                        $formMaxBytes = self::multipartFormMaxBytes($value);
                    }
                    $fieldPairs[] = rawurlencode($name) . '=' . rawurlencode($value);
                    continue;
                }

                if ($skipping || !self::multipartFileNameIsWellFormed($name)) {
                    // PHP's skip_upload flag stays set: every later file
                    // part of the body is skipped too.
                    $skipping = true;
                    continue;
                }
                // A file input left empty uploads nothing: like PHP (and the
                // transport), it is registered with UPLOAD_ERR_NO_FILE and
                // does not count against max_file_uploads.
                $empty = $filenameMatch[1] === '';
                if (!$empty) {
                    if ($stored >= $maxFiles) {
                        continue;
                    }
                    // PHP stores and counts the upload before it registers
                    // the name, so a name it then drops still counts.
                    ++$stored;
                }
                // One level more than the name: its $_FILES property.
                [$base, $path] = self::multipartFieldPath($name, $nesting - 1);
                if ($base === '') {
                    continue;
                }
                if ($path === null) {
                    // Like PHP's php_register_variable_ex(), a field nested
                    // deeper than max_input_nesting_level is dropped with
                    // what the request registered under its base name.
                    unset($files[$base], $uploads[$base]);
                    continue;
                }
                $filename = basename(str_replace('\\', '/', $filenameMatch[1]));
                // As in the transport: upload_max_filesize unless
                // MAX_FILE_SIZE is smaller (PHP checks both as the file
                // grows). A refused file is not written and, like an empty
                // input, has no type, no tmp_name and size 0.
                $error = $empty ? UPLOAD_ERR_NO_FILE : UPLOAD_ERR_OK;
                if ($error === UPLOAD_ERR_OK && $contentLength > 0) {
                    if ($maxFileBytes > 0 && ($formMaxBytes === 0 || $maxFileBytes <= $formMaxBytes)) {
                        $error = $contentLength > $maxFileBytes ? UPLOAD_ERR_INI_SIZE : UPLOAD_ERR_OK;
                    } elseif ($formMaxBytes !== 0) {
                        $error = $contentLength > max(0, $formMaxBytes) ? UPLOAD_ERR_FORM_SIZE : UPLOAD_ERR_OK;
                    }
                }
                // PHP gives the part's Content-Type up to the first ";"
                // (text/plain for "text/plain; charset=utf-8"), or "" without one.
                $mediaType = $error === UPLOAD_ERR_OK
                    ? explode(';', $partHeaders['content-type'] ?? '', 2)[0]
                    : '';
                $temporary = '';
                if ($error === UPLOAD_ERR_OK) {
                    $temporary = tempnam(sys_get_temp_dir(), self::temporaryUploadPrefix());
                    $handle = $temporary === false ? false : fopen($temporary, 'wb');
                    if ($temporary === false || $handle === false) {
                        throw new \RuntimeException('Unable to persist a temporary upload.');
                    }
                    $temporaryUploads[] = $temporary;
                    try {
                        for ($offset = 0; $offset < $contentLength; $offset += 1_048_576) {
                            $slice = substr($body, $contentStart + $offset, min(1_048_576, $contentLength - $offset));
                            if (fwrite($handle, $slice) !== strlen($slice)) {
                                throw new \RuntimeException('Unable to persist a temporary upload.');
                            }
                        }
                    } finally {
                        fclose($handle);
                    }
                }
                $size = $error === UPLOAD_ERR_OK ? $contentLength : 0;
                $file = [
                    'name' => $filename,
                    'full_path' => $filename,
                    'type' => $mediaType,
                    'tmp_name' => $temporary,
                    'error' => $error,
                    'size' => $size,
                ];
                foreach ($file as $property => $value) {
                    // PHP's $_FILES layout for `name[a][]`: [name => [property => [a => [...]]]].
                    self::assignPath($files, [$base, $property, ...$path], $value);
                }
                if (class_exists(PsrUploadedFile::class)) {
                    $resource = $temporary !== '' ? fopen($temporary, 'rb') : fopen('php://temp', 'rb');
                    if ($resource === false) {
                        throw new \RuntimeException('Unable to open a temporary upload.');
                    }
                    self::assignPath($uploads, [$base, ...$path], new PsrUploadedFile(
                        new PsrStream($resource),
                        $size,
                        $error,
                        $filename,
                        $mediaType,
                    ));
                }
            }

            // parse_str() applies exactly PHP's rules for `a[]`, `a[b][c]`, ...
            $fields = [];
            if ($fieldPairs !== []) {
                $fields = self::parseUrlEncoded(implode('&', $fieldPairs));
            }

            /** @var array<string, array<string, int|string>> $files */
            /** @var array<string, \Psr\Http\Message\UploadedFileInterface> $uploads */
            return [$fields, $files, $uploads, $temporaryUploads];
        }

        /**
         * Builds $_POST and $_FILES from a body the transport streamed to
         * temporary files, the same way PHP's rfc1867 handler does.
         *
         * @param array<array-key, mixed> $multipart
         * @return array{
         *   array<array-key, mixed>,
         *   array<string, array<string, int|string>>,
         *   array<string, \Psr\Http\Message\UploadedFileInterface>,
         *   list<string>
         * }
         */
        private static function streamedMultipart(array $multipart): array
        {
            $fields = [];
            if (($multipart['postLimitExceeded'] ?? false) === true) {
                return [$fields, [], [], []];
            }
            $encoded = $multipart['fields'] ?? '';
            if (is_string($encoded) && $encoded !== '') {
                $fields = self::parseUrlEncoded($encoded);
            }
            /** @var array<array-key, mixed> $files */
            $files = [];
            /** @var array<array-key, mixed> $uploads */
            $uploads = [];
            $temporaryUploads = [];
            $nesting = self::inputNestingLimit();
            $skipping = false;
            $manifest = $multipart['files'] ?? null;
            foreach (is_array($manifest) ? $manifest : [] as $upload) {
                if (!is_array($upload) || !is_string($upload['field'] ?? null)) {
                    continue;
                }
                $temporary = is_string($upload['tmpName'] ?? null) ? $upload['tmpName'] : '';
                $error = is_int($upload['error'] ?? null) ? $upload['error'] : UPLOAD_ERR_NO_FILE;
                $size = is_int($upload['size'] ?? null) ? $upload['size'] : 0;
                $filename = is_string($upload['name'] ?? null) ? $upload['name'] : '';
                // Like PHP, an upload that failed (other than a partial one)
                // or an empty input has no type.
                $mediaType = is_string($upload['type'] ?? null) && ($error === UPLOAD_ERR_OK || $error === UPLOAD_ERR_PARTIAL)
                    ? $upload['type']
                    : '';
                $file = [
                    'name' => $filename,
                    'full_path' => is_string($upload['fullPath'] ?? null) ? $upload['fullPath'] : $filename,
                    'type' => $mediaType,
                    'tmp_name' => $temporary,
                    'error' => $error,
                    'size' => $size,
                ];
                if ($temporary !== '') {
                    $temporaryUploads[] = $temporary;
                }
                if ($skipping || !self::multipartFileNameIsWellFormed($upload['field'])) {
                    $skipping = true;
                    continue;
                }
                // One level more than the name: its $_FILES property.
                [$base, $path] = self::multipartFieldPath($upload['field'], $nesting - 1);
                if ($base === '') {
                    continue;
                }
                if ($path === null) {
                    // Like PHP's php_register_variable_ex(), a field nested
                    // deeper than max_input_nesting_level is dropped with
                    // what the request registered under its base name.
                    unset($files[$base], $uploads[$base]);
                    continue;
                }
                foreach ($file as $property => $value) {
                    self::assignPath($files, [$base, $property, ...$path], $value);
                }
                if (class_exists(PsrUploadedFile::class)) {
                    $resource = $temporary !== '' ? fopen($temporary, 'rb') : fopen('php://temp', 'rb');
                    if ($resource === false) {
                        throw new \RuntimeException('Unable to open a temporary upload.');
                    }
                    self::assignPath($uploads, [$base, ...$path], new PsrUploadedFile(
                        new PsrStream($resource),
                        $size,
                        $error,
                        $filename,
                        $mediaType,
                    ));
                }
            }

            /** @var array<string, array<string, int|string>> $files */
            /** @var array<string, \Psr\Http\Message\UploadedFileInterface> $uploads */
            return [$fields, $files, $uploads, $temporaryUploads];
        }

        /**
         * Whether PHP's rfc1867 handler keeps a file field with this name:
         * its brackets balance and only "[" follows a "]". PHP skips any
         * other name ("never repair potential malicious user input") before
         * it stores or counts the upload. The transport skips the same names.
         */
        private static function multipartFileNameIsWellFormed(string $name): bool
        {
            return preg_match('/^[^\[\]]*+(?:\[[^\[\]]*+\])*+$/D', $name) === 1;
        }

        /**
         * The base name and nested keys (null appends) of a well-formed field
         * name. The keys are null when the name nests more than $limit
         * levels: the scan stops there, so a deep name costs no more than a
         * shallow one. The base name is the one PHP registers
         * (registeredBaseName()): empty for a name that starts with a bracket
         * or has only spaces before it, which php_register_variable_ex() does
         * not register.
         *
         * @return array{string, list<string|null>|null}
         */
        private static function multipartFieldPath(string $name, int $limit): array
        {
            $bracket = strpos($name, '[');
            if ($bracket === false) {
                return [self::registeredBaseName($name), $limit < 0 ? null : []];
            }
            $base = self::registeredBaseName(substr($name, 0, $bracket));
            $keys = [];
            $offset = $bracket;
            while (preg_match('/\[([^\[\]]*)\]/', $name, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
                if (count($keys) >= $limit) {
                    return [$base, null];
                }
                $keys[] = $match[1][0] === '' ? null : $match[1][0];
                $offset = $match[0][1] + strlen($match[0][0]);
            }

            return [$base, $keys];
        }

        /**
         * The name php_register_variable_ex() registers for the base of a
         * field name (no brackets): without its leading spaces, with "." and
         * " " turned into "_". It comes from the parser that builds $_POST,
         * so a file field and a text field with the same name agree.
         */
        private static function registeredBaseName(string $base): string
        {
            if (strcspn($base, ' .') === strlen($base)) {
                return $base;
            }
            $key = array_key_first(self::parseUrlEncoded(rawurlencode($base) . '='));
            return $key === null ? '' : (string) $key;
        }

        /** PHP's max_input_nesting_level: the brackets a variable name may nest. */
        private static function inputNestingLimit(): int
        {
            return (int) ini_get('max_input_nesting_level');
        }

        /**
         * Sets $value at $path in $target (a null key appends), in time
         * linear in the depth of the path.
         *
         * @param array<array-key, mixed> $target
         * @param list<string|null> $path
         */
        private static function assignPath(array &$target, array $path, mixed $value): void
        {
            $node = &$target;
            $last = array_key_last($path);
            foreach ($path as $index => $key) {
                if ($index === $last) {
                    if ($key === null) {
                        $node[] = $value;
                    } else {
                        $node[$key] = $value;
                    }
                    return;
                }
                if ($key === null) {
                    $node[] = [];
                    $key = array_key_last($node);
                } elseif (!isset($node[$key]) || !is_array($node[$key])) {
                    $node[$key] = [];
                }
                // The branch above made it an array.
                /** @var array<array-key, mixed> $node */
                $node = &$node[$key];
            }
        }

        /**
         * @param array<string, mixed> $query
         * @param array<string, list<string>> $headers
         * @param array<string, string> $cookies
         * @param array<array-key, mixed>|null $parsedBody
         * @param array<string, array<string, int|string>> $files
         * @param array<string, mixed> $context
         * @param array<string, scalar|null>|null $server
         */
        private static function populateSuperglobals(
            string $method,
            #[\SensitiveParameter] string $target,
            #[\SensitiveParameter] array $query,
            #[\SensitiveParameter] array $headers,
            #[\SensitiveParameter] array $cookies,
            #[\SensitiveParameter] ?array $parsedBody,
            #[\SensitiveParameter] array $files,
            #[\SensitiveParameter] array $context,
            #[\SensitiveParameter] ?array $server = null,
            #[\SensitiveParameter] ?string $queryString = null,
        ): void {
            self::$workerEnv ??= $_ENV;
            $_ENV = self::$workerEnv;
            $_GET = $query;
            $_POST = is_array($parsedBody) ? $parsedBody : [];
            $_COOKIE = $cookies;
            $_FILES = $files;
            $_REQUEST = $_POST === [] && $_COOKIE === [] ? $_GET : [...$_GET, ...$_POST, ...$_COOKIE];
            if ($server !== null) {
                // Built by the extension with the same keys and order as below.
                $_SERVER = $server;
                $_SERVER['APP_RUNTIME_MODE'] = self::runtimeMode();
                \Pam\Observability\Telemetry::beginRequest(
                    (string) $server['PAM_REQUEST_ID'],
                    (string) $server['PAM_TRACEPARENT'],
                );
                return;
            }
            $_SERVER = [
                'REQUEST_METHOD' => $method,
                'REQUEST_URI' => $target,
                'QUERY_STRING' => $queryString ?? self::splitTarget($target)[1],
                'SERVER_PROTOCOL' => 'HTTP/' . self::contextString($context, 'protocolVersion', '1.1'),
                'REMOTE_ADDR' => self::contextString($context, 'remoteAddress', ''),
                'REMOTE_PORT' => self::contextInt($context, 'remotePort', 0),
                'REQUEST_SCHEME' => self::contextString($context, 'scheme', 'http'),
                'HTTPS' => self::contextString($context, 'scheme', 'http') === 'https' ? 'on' : 'off',
                'HTTP_HOST' => implode(', ', $headers['host'] ?? []),
                'PAM_REQUEST_ID' => self::contextString($context, 'requestId', ''),
                'PAM_TRACEPARENT' => self::contextString($context, 'traceparent', ''),
                'APP_RUNTIME_MODE' => self::runtimeMode(),
            ];
            \Pam\Observability\Telemetry::beginRequest(
                $_SERVER['PAM_REQUEST_ID'],
                $_SERVER['PAM_TRACEPARENT'],
            );
            foreach ($headers as $name => $values) {
                $name = (string) $name;
                if (str_contains($name, '_')) {
                    // Would collide with the dashed name (audit M13).
                    continue;
                }
                if (strcasecmp((string) $name, 'proxy') === 0) {
                    // httpoxy (CVE-2016-5385): HTTP clients take HTTP_PROXY
                    // as the operator's proxy. The header list keeps it.
                    continue;
                }
                $serverName = match ($name) {
                    'content-type' => 'CONTENT_TYPE',
                    'content-length' => 'CONTENT_LENGTH',
                    default => 'HTTP_' . strtoupper(str_replace('-', '_', $name)),
                };
                $_SERVER[$serverName] = implode(', ', $values);
            }
        }

        /**
         * APP_RUNTIME_MODE of an HTTP request: what the application set
         * (its environment, or $_ENV from its .env), else a web worker. With
         * it unset, Symfony takes the embed SAPI for the CLI: FrameworkBundle
         * renders errors for a terminal, and before 7.4.24/8.1.12 it put the
         * whole exception in the response even with debug off
         * (CVE-2026-133762). Only $_SERVER gets it, never the process
         * environment: `pam exec`, `pam <script>` and child processes stay
         * in CLI mode.
         */
        private static function runtimeMode(): string
        {
            $mode = $_ENV['APP_RUNTIME_MODE'] ?? getenv('APP_RUNTIME_MODE');

            return is_string($mode) && $mode !== '' ? $mode : 'web=1&worker=1';
        }

        /** @param array<string, mixed> $context */
        private static function contextString(array $context, string $key, string $default): string
        {
            $value = $context[$key] ?? $default;
            return is_string($value) ? $value : $default;
        }

        /** @param array<string, mixed> $context */
        private static function contextInt(array $context, string $key, int $default): int
        {
            $value = $context[$key] ?? $default;
            return is_int($value) ? $value : $default;
        }

        /**
         * @param array<string, list<string>> $headers
         * @param array<string, mixed> $query
         * @param array<string, string> $cookies
         * @param array<array-key, mixed>|null $parsedBody
         * @param array<string, \Psr\Http\Message\UploadedFileInterface> $uploads
         */
        private static function dispatchPsr(
            string $method,
            #[\SensitiveParameter] string $target,
            #[\SensitiveParameter] array $headers,
            #[\SensitiveParameter] string $body,
            #[\SensitiveParameter] array $query,
            #[\SensitiveParameter] array $cookies,
            #[\SensitiveParameter] ?array $parsedBody,
            #[\SensitiveParameter] array $uploads,
        ): PsrResponseInterface {
            if (!class_exists(PsrServerRequest::class) || !class_exists(Pipeline::class)) {
                throw new \LogicException('PSR-7 and PSR-15 Composer interfaces are required.');
            }
            $scheme = $_SERVER['REQUEST_SCHEME'] ?? 'http';
            $scheme = is_string($scheme) ? $scheme : 'http';
            $uri = self::psrUri($scheme, $headers['host'][0] ?? 'localhost', $target);
            $request = new PsrServerRequest($method, $uri, $headers, new PsrStream($body), $_SERVER);
            $request = $request
                ->withQueryParams($query)
                ->withCookieParams($cookies)
                ->withParsedBody($parsedBody)
                ->withUploadedFiles($uploads);
            $handler = self::$psrHandler;
            if (!$handler instanceof RequestHandlerInterface && !$handler instanceof \Closure) {
                throw new \LogicException('The PSR handler is invalid.');
            }
            $pipeline = new Pipeline($handler, self::$middleware);
            return $pipeline->handle($request);
        }

        /**
         * The path ("/" when empty) and the query of a request target, split at
         * the first "?" ("#" ends it), as the extension does. Not parse_url():
         * it reads "//host/x" as a network-path reference, so the routes saw
         * "/x" for a target that REQUEST_URI and any proxy in front see as
         * "//host/x".
         *
         * @return array{string, string}
         */
        private static function splitTarget(#[\SensitiveParameter] string $target): array
        {
            $target = explode('#', $target, 2)[0];
            [$path, $query] = array_pad(explode('?', $target, 2), 2, '');
            return [$path === '' || $path === '0' ? '/' : $path, $query];
        }

        /**
         * The request's URI, built part by part: the authority comes from the
         * Host header alone, and the target gives the path and the query. A
         * concatenated `scheme://host` . target let a target such as
         * `@evil.example/x` change the host the application saw (`app.test`
         * became the user information). A Host header that is not a valid
         * host[:port] falls back to `localhost`, as a missing one does.
         */
        private static function psrUri(string $scheme, string $host, string $target): \Psr\Http\Message\UriInterface
        {
            $uri = (new PsrUri())->withScheme($scheme);
            $authority = [];
            if (preg_match('/^(\[[0-9A-Fa-f:.]+\]|[^:\[\]]+)(?::(\d{1,5}))?$/', $host, $authority) === 1) {
                try {
                    $uri = $uri->withHost($authority[1])
                        ->withPort(isset($authority[2]) ? (int) $authority[2] : null);
                } catch (\InvalidArgumentException) {
                    $uri = $uri->withHost('localhost')->withPort(null);
                }
            } else {
                $uri = $uri->withHost('localhost');
            }
            [$path, $query] = array_pad(explode('?', explode('#', $target, 2)[0], 2), 2, '');
            return $uri->withPath($path)->withQuery($query);
        }

        /** @return array{status: int, headers: array<string, list<string>>, body: string, chunks: list<string>} */
        private static function exportPsrResponse(PsrResponseInterface $response): array
        {
            return [
                'status' => $response->getStatusCode(),
                'headers' => self::normalizeHeaders($response->getHeaders()),
                'body' => (string) $response->getBody(),
                'chunks' => [],
            ];
        }

        /**
         * @internal The first chunk of a streamed response is going out: its
         * headers leave with it, as under PHP-FPM at the first flush. What the
         * handler set with header(), setcookie() and http_response_code()
         * joins the response by the rule of a buffered one, and from then on
         * headers_sent() is true.
         */
        public static function sendStreamHeaders(Response $response): void
        {
            $dispatch = self::currentHttpDispatch();
            if ($dispatch !== null && $dispatch->responseState === NativeResponseState::Pending) {
                $dispatch->responseState = NativeResponseState::Streaming;
            }
            self::mergeNativeHeaders($response);
            self::markNativeHeadersSent();
        }

        private static function markNativeHeadersSent(): void
        {
            self::$nativeHeadersSent ??= function_exists('pam_native_mark_headers_sent');
            if (self::$nativeHeadersSent) {
                pam_native_mark_headers_sent();
            }
        }

        /**
         * Before the session of a request is closed: ext/session refuses
         * session_id('') once the headers are sent (a warning, and the id
         * stays), so the next request, or one that runs while this one is
         * suspended, would start the session of this one's client. Resetting
         * the SAPI response clears the mark; the response is already encoded,
         * or parked with the dispatch, by then.
         */
        private static function unmarkNativeHeadersSent(): void
        {
            if (headers_sent()) {
                self::resetNativeResponse();
            }
        }

        private static function mergeNativeHeaders(Response $response): void
        {
            self::sendHeaderCallback();
            $status = http_response_code();
            if (is_int($status) && $status !== 200) {
                $response->status($status);
            }
            foreach (headers_list() as $header) {
                if (!str_contains($header, ':')) {
                    continue;
                }
                [$name, $value] = explode(':', $header, 2);
                $response->addHeader(trim($name), trim($value));
            }
        }

        /**
         * The worker never sends headers through the SAPI, which is where
         * PHP-FPM calls the header_register_callback() callback: it runs here,
         * once, before the response's headers are read, and a header() inside
         * it is one of them.
         */
        private static function sendHeaderCallback(): void
        {
            self::$nativeHeaderCallback ??= function_exists('pam_native_send_header_callback');
            if (self::$nativeHeaderCallback) {
                pam_native_send_header_callback();
            }
        }

        /**
         * A PSR-7 implementation may not validate what it is given: the
         * response written for it follows the rules of Pam\Http\Response
         * (status 100-599, token header names, no CR, LF or NUL in values),
         * or the request fails with 500 instead of a split response.
         *
         * @param array{status: int, headers: array<string, list<string>>, body: string, chunks: list<string>} $response
         * @return array{status: int, headers: array<string, list<string>>, body: string, chunks: list<string>}
         */
        private static function validatePsrResponse(array $response): array
        {
            if ($response['status'] < 100 || $response['status'] > 599) {
                throw new \UnexpectedValueException('PSR response status must be between 100 and 599.');
            }
            foreach ($response['headers'] as $name => $values) {
                // (string): a numeric name such as "123" is an int array key.
                if (preg_match('/^[!#$%&\'*+.^_`|~0-9a-z-]+$/D', (string) $name) !== 1) {
                    throw new \UnexpectedValueException('PSR response header name is invalid.');
                }
                foreach ($values as $value) {
                    if (strpbrk($value, "\r\n\0") !== false) {
                        throw new \UnexpectedValueException('PSR response header value contains forbidden bytes.');
                    }
                }
            }
            return $response;
        }

        /**
         * @param array{status: int, headers: array<string, list<string>>, body: string, chunks: list<string>} $response
         * @return array{status: int, headers: array<string, list<string>>, body: string, chunks: list<string>}
         */
        private static function mergeNativePsrHeaders(array $response): array
        {
            self::sendHeaderCallback();
            $status = http_response_code();
            if (is_int($status) && $status !== 200) {
                $response['status'] = $status;
            }
            foreach (headers_list() as $header) {
                if (!str_contains($header, ':')) {
                    continue;
                }
                [$name, $value] = explode(':', $header, 2);
                $response['headers'][strtolower(trim($name))][] = trim($value);
            }
            return $response;
        }

        public static function onServerEvent(string $event, callable $handler): void
        {
            if ($event !== 'connection') {
                throw new \InvalidArgumentException('The WebSocket server supports the connection event.');
            }

            self::$serverHandlers[$event] = $handler;
        }

        public static function registerSocketAuthenticator(callable $authenticator): void
        {
            self::$socketAuthenticator = $authenticator;
        }

        public static function registerSocketAdapter(Adapter $adapter): void
        {
            self::$socketAdapter = $adapter;
            self::$nodeId = self::socketNodeId();
        }

        private static function socketNodeId(): string
        {
            $configuredNode = getenv('PAM_NODE_ID');

            return is_string($configuredNode) && $configuredNode !== ''
                ? $configuredNode
                : sprintf('%s:%s:%d', gethostname() ?: 'localhost', getenv('PAM_WORKER_ID') ?: 'standalone', getmypid());
        }

        /**
         * @internal Process-bound runtime state of a worker forked from a
         * booted zygote: its node identity carries its own worker id and PID.
         */
        public static function resetAfterFork(): void
        {
            if (self::$socketAdapter !== null) {
                self::$nodeId = self::socketNodeId();
            }
        }

        public static function onSocketEvent(string $socketId, string $event, callable $handler): void
        {
            self::$socketHandlers[$socketId][$event] = $handler;
        }

        public static function joinRoom(string $socketId, string $room): void
        {
            if ($room === '') {
                throw new \InvalidArgumentException('Room cannot be empty.');
            }

            self::$rooms[$room][$socketId] = true;
        }

        public static function leaveRoom(string $socketId, string $room): void
        {
            unset(self::$rooms[$room][$socketId]);
            if ((self::$rooms[$room] ?? []) === []) {
                unset(self::$rooms[$room]);
            }
        }

        public static function emitToSocket(string $socketId, string $event, mixed $data): void
        {
            self::queue(OutboundTarget::Socket, OutboundMessageKind::Event, [$socketId], $event, $data);
        }

        public static function emitBinaryToSocket(string $socketId, string $data): void
        {
            self::queue(
                OutboundTarget::Socket,
                OutboundMessageKind::Binary,
                [$socketId],
                'binary',
                base64_encode($data),
            );
        }

        public static function acknowledge(string $socketId, string|int $messageId, mixed $data): void
        {
            self::queue(
                OutboundTarget::Socket,
                OutboundMessageKind::Acknowledgement,
                [$socketId],
                (string) $messageId,
                $data,
            );
        }

        /**
         * $code other than 1000 reaches the client with $reason; a 1000 close
         * keeps the server's "application close" reason.
         */
        public static function closeSocket(string $socketId, string $reason, int $code = 1000): void
        {
            self::queue(
                OutboundTarget::Socket,
                OutboundMessageKind::Close,
                [$socketId],
                'close',
                $code === 1000 ? ['reason' => $reason] : ['reason' => $reason, 'code' => $code],
            );
        }

        public static function broadcast(string $event, mixed $data): void
        {
            // Published first: an event the adapter refuses reaches no socket.
            self::publishDistributed('broadcast', $event, $data);
            self::queue(
                OutboundTarget::Broadcast,
                OutboundMessageKind::Event,
                array_keys(self::$connectedSockets),
                $event,
                $data,
            );
        }

        /**
         * @param list<string> $except socket IDs left out, here and on the other workers and nodes
         */
        public static function emitToRoom(string $room, string $event, mixed $data, array $except = []): void
        {
            // Published first: an event the adapter refuses reaches no socket.
            self::publishDistributed('room:' . $room, $event, $data, $except);
            self::queue(
                OutboundTarget::Room,
                OutboundMessageKind::Event,
                self::roomSocketIds($room, $except),
                $event,
                $data,
            );
        }

        /**
         * @param array<array-key, mixed> $except
         * @return list<string>
         */
        private static function roomSocketIds(string $room, array $except): array
        {
            $members = self::$rooms[$room] ?? [];
            foreach ($except as $socketId) {
                if (is_string($socketId)) {
                    unset($members[$socketId]);
                }
            }
            return array_map('strval', array_keys($members));
        }

        public static function dispatchWs(int $eventKind, string $socketId, #[\SensitiveParameter] string $payload): string
        {
            self::$outbound = [];
            self::$dispatchingWs = true;

            try {
                self::drainAdapter();
                match (InboundEventKind::from($eventKind)) {
                    InboundEventKind::Connection => self::connect($socketId, $payload),
                    InboundEventKind::Message => self::message($socketId, $payload),
                    InboundEventKind::Disconnect => self::disconnect($socketId),
                    InboundEventKind::Binary => self::binary($socketId, $payload),
                    InboundEventKind::Tick => null,
                };
            } catch (WebSocketProtocolError $error) {
                self::protocolError($socketId, $error);
            } catch (\Throwable $error) {
                self::retireWorkerAfter($error);
                \Pam\Observability\Telemetry::log('error', 'Unhandled WebSocket exception', [
                    'exception' => $error::class,
                    'message' => $error->getMessage(),
                    'socketId' => $socketId,
                ]);
                self::emitToSocket($socketId, 'error', [
                    'message' => (bool) (self::$server['exposeErrors'] ?? false)
                        ? $error->getMessage()
                        : 'The WebSocket event failed.',
                ]);
            } finally {
                self::$dispatchingWs = false;
                $serialized = '[' . implode(',', self::$outbound) . ']';
                self::$outbound = [];
                \Pam\Async\Scheduler::reset();
                \Pam\Async\FiberContext::clear();
                self::collectRequestMemory();
            }

            return $serialized;
        }

        /**
         * The first WS_PROTOCOL_ERROR_LIMIT errors of a window get the error
         * event, as before, and one warning line each. The next one closes the
         * socket with 1008 (policy violation) and logs one line; whatever the
         * client sends until the close completes is dropped silently.
         */
        private static function protocolError(string $socketId, WebSocketProtocolError $error): void
        {
            if (isset(self::$wsClosedForProtocolErrors[$socketId])) {
                return;
            }
            $now = hrtime(true);
            $recent = [];
            foreach (self::$wsProtocolErrors[$socketId] ?? [] as $at) {
                if ($now - $at < self::WS_PROTOCOL_ERROR_WINDOW_NS) {
                    $recent[] = $at;
                }
            }
            $recent[] = $now;

            if (count($recent) > self::WS_PROTOCOL_ERROR_LIMIT) {
                unset(self::$wsProtocolErrors[$socketId]);
                self::$wsClosedForProtocolErrors[$socketId] = true;
                \Pam\Observability\Telemetry::log('warning', 'WebSocket closed after too many invalid messages', [
                    'socketId' => $socketId,
                    'limit' => self::WS_PROTOCOL_ERROR_LIMIT,
                    'windowSeconds' => intdiv(self::WS_PROTOCOL_ERROR_WINDOW_NS, 1_000_000_000),
                    'message' => $error->getMessage(),
                ]);
                self::closeSocket($socketId, 'too many invalid messages', 1008);
                return;
            }

            self::$wsProtocolErrors[$socketId] = $recent;
            \Pam\Observability\Telemetry::log('warning', 'Invalid WebSocket message', [
                'message' => $error->getMessage(),
                'socketId' => $socketId,
            ]);
            self::emitToSocket($socketId, 'error', [
                'message' => (bool) (self::$server['exposeErrors'] ?? false)
                    ? $error->getMessage()
                    : 'The WebSocket event failed.',
            ]);
        }

        /**
         * A client's event name as it may appear in a log line: at most
         * WS_EVENT_NAME_LOG_BYTES bytes, cut on a UTF-8 boundary, with
         * control characters replaced.
         */
        private static function eventNameForLog(string $event): string
        {
            $label = preg_replace('/[\x00-\x1F\x7F]/', '?', $event) ?? '';
            if (strlen($label) <= self::WS_EVENT_NAME_LOG_BYTES) {
                return $label;
            }
            $label = substr($label, 0, self::WS_EVENT_NAME_LOG_BYTES);
            // Drop the bytes of a character the cut split (at most three).
            for ($i = 0; $i < 3 && preg_match('//u', $label) !== 1; $i++) {
                $label = substr($label, 0, -1);
            }
            return $label . '...';
        }

        private static function connect(string $socketId, #[\SensitiveParameter] string $payload): void
        {
            $context = $payload === '' ? [] : self::decodeObject($payload, 64);
            $authenticator = self::$socketAuthenticator;
            if ($authenticator !== null) {
                if (!is_callable($authenticator)) {
                    throw new \LogicException('The WebSocket authenticator is invalid.');
                }
                if (!$authenticator($context)) {
                    self::closeSocket($socketId, 'authentication rejected');
                    return;
                }
            }
            self::$connectedSockets[$socketId] = true;
            self::$socketHandlers[$socketId] ??= [];

            if (isset(self::$serverHandlers['connection'])) {
                $resumeToken = $context['resumeToken'] ?? null;
                try {
                    (self::$serverHandlers['connection'])(new Socket(
                        $socketId,
                        is_string($resumeToken) ? $resumeToken : null,
                    ), $context);
                } catch (\Throwable $error) {
                    self::closeSocket($socketId, 'connection handler failed');
                    self::removeSocketState($socketId);
                    throw $error;
                }
            }
        }

        private static function message(string $socketId, #[\SensitiveParameter] string $payload): void
        {
            try {
                $message = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $error) {
                throw new WebSocketProtocolError('WebSocket messages must be JSON: ' . $error->getMessage() . '.');
            }
            if (!is_array($message)) {
                throw new WebSocketProtocolError('WebSocket messages must be JSON objects.');
            }
            $event = $message['event'] ?? null;
            if (!is_string($event) || $event === '') {
                throw new WebSocketProtocolError('WebSocket messages require a non-empty event.');
            }

            $handler = self::$socketHandlers[$socketId][$event] ?? null;
            if ($handler === null) {
                throw new WebSocketProtocolError(
                    'No handler registered for event ' . self::eventNameForLog($event) . '.',
                );
            }

            $messageId = $message['id'] ?? null;
            if (!is_string($messageId) && !is_int($messageId) && $messageId !== null) {
                throw new WebSocketProtocolError('WebSocket acknowledgement IDs must be strings or integers.');
            }
            $handler(
                $message['data'] ?? null,
                new Acknowledgement($socketId, $messageId),
            );
        }

        private static function binary(string $socketId, #[\SensitiveParameter] string $payload): void
        {
            $handler = self::$socketHandlers[$socketId]['binary'] ?? null;
            if ($handler === null) {
                throw new WebSocketProtocolError('No binary WebSocket handler registered.');
            }
            $decoded = base64_decode($payload, true);
            if ($decoded === false) {
                throw new \InvalidArgumentException('Invalid binary WebSocket payload.');
            }
            $handler($decoded);
        }

        private static function disconnect(string $socketId): void
        {
            try {
                if (isset(self::$socketHandlers[$socketId]['disconnect'])) {
                    (self::$socketHandlers[$socketId]['disconnect'])();
                }
            } finally {
                self::removeSocketState($socketId);
            }
        }

        private static function removeSocketState(string $socketId): void
        {
            unset(
                self::$connectedSockets[$socketId],
                self::$socketHandlers[$socketId],
                self::$wsProtocolErrors[$socketId],
                self::$wsClosedForProtocolErrors[$socketId],
            );
            foreach (array_keys(self::$rooms) as $room) {
                self::leaveRoom($socketId, $room);
            }
        }

        /** @param list<string> $socketIds */
        private static function queue(
            OutboundTarget $target,
            OutboundMessageKind $kind,
            array $socketIds,
            string $event,
            mixed $data,
        ): void {
            if ($event === '') {
                throw new \InvalidArgumentException('Event cannot be empty.');
            }

            // Encoded here: data that JSON cannot represent fails the emit()
            // that sent it, inside the handler. Encoding the whole batch at
            // the end of dispatchWs() failed past the handler, as an uncaught
            // fatal error, and the client got none of the event's messages.
            $command = json_encode([
                'target' => $target->value,
                'kind' => $kind->value,
                'socketIds' => $socketIds,
                'event' => $event,
                'data' => $data,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            if (self::$dispatchingWs) {
                self::$outbound[] = $command;
                return;
            }
            // Outside a WebSocket event (an HTTP request, a destructor): the
            // native server applies the command once this PHP call returns.
            // A process that serves no WebSocket here (a CLI script, a queue
            // worker) has no socket to deliver to; the adapter reaches the others.
            if (
                $socketIds !== []
                && self::$server !== null
                && (self::$nativeWsOutbound ??= function_exists('pam_native_ws_outbound'))
            ) {
                \pam_native_ws_outbound('[' . $command . ']');
            }
        }

        /**
         * Hands an event to the other workers and nodes, before queue() gives
         * it to this worker's sockets. An adapter that fails (Redis or NATS
         * down) does not fail the emit() that sent it: the failure is logged
         * and publishing pauses from 1 s to 30 s, like drainAdapter(). Events
         * sent meanwhile reach this worker's sockets only; the line logged when
         * publishing works again counts them. A LogicException (a channel or
         * payload the adapter refuses) is the caller's error: it fails that
         * emit() before any socket gets the event, and pauses nothing.
         */
        /**
         * @param list<string> $except socket IDs the receiving workers leave out of a room
         */
        private static function publishDistributed(string $channel, string $event, mixed $data, array $except = []): void
        {
            if ($event === '') {
                throw new \InvalidArgumentException('Event cannot be empty.');
            }
            if (self::$socketAdapter === null) {
                return;
            }
            if (microtime(true) < self::$adapterPublishPausedUntil) {
                self::$adapterLocalOnly++;
                return;
            }
            $message = [
                'node' => self::$nodeId,
                'event' => $event,
                'data' => $data,
            ];
            // Only when there is one: a payload without exclusions stays what
            // older runtimes publish, and an older runtime that reads this
            // field ignores it (its sockets in the room get the event).
            if ($except !== []) {
                $message['except'] = $except;
            }
            $payload = json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            try {
                self::$socketAdapter->publish($channel, $payload);
            } catch (\LogicException $error) {
                throw $error;
            } catch (\Throwable $error) {
                $pause = min(30, 2 ** min(5, self::$adapterPublishFailures));
                self::$adapterPublishFailures++;
                self::$adapterLocalOnly++;
                self::$adapterPublishPausedUntil = microtime(true) + $pause;
                \Pam\Observability\Telemetry::log('error', 'WebSocket adapter publish failed', [
                    'exception' => $error::class,
                    'message' => $error->getMessage(),
                    'pauseSeconds' => $pause,
                ]);
                return;
            }
            if (self::$adapterPublishFailures > 0) {
                \Pam\Observability\Telemetry::log('warning', 'WebSocket adapter publish recovered', [
                    'failures' => self::$adapterPublishFailures,
                    'localOnly' => self::$adapterLocalOnly,
                ]);
                self::$adapterPublishFailures = 0;
                self::$adapterLocalOnly = 0;
            }
        }

        /**
         * Queues what other workers and nodes published to the adapter. A
         * failing adapter (Redis or NATS down) is logged and then skipped for a
         * pause that grows from 1 s to 30 s: the event that drains it still
         * runs, and a worker that drains often (websocketAdapterPollMs) does
         * not spend its time reconnecting.
         */
        private static function drainAdapter(): void
        {
            if (self::$socketAdapter === null || microtime(true) < self::$adapterPausedUntil) {
                return;
            }
            try {
                foreach (self::$socketAdapter->poll() as $message) {
                    try {
                        self::queueAdapterMessage($message['channel'], $message['payload']);
                    } catch (\JsonException) {
                        // not a payload of this runtime, or data JSON cannot carry: skip it
                    }
                }
                self::$adapterFailures = 0;
            } catch (\Throwable $error) {
                $pause = min(30, 2 ** min(5, self::$adapterFailures));
                self::$adapterFailures++;
                self::$adapterPausedUntil = microtime(true) + $pause;
                \Pam\Observability\Telemetry::log('error', 'WebSocket adapter poll failed', [
                    'exception' => $error::class,
                    'message' => $error->getMessage(),
                    'pauseSeconds' => $pause,
                ]);
            }
        }

        private static function queueAdapterMessage(string $channel, string $message): void
        {
            $payload = json_decode($message, true, 64, JSON_THROW_ON_ERROR);
            if (!is_array($payload) || ($payload['node'] ?? null) === self::$nodeId) {
                return;
            }
            $event = $payload['event'] ?? null;
            if (!is_string($event) || $event === '') {
                return;
            }
            if ($channel === 'broadcast') {
                self::queue(
                    OutboundTarget::Broadcast,
                    OutboundMessageKind::Event,
                    array_keys(self::$connectedSockets),
                    $event,
                    $payload['data'] ?? null,
                );
            } elseif (str_starts_with($channel, 'room:')) {
                self::queue(
                    OutboundTarget::Room,
                    OutboundMessageKind::Event,
                    self::roomSocketIds(substr($channel, 5), is_array($payload['except'] ?? null) ? $payload['except'] : []),
                    $event,
                    $payload['data'] ?? null,
                );
            }
        }

        private static function collectRequestMemory(): void
        {
            self::$completedDispatches++;
            [, , $cyclesEvery, $cachesEvery] = self::$requestConfig ?? self::requestConfig();
            if ($cyclesEvery > 0 && self::$completedDispatches % $cyclesEvery === 0) {
                gc_collect_cycles();
            }
            if ($cachesEvery > 0 && self::$completedDispatches % $cachesEvery === 0) {
                gc_mem_caches();
            }
        }
    }
}

namespace Pam {
    /**
     * Fork lifecycle of a post-boot zygote (`PAM_PREFORK_BOOT=app`, the
     * default since PAM 2.2.29): the application boots once in the zygote
     * and every worker is forked from that booted state.
     *
     * PAM already resets what it can generically: PRNG seeds (mt_rand, rand,
     * shuffle, lcg_value, uniqid), timers and inherited file offsets. A
     * connection or pipe the boot left open after beforeFork() makes every
     * worker boot the application itself instead, unless PAM_PREFORK_BOOT=app
     * is set: then any socket still open at fork time is disconnected and any
     * pipe the boot opened is closed, so no two processes ever share one.
     * Frameworks register callbacks for the rest:
     *
     *  - beforeFork(): runs once in the zygote before the first fork. Close
     *    connections cleanly here (database, Redis, brokers) so workers
     *    reconnect lazily.
     *  - afterFork(): runs in every worker right after its fork, with its
     *    PAM_WORKER_ID and other per-worker environment already set.
     *
     * Both are harmless when the application is not forked: the callbacks
     * simply never run.
     */
    final class Fork
    {
        /** @var list<callable> */
        private static array $before = [];

        /** @var list<callable> */
        private static array $after = [];

        private static bool $forked = false;

        public static function beforeFork(callable $callback): void
        {
            self::$before[] = $callback;
        }

        public static function afterFork(callable $callback): void
        {
            self::$after[] = $callback;
        }

        /** Whether this worker was forked from a booted application. */
        public static function isForkedWorker(): bool
        {
            return self::$forked;
        }

        /** @internal Called by PAM in the zygote, once, before the first fork. */
        public static function prepare(): void
        {
            foreach (self::$before as $callback) {
                $callback();
            }
            // Objects released by the hooks (PDO, sockets) close now, in the
            // zygote, instead of being shared with every worker.
            gc_collect_cycles();
        }

        /** @internal Called by PAM in every worker right after its fork. */
        public static function forked(): void
        {
            self::$forked = true;
            \Pam\Internal\Runtime::resetAfterFork();
            foreach (self::$after as $callback) {
                $callback();
            }
        }
    }

    $arguments = $GLOBALS['argv'] ?? [];
    $script = is_array($arguments) && isset($arguments[0]) && is_string($arguments[0])
        ? $arguments[0]
        : 'pam';
    $_SERVER['PHP_SELF'] = $script;
    $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'];
    $_SERVER['SCRIPT_FILENAME'] = $_SERVER['PHP_SELF'];
    unset($arguments, $script);
}

namespace {
    if (!function_exists('fastcgi_finish_request')) {
        /**
         * Sends the response of the request in progress and lets the native
         * handler (`Pam\Http\Server::createNative()`) run on, as under PHP-FPM:
         * Symfony's `Response::send()` calls it before `kernel.terminate`.
         * Returns false outside such a request and on a second call.
         */
        function fastcgi_finish_request(): bool
        {
            return \Pam\Internal\Runtime::finishResponse();
        }
    }

    if (!function_exists('pam_on_fork')) {
        /** Runs `$callback` in every worker forked from a booted zygote. */
        function pam_on_fork(callable $callback): void
        {
            \Pam\Fork::afterFork($callback);
        }
    }

    if (!function_exists('pam_handle_requests')) {
        /**
         * Serves HTTP with `$handler`, a native handler: PHP's superglobals hold
         * each request, and `header()`, `http_response_code()`, `setcookie()`
         * and the output become the response. The entrypoint calls it once and
         * may then return or `exit()`: the worker keeps serving. Under
         * `pam start` it listens on the `--listen` address (`PAM_HOST` and
         * `PAM_PORT`, 127.0.0.1:3000 by default), and `PAM_WORKER=1` tells the
         * application it runs in such a worker.
         *
         * Options: `maxRequests` (int, 0 = no own limit) recycles a `pam start`
         * worker after that many requests, gracefully, as `--max-requests`.
         *
         * @param callable(\Pam\Http\Response):mixed $handler
         * @param array{maxRequests?: int} $options
         */
        function pam_handle_requests(callable $handler, array $options = []): void
        {
            \Pam\Internal\Runtime::handleRequests($handler, $options);
        }
    }

    if (!function_exists('pam_before_fork')) {
        /** Runs `$callback` once in a booted zygote before workers are forked. */
        function pam_before_fork(callable $callback): void
        {
            \Pam\Fork::beforeFork($callback);
        }
    }
}
