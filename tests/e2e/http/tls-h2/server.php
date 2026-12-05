<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

$port = (int) (getenv('PAM_PORT') ?: 3000);
// Exactly 1 MiB: 104857 * 10 + 6 bytes.
$payload = str_repeat('abcdefghij', 104857) . 'END-OK';

Server::create(static function (Request $request, Response $response) use ($payload): Response {
    return match ($request->path) {
        '/' => $response->send('ok'),
        '/slow' => (static function () use ($response): Response {
            \Pam\Async\delay(0.3);
            return $response->send('slow-done');
        })(),
        '/echo' => $response->json([
            'method' => $request->method,
            'body' => $request->body(),
            'cookie' => $request->getHeader('cookie'),
            'x-test' => $request->getHeader('x-test'),
        ]),
        '/large' => $response->header('content-type', 'application/octet-stream')->send($payload),
        '/upload-size' => $response->json(['bytes' => strlen($request->body()), 'md5' => md5($request->body())]),
        '/chunks' => $response->stream((static function (): \Generator {
            for ($i = 0; $i < 3; $i++) {
                yield "chunk-{$i}\n";
            }
        })(), 'text/plain; charset=utf-8'),
        '/chunks-delayed' => $response->stream((static function (): \Generator {
            for ($i = 0; $i < 3; $i++) {
                \Pam\Async\delay(0.05);
                yield "tick-{$i}\n";
            }
        })(), 'text/plain'),
        '/big-stream' => $response->stream((static function (): \Generator {
            // 64 chunks of 32 KiB: larger than the stream window, so flow control paces it.
            for ($i = 0; $i < 64; $i++) {
                yield str_repeat(chr(97 + $i % 26), 32768);
            }
            yield 'END-OK';
        })(), 'application/octet-stream'),
        '/sse' => $response->sse(['first', ['n' => 2]]),
        '/created' => $response->status(201)->header('X-Mixed-Case', 'Yes')->send('made'),
        '/empty' => $response->status(204)->send(''),
        default => $response->status(404)->send('not found'),
    };
})->listen($port, '127.0.0.1', [
    'tlsCert' => __DIR__ . '/cert.pem',
    'tlsKey' => __DIR__ . '/key.pem',
    'http2StreamWindowBytes' => 65535,
    'maxBodyBytes' => 8 * 1024 * 1024,
]);
