<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

$port = (int) (getenv('PAM_PORT') ?: 3000);

Server::create(static function (Request $request, Response $response): Response {
    return match ($request->path) {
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
        // The header is required: with no headers at all the reference rejects
        // the first chunk envelope (headers encode as a JSON list) with a 500.
        '/output' => $response->header('content-type', 'text/plain')->streamOutput(static function (): void {
            for ($i = 0; $i < 4; $i++) {
                echo "line {$i}\n";
            }
        }),
        '/sse' => $response->sse(['first', ['n' => 2]]),
        default => $response->status(404)->send('not found'),
    };
})->listen($port);
