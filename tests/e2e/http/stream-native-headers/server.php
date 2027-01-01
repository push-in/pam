<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

// A streamed response sends the headers the handler set with header(),
// setcookie() and http_response_code() with its first chunk, as a buffered
// one does at its end and PHP-FPM at the first flush; from then on
// headers_sent() is true.

$port = (int) (getenv('PAM_PORT') ?: 3000);
// Session files in the case's temporary copy, so that every run starts empty.
ini_set('session.save_path', __DIR__);
// The requests pick their session id; PHP 8.6 turns strict mode on by
// default, which would replace an id the server did not create.
ini_set('session.use_strict_mode', '0');

$native = static function (): void {
    header('X-Direct: 1');
    setcookie('flavour', 'plain');
};

Server::create(static function (Request $request, Response $response) use ($native): Response {
    $text = $response->header('content-type', 'text/plain');
    switch ($request->path) {
        case '/send':
            $native();
            return $text->send('sent');
        case '/output':
            $native();
            return $text->streamOutput(static function (): void {
                echo "output\n";
            });
        case '/stream':
            $native();
            return $response->stream(['a', 'b'], 'text/plain');
        case '/sse':
            $native();
            return $response->sse(['first']);
        case '/stream-created':
            http_response_code(201);
            return $response->stream(['created'], 'text/plain');
        case '/send-status-wins':
            http_response_code(202);
            return $text->status(206)->send('partial');
        case '/stream-status-wins':
            // The rule of a buffered response: a native status other than 200 wins.
            http_response_code(202);
            return $response->status(206)->stream(['partial'], 'text/plain');
        case '/send-response-header':
            header('X-Both: native');
            return $text->header('x-both', 'response')->send('both');
        case '/stream-response-header':
            // Response::header() and header() with one name: both values, as
            // in a buffered response.
            header('X-Both: native');
            return $text->header('x-both', 'response')->streamOutput(static function (): void {
                echo "both\n";
            });
        case '/in-producer':
            // Before the first chunk, header() still counts; after it, the
            // headers are out, as under PHP-FPM after a flush.
            return $text->streamOutput(static function (): void {
                header('X-Early: 1');
                echo 'before: ', var_export(headers_sent(), true), "\n";
                ob_flush(); // the first chunk
                header('X-Late: 1');
                setcookie('late', '1');
                echo 'after: ', var_export(headers_sent(), true), "\n";
            });
        case '/in-producer-wait':
            // The request suspends between chunks; when it resumes, its
            // headers are still sent, and the requests that ran meanwhile
            // started with headers_sent() false.
            return $text->streamOutput(static function () use ($request): void {
                echo "first\n";
                ob_flush();
                \Pam\Async\delay((int) $request->getQuery('ms', '500') / 1000);
                header('X-Late: 1');
                echo 'resumed: ', var_export(headers_sent(), true), "\n";
            });
        case '/callback':
            // The header_register_callback() callback runs before the first chunk.
            header_register_callback(static function (): void {
                header('X-Callback: stream');
            });
            return $response->stream(['callback'], 'text/plain');
        case '/late-callback':
            // Registered once the headers are out: never runs, as under PHP-FPM.
            return $text->streamOutput(static function (): void {
                echo "first\n";
                ob_flush();
                $stored = header_register_callback(static function (): void {
                    header('X-Callback: late');
                });
                echo 'registered: ', var_export($stored, true), "\n";
            });
        case '/session':
            // A native session started before the stream: its cookie goes out
            // with the first chunk, and it is still active, and written, after
            // the request suspends and resumes with its headers sent.
            session_start();
            $_SESSION['visits'] = ($_SESSION['visits'] ?? 0) + 1;
            return $text->streamOutput(static function (): void {
                echo "first\n";
                ob_flush();
                \Pam\Async\delay(0.05);
                $_SESSION['resumed'] = true;
                echo 'visits ', $_SESSION['visits'], ', active ',
                    var_export(session_status() === PHP_SESSION_ACTIVE, true), "\n";
            });
        case '/session-read':
            session_start();
            return $text->send('visits ' . ($_SESSION['visits'] ?? 0) . ', resumed ' . var_export($_SESSION['resumed'] ?? false, true));
        case '/login-stream':
            // A session started by a streamed response is this client's
            // only: the next request without a cookie starts with no id.
            session_start();
            $_SESSION['user'] = 'alice';
            return $response->stream(['streamed'], 'text/plain');
        case '/login-stream-wait':
            // The same while it is suspended between chunks.
            session_start();
            $_SESSION['user'] = 'bob';
            return $text->streamOutput(static function () use ($request): void {
                echo "first\n";
                ob_flush();
                \Pam\Async\delay((int) $request->getQuery('ms', '500') / 1000);
                echo 'user ', $_SESSION['user'] ?? 'none', "\n";
            });
        case '/whoami':
            $before = session_id();
            session_start();
            return $text->send("before '{$before}', user " . ($_SESSION['user'] ?? 'none'));
        case '/headers-sent':
            return $text->send('headers sent: ' . var_export(headers_sent(), true));
    }
    return $response->status(404)->send('not found');
})->listen($port);
