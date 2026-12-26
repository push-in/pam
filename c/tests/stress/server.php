<?php

/*
 * Server under test for the stress suite. Limits come from the environment so
 * every scenario can tighten them (STRESS_MAX_BODY, STRESS_MAX_HEADER, ...).
 *
 *   /text            fixed short text
 *   /json            small JSON document
 *   /echo            POST echo of the request body
 *   /size            {"bytes": strlen(body)}
 *   /sleep?ms=N      async delay (Fiber suspension), then text
 *   /stream?n=N&kb=K streamed response of N chunks of K KiB
 *   /big?kb=K        one complete (non-streamed) response of K KiB
 *   /parts?n=N       complete response built from N separately echoed parts
 *   /fiberparts?n=N complete response with N body parts (chunks)
 *   /mem             memory_get_usage() / peak of the PHP heap
 *   /headers         the request headers as PHP got them, one "name: value" line each
 *
 * STRESS_TLS_DIR (cert.pem, key.pem) serves HTTPS instead (run-tls-abuse.sh).
 */

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

$port = (int) (getenv('PAM_PORT') ?: 3000);
$env = static fn (string $name, int $default): int => (int) (getenv($name) ?: $default);

$server = Server::create(static function (Request $request, Response $response): mixed {
    switch ($request->path) {
        case '/text':
            return $response->send('hello world');
        case '/json':
            return $response->json(['ok' => true, 'name' => 'pam', 'items' => [1, 2, 3]]);
        case '/echo':
            return $response->header('content-type', 'application/octet-stream')->send($request->body());
        case '/size':
            return $response->json(['bytes' => strlen($request->body())]);
        case '/sleep':
            \Pam\Async\delay(((int) $request->getQuery('ms', '1')) / 1000);
            return $response->send('slept');
        case '/stream':
            $n = (int) $request->getQuery('n', '4');
            $kb = (int) $request->getQuery('kb', '1');
            $block = str_repeat('x', $kb * 1024);
            return $response->stream((static function () use ($n, $block): \Generator {
                for ($i = 0; $i < $n; $i++) {
                    yield $block;
                }
            })(), 'application/octet-stream');
        case '/big':
            return $response->header('content-type', 'application/octet-stream')
                ->send(str_repeat('y', ((int) $request->getQuery('kb', '1024')) * 1024));
        case '/parts':
            $n = (int) $request->getQuery('n', '30');
            return $response->header('content-type', 'text/plain')->streamOutput(static function () use ($n): void {
                for ($i = 0; $i < $n; $i++) {
                    echo "part-{$i}\n";
                }
            });
        case '/fiberparts':
            // chunks written outside the root Fiber accumulate into one
            // complete response with N body parts
            $n = (int) $request->getQuery('n', '30');
            $fiber = new \Fiber(static function () use ($response, $n): void {
                $response->stream((static function () use ($n): \Generator {
                    for ($i = 0; $i < $n; $i++) {
                        yield "p{$i}\n";
                    }
                })(), 'text/plain');
            });
            $fiber->start();
            return $response;
        case '/headers':
            $lines = '';
            foreach ($request->headers() as $name => $values) {
                foreach ($values as $value) {
                    $lines .= "{$name}: {$value}\n";
                }
            }
            return $response->header('content-type', 'application/octet-stream')->send($lines);
        case '/mem':
            return $response->json([
                'memory' => memory_get_usage(false),
                'real' => memory_get_usage(true),
                'peak' => memory_get_peak_usage(false),
            ]);
        default:
            return $response->status(404)->send('not found');
    }
});

$tls = getenv('STRESS_TLS_DIR') ?: '';
$server->listen($port, '127.0.0.1', ($tls === '' ? [] : ['tlsCert' => "{$tls}/cert.pem", 'tlsKey' => "{$tls}/key.pem"]) + [
    'maxBodyBytes' => $env('STRESS_MAX_BODY', 1024 * 1024),
    'maxHeaderBytes' => $env('STRESS_MAX_HEADER', 16 * 1024),
    'maxHeaders' => $env('STRESS_MAX_HEADERS', 100),
    'requestTimeoutMs' => $env('STRESS_REQUEST_TIMEOUT_MS', 30000),
    'headerReadTimeoutMs' => $env('STRESS_HEADER_TIMEOUT_MS', 10000),
    // the body read deadline (bodyReadTimeoutMs) follows the request timeout here
    'bodyReadTimeoutMs' => $env('STRESS_BODY_TIMEOUT_MS', $env('STRESS_REQUEST_TIMEOUT_MS', 30000)),
    'maxResponseBytes' => $env('STRESS_MAX_RESPONSE', 256 * 1024 * 1024),
]);
