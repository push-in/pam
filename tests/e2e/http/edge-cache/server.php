<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

$port = (int) (getenv('PAM_PORT') ?: 3000);

// Edge page cache: hits, misses, stale-while-revalidate, Vary, credentials,
// conditional requests, compression and purges. Each path counts its PHP
// executions, so a body tells whether PHP ran.
Server::create(static function (Request $request, Response $response): mixed {
    static $counts = [];
    $path = $request->path;
    $n = $counts[$path] = ($counts[$path] ?? 0) + 1;
    $public = 'public, s-maxage=60';
    return match ($path) {
        '/page' => $response
            ->header('Cache-Control', $public)
            ->header('Content-Type', 'text/html')
            ->header('X-Pam-Cache-Tags', 'pages, page:1')
            ->send("page $n"),
        '/vary' => $response
            ->header('Cache-Control', $public)
            ->header('Vary', 'Accept-Language')
            ->send('lang ' . ($request->getHeader('accept-language') ?? '-') . " $n"),
        '/stale' => $response
            ->header('Cache-Control', 'public, s-maxage=1, stale-while-revalidate=30')
            ->send("stale $n"),
        '/private' => $response->header('Cache-Control', 'private, max-age=60')->send("private $n"),
        '/set-cookie' => $response
            ->header('Cache-Control', $public)
            ->header('Set-Cookie', 'session=abc')
            ->send("cookie $n"),
        '/big' => $response
            ->header('Cache-Control', $public)
            ->header('Content-Type', 'text/plain; charset=utf-8')
            ->send(str_repeat('compressible edge page ', 100)),
        '/purge-php' => $response->send((string) pam_cache_purge(['pages'])),
        default => $response->send("plain $n"),
    };
})->listen($port, '127.0.0.1', [
    'responseCache' => true,
    'responseCacheIgnoredQueryParams' => ['utm_*'],
    'responseCachePurgePath' => '/_pam/purge',
    'responseCachePurgeSecret' => 'edge-cache-e2e-secret-0123456789abcdef',
]);
