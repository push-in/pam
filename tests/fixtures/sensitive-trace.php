<?php

declare(strict_types=1);

// Credentials given to the runtime's clients must not reach an exception's
// getTrace() (error reporters and debug pages read the frame arguments).
// Prints one JSON object: per case, the leaked secrets and whether the
// frames carry SensitiveParameterValue; then the parameters that lack the
// attribute. push-in/pam-team#350.

ini_set('zend.exception_ignore_args', '0'); // the engine default; reporters see the arguments

const SECRETS = ['FAKE_PATH_TOKEN', 'FAKE_QUERY_KEY', 'FAKE_BEARER_VALUE', 'FAKE_BODY_SECRET', 'FAKE_PASSWORD', 'FAKE_NATS_TOKEN'];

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
 * The harness's own frame hides the arguments it forwards, so whatever leaks
 * comes from the runtime's frames below it.
 *
 * @param list<mixed> $arguments
 * @return array{class: string, leaked: list<string>, redacted: int}
 */
function inspect(callable $operation, #[SensitiveParameter] array $arguments): array
{
    try {
        $operation(...$arguments);
    } catch (Throwable $error) {
        $dump = '';
        $redacted = 0;
        for ($current = $error; $current !== null; $current = $current->getPrevious()) {
            $dump .= print_r($current->getTrace(), true) . var_export($current->getTrace(), true);
            foreach ($current->getTrace() as $frame) {
                foreach ($frame['args'] ?? [] as $argument) {
                    $redacted += $argument instanceof SensitiveParameterValue ? 1 : 0;
                }
            }
        }
        $leaked = array_values(array_filter(SECRETS, static fn (string $secret): bool => str_contains($dump, $secret)));
        return ['class' => $error::class, 'leaked' => $leaked, 'redacted' => $redacted];
    }
    return ['class' => 'none', 'leaked' => [], 'redacted' => 0];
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
