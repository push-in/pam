<?php

declare(strict_types=1);

// Credentials given to the runtime's clients must not reach an exception's
// getTrace() (error reporters and debug pages read the frame arguments).
// Prints one JSON object: per case, the leaked secrets and whether the
// frames carry SensitiveParameterValue; then the parameters that lack the
// attribute. push-in/pam-team#350; the request a handler receives, #848.

ini_set('zend.exception_ignore_args', '0'); // the engine default; reporters see the arguments

const SECRETS = [
    'FAKE_PATH_TOKEN', 'FAKE_QUERY_KEY', 'FAKE_BEARER_VALUE', 'FAKE_BODY_SECRET', 'FAKE_PASSWORD', 'FAKE_NATS_TOKEN',
    'FAKE_INBOUND_TOKEN', 'FAKE_SESSION_COOKIE', 'FAKE_LOGIN_PASSWORD', 'FAKE_RESET_TOKEN', 'FAKE_SOCKET_TOKEN',
];

function closedPort(): int
{
    $server = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
    if ($server === false) {
        throw new RuntimeException("cannot reserve a port: {$message}");
    }
    $port = (int) substr(strrchr((string) stream_socket_get_name($server, false), ':'), 1);
    fclose($server);
    return $port;
}

/**
 * The secrets found in the trace arguments of $error and its previous
 * exceptions, the frames that carry them and the redacted arguments.
 *
 * @return array{class: string, leaked: list<string>, frames: list<string>, redacted: int}
 */
function report(?Throwable $error): array
{
    if ($error === null) {
        return ['class' => 'none', 'leaked' => [], 'frames' => [], 'redacted' => 0];
    }
    $dump = '';
    $frames = [];
    $redacted = 0;
    for ($current = $error; $current !== null; $current = $current->getPrevious()) {
        $dump .= print_r($current->getTrace(), true) . var_export($current->getTrace(), true);
        foreach ($current->getTrace() as $frame) {
            $arguments = print_r($frame['args'] ?? [], true);
            foreach (SECRETS as $secret) {
                if (str_contains($arguments, $secret)) {
                    $frames[] = ($frame['class'] ?? '') . ($frame['type'] ?? '') . $frame['function'];
                    break;
                }
            }
            foreach ($frame['args'] ?? [] as $argument) {
                $redacted += $argument instanceof SensitiveParameterValue ? 1 : 0;
            }
        }
    }
    $leaked = array_values(array_filter(SECRETS, static fn (string $secret): bool => str_contains($dump, $secret)));
    return ['class' => $error::class, 'leaked' => $leaked, 'frames' => array_values(array_unique($frames)), 'redacted' => $redacted];
}

/**
 * The harness's own frame hides the arguments it forwards, so whatever leaks
 * comes from the runtime's frames below it.
 *
 * @param list<mixed> $arguments
 * @return array{class: string, leaked: list<string>, frames: list<string>, redacted: int}
 */
function inspect(callable $operation, #[SensitiveParameter] array $arguments): array
{
    try {
        $operation(...$arguments);
    } catch (Throwable $error) {
        return report($error);
    }
    return report(null);
}

$port = closedPort();
$url = "http://127.0.0.1:{$port}/bot123456:FAKE_PATH_TOKEN/getMe?api_key=FAKE_QUERY_KEY";
$headers = ['Authorization' => 'Bearer FAKE_BEARER_VALUE'];
$client = new Pam\Http\Client(timeout: 2.0);

$cases = [
    'client-get' => inspect($client->get(...), [$url, $headers]),
    'client-post' => inspect($client->post(...), [$url, 'FAKE_BODY_SECRET', $headers]),
    'client-request' => inspect($client->request(...), ['PUT', $url, $headers, 'FAKE_BODY_SECRET']),
    'client-invalid-header' => inspect($client->get(...), [$url, ['Authorization' => 'Bearer FAKE_BEARER_VALUE', 'bad header' => 'x']]),
    // A curl-style header list is refused before connecting, from its own frame (#816).
    'client-header-list' => inspect($client->get(...), [$url, ['Authorization: Bearer FAKE_BEARER_VALUE']]),
    'redis-client' => inspect(
        static fn (#[SensitiveParameter] string $password) => new Pam\Redis\Client(host: '', password: $password),
        ['FAKE_PASSWORD'],
    ),
    'nats-adapter' => inspect(
        static fn (#[SensitiveParameter] string $token, #[SensitiveParameter] string $password) => new Pam\WS\NatsAdapter(host: '', token: $token, password: $password),
        ['FAKE_NATS_TOKEN', 'FAKE_PASSWORD'],
    ),
    'pdo-pool' => inspect(
        static fn (#[SensitiveParameter] string $dsn, #[SensitiveParameter] string $password) => new Pam\Database\IsolatedPdoPool($dsn, 'app', $password, maxWorkers: 0),
        ['pgsql:host=db;password=FAKE_PASSWORD', 'FAKE_PASSWORD'],
    ),
];

// What a handler puts in its response: a session cookie, a token header, a
// body that does not encode (#848).
$cases['response-cookie'] = inspect((new Pam\Http\Response())->cookie(...), ['session', 'FAKE_SESSION_COOKIE', ['partitioned' => true]]);
$cases['response-header'] = inspect((new Pam\Http\Response())->header(...), ['x-token', "FAKE_INBOUND_TOKEN\r\nx: y"]);
$cases['response-json'] = inspect((new Pam\Http\Response())->json(...), [['token' => 'FAKE_INBOUND_TOKEN', 'ratio' => NAN]]);

// A body that is not JSON: json_decode()'s own frame would carry it.
$cases['request-json'] = inspect(
    static fn () => (new Pam\Http\Request('POST', '/login', [], [], '{"password": "FAKE_LOGIN_PASSWORD"'))->json(),
    [],
);
$cases['client-response-json'] = inspect(
    static fn () => (new Pam\Http\ClientResponse(200, [], 'access_token=FAKE_BEARER_VALUE'))->json(),
    [],
);

// An exception a handler creates (and hands to an error reporter) carries the
// runtime frames that dispatched the request: they must not hold its headers,
// cookies, query or body (#848). The handlers hide their own arguments, as
// inspect() does, so whatever leaks comes from the runtime.
$created = null;
Pam\Internal\Runtime::registerHttpHandler(
    static function (#[SensitiveParameter] Pam\Http\Request $request, Pam\Http\Response $response) use (&$created): Pam\Http\Response {
        $created = new RuntimeException('created in a handler');
        return $response->json(['ok' => true]);
    },
);
$inboundHeaders = [
    'authorization' => ['Bearer FAKE_INBOUND_TOKEN'],
    'cookie' => ['session=FAKE_SESSION_COOKIE'],
    'content-type' => ['application/x-www-form-urlencoded'],
];
$inboundTarget = '/login?reset=FAKE_RESET_TOKEN';
$inboundBody = 'password=FAKE_LOGIN_PASSWORD';
$dispatch = static function (callable $operation, #[SensitiveParameter] array $arguments) use (&$created): array {
    $created = null;
    try {
        $operation(...$arguments);
    } catch (Throwable) {
        // Only the exception the handler created is inspected.
    }
    return report($created);
};
$cases['server-handler'] = $dispatch(Pam\Internal\Runtime::beginHttpDispatch(...), [
    'POST', $inboundTarget, $inboundHeaders, $inboundBody, '{}', 'trace-embedded',
]);
// The native server's call: headers and context as arrays, $_SERVER prebuilt.
$cases['server-handler-native'] = $dispatch(Pam\Internal\Runtime::beginHttpDispatch(...), [
    'POST', $inboundTarget, $inboundHeaders, $inboundBody, ['path' => '/login'], 'trace-native', [
        'REQUEST_METHOD' => 'POST',
        'REQUEST_URI' => $inboundTarget,
        'QUERY_STRING' => 'reset=FAKE_RESET_TOKEN',
        'HTTP_AUTHORIZATION' => 'Bearer FAKE_INBOUND_TOKEN',
        'HTTP_COOKIE' => 'session=FAKE_SESSION_COOKIE',
        'PAM_REQUEST_ID' => 'trace-native',
        'PAM_TRACEPARENT' => '',
    ],
]);
$cases['embedded-dispatch'] = $dispatch(Pam\Internal\Runtime::dispatchHttp(...), [
    'POST', $inboundTarget, json_encode($inboundHeaders, JSON_THROW_ON_ERROR), $inboundBody,
]);
Pam\Internal\Runtime::onServerEvent(
    'connection',
    static function (Pam\WS\Socket $socket, #[SensitiveParameter] array $context) use (&$created): void {
        $socket->on('login', static function (#[SensitiveParameter] mixed $data) use (&$created): void {
            $created = new RuntimeException('created in a WebSocket handler');
        });
    },
);
$created = null;
Pam\Internal\Runtime::dispatchWs(
    Pam\Internal\InboundEventKind::Connection->value,
    'trace-socket',
    json_encode(['headers' => ['authorization' => ['Bearer FAKE_SOCKET_TOKEN']]], JSON_THROW_ON_ERROR),
);
$cases['websocket-message'] = $dispatch(Pam\Internal\Runtime::dispatchWs(...), [
    Pam\Internal\InboundEventKind::Message->value,
    'trace-socket',
    json_encode(['event' => 'login', 'data' => ['token' => 'FAKE_SOCKET_TOKEN']], JSON_THROW_ON_ERROR),
]);

// Every parameter that carries a credential, including the paths a test
// cannot fail on demand (the NATS CONNECT frame, the Redis Streams password,
// TLS context options such as a key passphrase).
$expected = [
    [Pam\Http\Client::class, 'get', ['url', 'headers']],
    [Pam\Http\Client::class, 'post', ['url', 'body', 'headers']],
    [Pam\Http\Client::class, 'request', ['url', 'headers', 'body']],
    [Pam\Http\Client::class, 'send', ['url', 'headers', 'body']],
    [Pam\Http\Client::class, 'normalizeHeaders', ['headers']],
    [Pam\Http\Client::class, 'refuseIntKeys', ['headers']],
    [Pam\Http\Client::class, 'origin', ['url']],
    [Pam\Http\Client::class, 'withoutHeaders', ['headers']],
    [Pam\Http\Client::class, 'parseHead', ['head']],
    [Pam\Http\Client::class, 'decodeChunked', ['body']],
    [Pam\Http\Client::class, 'resolveUrl', ['base', 'location']],
    ['Pam\Async\write', null, ['data']],
    ['Pam\Async\connect', null, ['contextOptions']],
    [Pam\Redis\Client::class, '__construct', ['password']],
    [Pam\WS\RedisStreamsAdapter::class, '__construct', ['password']],
    [Pam\WS\NatsAdapter::class, '__construct', ['token', 'password']],
    [Pam\WS\NatsAdapter::class, 'writeFrame', ['frame']],
    [Pam\Database\IsolatedPdoPool::class, '__construct', ['dsn', 'password']],
    // The request a handler receives and the responses the client returns (#848).
    [Pam\Http\Request::class, '__construct', ['query', 'headers', 'body']],
    [Pam\Http\ClientResponse::class, '__construct', ['headers', 'body']],
    [Pam\Http\Response::class, 'header', ['value']],
    [Pam\Http\Response::class, 'addHeader', ['value']],
    [Pam\Http\Response::class, 'cookie', ['value']],
    [Pam\Http\Response::class, 'json', ['data']],
    [Pam\Http\Response::class, 'validateHeaderValue', ['value']],
    [Pam\Internal\Runtime::class, 'beginHttpDispatch', ['target', 'headers', 'body', 'context', 'server']],
    [Pam\Internal\Runtime::class, 'dispatchHttp', ['target', 'headersJson', 'body', 'contextJson']],
    [Pam\Internal\Runtime::class, 'executeHttp', ['target', 'headers', 'body', 'context', 'server']],
    [Pam\Internal\Runtime::class, 'dispatchPsr', ['target', 'headers', 'body', 'query', 'cookies', 'parsedBody', 'uploads']],
    [Pam\Internal\Runtime::class, 'splitTarget', ['target']],
    [Pam\Internal\Runtime::class, 'parseQuery', ['queryString']],
    [Pam\Internal\Runtime::class, 'normalizeHeaders', ['headers']],
    [Pam\Internal\Runtime::class, 'decodeObject', ['json']],
    [Pam\Internal\Runtime::class, 'requestData', ['headers', 'body', 'multipart']],
    [Pam\Internal\Runtime::class, 'parseMultipart', ['body']],
    [Pam\Internal\Runtime::class, 'populateSuperglobals', ['target', 'query', 'headers', 'cookies', 'parsedBody', 'files', 'context', 'server', 'queryString']],
    [Pam\Internal\Runtime::class, 'dispatchWs', ['payload']],
    [Pam\Internal\Runtime::class, 'connect', ['payload']],
    [Pam\Internal\Runtime::class, 'message', ['payload']],
    [Pam\Internal\Runtime::class, 'binary', ['payload']],
];
$unmarked = [];
foreach ($expected as [$owner, $method, $names]) {
    $function = $method === null ? new ReflectionFunction($owner) : new ReflectionMethod($owner, $method);
    foreach ($function->getParameters() as $parameter) {
        if (in_array($parameter->getName(), $names, true) && $parameter->getAttributes(SensitiveParameter::class) === []) {
            $unmarked[] = ($method === null ? $owner : "{$owner}::{$method}") . '($' . $parameter->getName() . ')';
        }
    }
}

echo json_encode(['cases' => $cases, 'unmarked' => $unmarked], JSON_UNESCAPED_SLASHES), "\n";
