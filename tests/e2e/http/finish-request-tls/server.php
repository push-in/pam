<?php

declare(strict_types=1);

use Pam\Http\Response;
use Pam\Http\Server;

$port = (int) (getenv('PAM_PORT') ?: 3000);

// fastcgi_finish_request() over TLS: HTTP/1.1, HTTP/2 (ALPN) and HTTP/3.
final class FinishLog
{
    /** @var list<string> */
    public static array $entries = [];
}

Server::createNative(static function (Response $response): void {
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    $ms = (int) ($_GET['ms'] ?? 0);
    $tag = (string) ($_GET['tag'] ?? '');

    switch ($path) {
        case '/':
            echo 'ok';
            return;
        case '/log':
            echo implode("\n", FinishLog::$entries);
            FinishLog::$entries = [];
            return;
        case '/basic':
            header('x-finish: yes');
            http_response_code(201);
            echo 'ok';
            fastcgi_finish_request();
            echo 'dropped';
            usleep($ms * 1000);
            FinishLog::$entries[] = "basic {$tag} {$_SERVER['SERVER_PROTOCOL']}";
            return;
        case '/stream':
            $response->writeChunk('chunk;');
            echo 'tail';
            fastcgi_finish_request();
            usleep($ms * 1000);
            FinishLog::$entries[] = "stream {$tag}";
            return;
        case '/body':
            echo 'got ' . strlen((string) file_get_contents('php://input'));
            fastcgi_finish_request();
            usleep($ms * 1000);
            FinishLog::$entries[] = "body {$tag} " . file_get_contents('php://input');
            return;
        default:
            http_response_code(404);
            echo 'not found';
    }
})->listen($port, '127.0.0.1', [
    'tlsCert' => __DIR__ . '/cert.pem',
    'tlsKey' => __DIR__ . '/key.pem',
]);
