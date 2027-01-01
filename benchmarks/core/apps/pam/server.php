<?php

declare(strict_types=1);

// PAM's side of benchmarks/core, under `pam start server.php --workers N`.
// GET /plaintext answers 13 bytes from a PHP handler. GET /static/16k.bin
// reads the file on every request: PAM's core has no file server of its own,
// so a file is a PHP response. With CORE_CACHE=1 both routes are cacheable
// and the core's response cache answers them after the first request, without
// PHP: the one path of the core that answers a fixed response from C. With
// CORE_TLS_CERT and CORE_TLS_KEY (run.sh with SCHEME=https) it listens with TLS.

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

$port = (int) (getenv('PAM_PORT') ?: 3000);
$file = (string) getenv('CORE_STATIC_DIR') . '/16k.bin';
$cache = getenv('CORE_CACHE') === '1';
$options = ['responseCache' => $cache];
if (getenv('CORE_TLS_CERT') !== false) {
    $options['tlsCert'] = getenv('CORE_TLS_CERT');
    $options['tlsKey'] = getenv('CORE_TLS_KEY');
}

Server::create(static function (Request $request, Response $response) use ($file, $cache): Response {
    if ($cache) {
        $response->header('Cache-Control', 'public, s-maxage=3600');
    }
    return match ($request->path) {
        '/plaintext' => $response->header('Content-Type', 'text/plain')->send('Hello, World!'),
        '/static/16k.bin' => $response->header('Content-Type', 'application/octet-stream')->send((string) file_get_contents($file)),
        default => $response->status(404)->send(''),
    };
})->listen($port, '127.0.0.1', $options);
