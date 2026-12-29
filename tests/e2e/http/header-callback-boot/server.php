<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

// A header_register_callback() callback registered at boot runs for every
// request, once, as the front controller's does under PHP-FPM; a request
// that registers its own replaces it only for itself (push-in/pam-team#1439).

$port = (int) (getenv('PAM_PORT') ?: 3000);
$runs = 0;
$registered = header_register_callback(static function () use (&$runs): void {
    $runs++;
    header('X-Boot-Callback: ' . $runs);
});

Server::create(static function (Request $request, Response $response) use (&$runs, $registered): Response {
    switch ($request->path) {
        case '/plain':
            return $response->send($registered ? 'registered at boot' : 'not registered');
        case '/runs':
            // the callback still runs for this response: the count is the one before it
            return $response->send((string) $runs);
        case '/own':
            header_register_callback(static function (): void {
                header('X-Own-Callback: yes');
            });
            return $response->send('own');
        case '/wait':
            \Pam\Async\delay((int) $request->getQuery('ms', '500') / 1000);
            return $response->send('waited');
        case '/stream':
            return $response->header('content-type', 'text/plain')->streamOutput(static function () use (&$runs): void {
                echo "before: {$runs}\n";
                ob_flush(); // the first chunk: the boot callback runs here
                \Pam\Async\delay(0.05);
                echo "after: {$runs}\n";
            });
    }
    return $response->status(404)->send('not found');
})->listen($port);
