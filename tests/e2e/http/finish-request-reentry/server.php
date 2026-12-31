<?php

declare(strict_types=1);

use Pam\Http\Response;
use Pam\Http\Server;

$port = (int) (getenv('PAM_PORT') ?: 3000);

// fastcgi_finish_request() writes the response from the PHP call. What the
// write sets off on the connection (a pipelined metrics scrape answered by the
// server, the cancellation of the other streams of a connection that is gone)
// must not enter PHP inside that call: a nested entry drops the call's bailout
// address, and the fatal error each route ends with would kill the worker
// instead of letting it drain.
Server::createNative(static function (Response $response): ?Response {
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

    switch ($path) {
        case '/parked':
            \Pam\Async\delay(10);
            echo 'resumed';
            return null;
        case '/resumed-then-fail':
            // A resumed call (not the parse loop's dispatch) writes the response.
            \Pam\Async\delay(0.05);
            echo 'answered';
            fastcgi_finish_request();
            usleep(100000);
            break;
        case '/busy-then-fail':
            // Busy before the response, so the client's reset arrives first.
            $until = microtime(true) + 0.6;
            while (microtime(true) < $until) {
            }
            echo 'late';
            fastcgi_finish_request();
            break;
        default:
            echo 'ok';
            return null;
    }
    // E_USER_ERROR is deprecated since PHP 8.4, and is still a fatal error (a bailout).
    @trigger_error('fatal after the response', E_USER_ERROR);
    return null;
})->listen($port, '127.0.0.1', ['metricsPath' => '/_metrics', 'metricsToken' => 'reentry-e2e-token']);
