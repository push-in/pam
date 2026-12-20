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
        '/ping' => $response->json([
            'query' => $request->getQuery('query'),
            'protocol' => $_SERVER['SERVER_PROTOCOL'] ?? null,
            'https' => $_SERVER['HTTPS'] ?? null,
        ]),
        '/slow' => (static function () use ($response): Response {
            \Pam\Async\delay(0.3);
            return $response->send('slow-done');
        })(),
        '/echo' => $response->json([
            'method' => $request->method,
            'body' => $request->body(),
            'cookie' => $request->getHeader('cookie'),
            'x-test' => $request->getHeader('x-test'),
            'host' => $request->getHeader('host'),
        ]),
        '/large' => $response->header('content-type', 'application/octet-stream')->send($payload),
        '/upload-size' => $response->json(['bytes' => strlen($request->body()), 'md5' => md5($request->body())]),
        '/chunks' => $response->stream((static function (): \Generator {
            for ($i = 0; $i < 3; $i++) {
                yield "chunk-{$i}\n";
            }
        })(), 'text/plain; charset=utf-8'),
        '/big-stream' => $response->stream((static function (): \Generator {
            for ($i = 0; $i < 128; $i++) {
                yield str_repeat(chr(97 + $i % 26), 32768);
            }
            yield 'END-OK';
        })(), 'application/octet-stream'),
        '/created' => $response->status(201)->header('X-Mixed-Case', 'Yes')->send('made'),
        '/empty' => $response->status(204)->send(''),
        // HEAD with the body emptied (Symfony, Nimbus), with and without a declared length (#63)
        '/head-emptied' => $response->send($request->method === 'HEAD' ? '' : 'eighteen byte body'),
        '/head-declared' => $request->method === 'HEAD'
            ? $response->header('Content-Length', '18')->send('')
            : $response->send('eighteen byte body'),
        default => $response->status(404)->send('not found'),
    };
})->listen($port, '127.0.0.1', [
    'tlsCert' => __DIR__ . '/cert.pem',
    'tlsKey' => __DIR__ . '/key.pem',
    'maxBodyBytes' => 4 * 1024 * 1024,
]);
