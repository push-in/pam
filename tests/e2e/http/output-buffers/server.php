<?php

declare(strict_types=1);

use Pam\Http\Response;
use Pam\Http\Server;

$port = (int) (getenv('PAM_PORT') ?: 3000);

// Output written by the handler: buffers the application opens, closes below
// the runtime's own capture buffer (Symfony's and Leaf's Response::send()
// outside the CLI SAPI) or keeps open across a suspension of the request.
Server::createNative(static function (Response $response): Response {
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    $wait = static fn () => \Pam\Async\delay(((int) ($_GET['ms'] ?? 20)) / 1000);

    switch ($path) {
        case '/level':
            echo 'level=' . ob_get_level();
            break;
        case '/flush-all':
            // Response::send() of Symfony and Leaf when PHP_SAPI is not 'cli'.
            echo ($_GET['mode'] ?? '') === 'flush' ? 'flushed-body' : 'kept-body';
            if (($_GET['mode'] ?? '') === 'flush') {
                while (ob_get_level() > 0) {
                    ob_end_flush();
                }
            }
            break;
        case '/clean-all':
            echo 'discarded;';
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            echo 'after-clean';
            break;
        case '/flush-then-buffer':
            echo 'one;';
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            echo 'two;';
            ob_start();
            echo 'three';
            break;
        case '/flush-then-wait':
            echo 'before;';
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            $wait();
            echo 'after';
            break;
        case '/wait':
            $level = ob_get_level();
            ob_start();
            echo 'pre-wait;';
            $wait();
            $now = ob_get_level();
            $got = $now > $level ? ob_get_clean() : '(buffer gone)';
            echo "level-before=$level after=$now got=" . var_export($got, true);
            break;
        case '/wait-then-write':
            ob_start();
            $wait();
            echo 'x';
            $got = ob_get_clean();
            echo 'got=' . var_export($got, true);
            break;
        case '/wait-handler':
            // The handler survives the suspension, not only its contents.
            ob_start(static fn (string $buffer): string => strtoupper($buffer));
            echo 'a;';
            $wait();
            echo 'b;';
            ob_end_flush();
            echo 'c';
            break;
        case '/wait-nested':
            $base = ob_get_level();
            ob_start();
            echo 'outer;';
            ob_start(static fn (string $buffer): string => "[$buffer]");
            echo 'inner';
            $wait();
            ob_end_flush();
            $outer = ob_get_clean();
            echo 'levels=' . (ob_get_level() - $base) . ' ' . $outer;
            break;
        case '/isolated':
            // Two of these run at once on one worker: each must read back only its own buffer.
            $id = (string) ($_GET['id'] ?? '');
            ob_start();
            echo "$id-start;";
            $wait();
            echo "$id-end";
            $mine = ob_get_clean();
            echo "$id:[$mine]";
            break;
        default:
            $response->status(404);
            echo 'not found';
    }

    return $response;
})->listen($port, '127.0.0.1', ['maxConcurrentRequests' => 2]);
