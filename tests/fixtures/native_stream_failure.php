<?php

declare(strict_types=1);

use Pam\Http\Response;
use Pam\Http\Server;

/**
 * A native handler that fails after its response started (board #1477): the
 * server cuts the response instead of appending an error body to it.
 */
Server::createNative(static function (Response $response): void {
    switch (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH)) {
        case '/chunked-throw':
            $response->header('content-type', 'text/event-stream');
            $response->writeChunk("data: 1\n\n");
            throw new \RuntimeException('failed in the stream');
        case '/length-throw':
            $response->header('content-length', '100');
            $response->writeChunk('partial');
            throw new \RuntimeException('failed in the body');
        case '/flush-error':
            echo "data: 1\n\n";
            flush();
            pam_contract_undefined_function();
            return;
        case '/before-throw':
            echo 'dropped';
            throw new \RuntimeException('failed before the body');
        default:
            echo 'ok';
    }
})->listen((int) getenv('PAM_TEST_PORT'));
