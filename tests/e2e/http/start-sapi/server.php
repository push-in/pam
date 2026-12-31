<?php

declare(strict_types=1);

use Pam\Http\Server;

// A pam start worker is a web server SAPI of its own, `pam` (as FrankenPHP
// is `frankenphp`), with OPcache and, where PHP has it, the tracing JIT,
// as under `embed`.
// Frameworks treat `embed` like `cli` and never flush() a streamed response
// there. What a worker runs stays a script.
Server::createNative(static function (): void {
    switch (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH)) {
        case '/sapi':
            $status = opcache_get_status(false);
            // A PHP built without the JIT (the macOS targets today) has no
            // opcache.jit setting; there the worker only needs OPcache.
            $jit = ini_get('opcache.jit');
            echo json_encode([
                PHP_SAPI,
                php_sapi_name(),
                $status['opcache_enabled'] ?? null,
                $jit === false || ($jit === 'tracing' && ($status['jit']['on'] ?? null) === true),
            ]);
            return;
        case '/children':
            // `pam -r` and `pam script.php` from a request: neither is a worker.
            $pam = escapeshellarg(PHP_BINARY);
            echo json_encode([
                trim((string) shell_exec($pam . ' -r ' . escapeshellarg(
                    'echo PHP_SAPI, getenv("PAM_WORKER") === false ? " unset" : " set";',
                ))),
                trim((string) shell_exec($pam . ' ' . escapeshellarg(__DIR__ . '/probe.php'))),
            ]);
            return;
        default:
            http_response_code(404);
    }
})->listen((int) (getenv('PAM_PORT') ?: 3000));
