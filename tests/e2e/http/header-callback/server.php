<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

// header_register_callback() in a worker, as under PHP-FPM: the callback a
// request registers runs once, before its headers leave, and only for it
// (push-in/pam-team#1439). Nothing is registered at boot here.

$port = (int) (getenv('PAM_PORT') ?: 3000);
$runs = 0;
$register = static function (string $name) use (&$runs): bool {
    return header_register_callback(static function () use ($name, &$runs): void {
        $runs++;
        header('X-Callback-From: ' . $name);
    });
};

Server::create(static function (Request $request, Response $response) use (&$runs, $register): Response {
    switch ($request->path) {
        case '/register':
            header('X-Registered: ' . var_export($register('register'), true));
            return $response->send('register');
        case '/plain':
            return $response->send('plain');
        case '/runs':
            return $response->send((string) $runs);
        case '/sees-handler-headers':
            // It runs after the handler: the headers the handler set are there.
            header_register_callback(static function (): void {
                header('X-Seen: ' . (in_array('X-Handler: 1', headers_list(), true) ? 'handler' : 'nothing'));
            });
            header('X-Handler: 1');
            return $response->send('seen');
        case '/replaced':
            // A second registration replaces the first, which never runs.
            $register('first');
            $register('second');
            return $response->send('replaced');
        case '/removes':
            // header_remove() inside it applies to the response, as under PHP-FPM.
            header('X-Doomed: 1');
            header_register_callback(static function (): void {
                header_remove('X-Doomed');
            });
            return $response->send('removes');
        case '/throws':
            header_register_callback(static function (): void {
                throw new RuntimeException('header callback failed');
            });
            return $response->send('never sent');
        case '/stream':
            // Streamed: it runs once, before the first chunk.
            $register('stream');
            return $response->header('content-type', 'text/plain')->streamOutput(static function () use (&$runs): void {
                echo "runs before the first chunk: {$runs}\n";
                ob_flush(); // the first chunk
                echo "runs after it: {$runs}\n";
            });
        case '/register-wait':
            // Registers, then stays suspended while other requests run.
            $register((string) $request->getQuery('name', 'wait'));
            \Pam\Async\delay((int) $request->getQuery('ms', '500') / 1000);
            return $response->send('waited');
    }
    return $response->status(404)->send('not found');
})->listen($port);
