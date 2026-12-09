<?php

declare(strict_types=1);

/*
 * Pool app behind `pam start --ingress-address` for the ingress-h2c case:
 * what the pool sees of a request (protocol, forwarded headers), bodies,
 * streams and requests cancelled when their client goes away.
 */

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

$port = (int) (getenv('PAM_PORT') ?: 3000);

Server::create(static function (Request $request, Response $response): Response {
    static $finished = [];
    return match ($request->path) {
        '/' => $response->send('ok'),
        '/info' => $response->send(sprintf(
            '%s scheme=%s',
            $_SERVER['SERVER_PROTOCOL'] ?? '-',
            $_SERVER['REQUEST_SCHEME'] ?? '-',
        )),
        '/headers' => $response->json([
            'method' => $request->method,
            'path' => $request->path,
            'query' => $_SERVER['QUERY_STRING'] ?? '',
            'host' => $request->getHeader('host'),
            'cookie' => $request->getHeader('cookie'),
            'forwardedFor' => $request->getHeader('x-forwarded-for'),
            'forwardedProto' => $request->getHeader('x-forwarded-proto'),
            'workerPool' => $request->getHeader('x-pam-worker-pool'),
            'custom' => $request->getHeader('x-custom'),
        ]),
        '/upload' => $response->json([
            'bytes' => strlen($request->body()),
            'md5' => md5($request->body()),
            'chunked' => $request->getHeader('transfer-encoding'),
        ]),
        '/stream' => $response->stream((static function (): \Generator {
            for ($i = 0; $i < 3; $i++) {
                if ($i > 0) {
                    \Pam\Async\delay(0.25);
                }
                yield "tick-{$i}\n";
            }
        })(), 'text/plain'),
        '/big' => $response->send(str_repeat('0123456789abcdef', 1 << 16)),
        '/slow' => (static function () use ($response): Response {
            \Pam\Async\delay(0.3);
            return $response->send('slow-done');
        })(),
        '/hold' => (static function () use ($request, $response, &$finished): Response {
            \Pam\Async\delay(1.0);
            $finished[] = $_GET['id'] ?? '?';
            return $response->send('held');
        })(),
        '/finished' => $response->json($finished),
        default => $response->status(404)->send('not found'),
    };
})->listen($port);
