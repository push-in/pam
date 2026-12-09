<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

$port = (int) (getenv('PAM_PORT') ?: 3000);

Server::create(static function (Request $request, Response $response): Response {
    if ($request->path === '/sleep') {
        $ms = (int) $request->getQuery('ms', '100');
        $start = hrtime(true);
        \Pam\Async\delay($ms / 1000);
        $elapsed = (hrtime(true) - $start) / 1e6;
        return $response->json([
            'slept' => $ms,
            'resumed' => true,
            'atLeast' => $elapsed >= $ms * 0.9,
        ]);
    }
    if ($request->path === '/sleep-twice') {
        \Pam\Async\delay(0.02);
        $a = 'a';
        \Pam\Async\delay(0.02);
        return $response->send($a . 'b');
    }
    return $response->status(404)->send('not found');
})->listen($port);
