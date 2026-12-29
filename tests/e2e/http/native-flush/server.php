<?php

declare(strict_types=1);

use Pam\Http\Response;
use Pam\Http\Server;

// flush() in a native handler sends what the request printed as a response
// chunk, as under PHP-FPM: the headers leave with the first one, and the
// response is chunked instead of buffered whole (push-in/pam-team#1466).

$port = (int) (getenv('PAM_PORT') ?: 3000);
// Session files in the case's temporary copy, so that every run starts empty.
ini_set('session.save_path', __DIR__);

Server::createNative(static function (Response $response): void {
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    $wait = (int) ($_GET['ms'] ?? 600) * 1000;
    switch ($path) {
        case '/flush':
            // The case of the card: the first byte comes before the wait.
            header('X-Early: 1');
            echo 'a';
            flush();
            usleep($wait);
            echo 'b';
            return;
        case '/no-flush':
            header('Content-Type: text/plain');
            echo 'a';
            usleep(1000);
            echo 'b';
            return;
        case '/status':
            http_response_code(201);
            setcookie('flavour', 'plain');
            header('Content-Type: text/event-stream');
            echo "data: first\n\n";
            flush();
            echo "data: second\n\n";
            flush();
            return;
        case '/late-header':
            echo 'before: ', var_export(headers_sent(), true), "\n";
            flush();
            header('X-Late: 1');
            setcookie('late', '1');
            http_response_code(500);
            echo 'after: ', var_export(headers_sent(), true), "\n";
            return;
        case '/own-buffer':
            // flush() leaves the application's buffers alone, as under PHP-FPM.
            ob_start();
            echo 'buffered';
            flush();
            usleep($wait);
            ob_end_flush();
            return;
        case '/ob-flush':
            // What Symfony's StreamedResponse does: ob_flush() then flush().
            ob_start();
            echo 'a';
            ob_flush();
            flush();
            usleep($wait);
            echo 'b';
            ob_end_flush();
            return;
        case '/ended-buffers':
            // Leaf's Response::send() ends every buffer: the output passes below
            // the runtime's capture buffer, to the SAPI.
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            echo 'a';
            flush();
            usleep($wait);
            echo 'b';
            return;
        case '/wait-then-flush':
            // Output printed before a wait goes out first.
            echo 'a';
            \Pam\Async\delay(0.05);
            echo 'b';
            flush();
            usleep($wait);
            echo 'c';
            return;
        case '/flush-then-wait':
            echo "first\n";
            flush();
            \Pam\Async\delay($wait / 1_000_000);
            header('X-Late: 1');
            echo 'resumed: ', var_export(headers_sent(), true), "\n";
            return;
        case '/empty-flush':
            // Nothing printed yet: flush() sends nothing, header() still counts.
            flush();
            header('X-After: 1');
            echo 'body';
            return;
        case '/login-flush':
            session_start();
            $_SESSION['user'] = 'alice';
            echo "streamed\n";
            flush();
            return;
        case '/login-flush-wait':
            session_start();
            $_SESSION['user'] = 'bob';
            echo "first\n";
            flush();
            \Pam\Async\delay($wait / 1_000_000);
            echo 'user ', $_SESSION['user'] ?? 'none', "\n";
            return;
        case '/whoami':
            $before = session_id();
            session_start();
            echo "before '{$before}', user ", $_SESSION['user'] ?? 'none';
            return;
        case '/headers-sent':
            echo 'headers sent: ', var_export(headers_sent(), true);
            return;
    }
    http_response_code(404);
    echo 'not found';
})->listen($port);
