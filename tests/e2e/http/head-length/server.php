<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

$port = (int) (getenv('PAM_PORT') ?: 3000);

// HEAD and Content-Length (RFC 9110 8.6, push-in/pam-team#63): a HEAD
// response carries the GET body's size or no Content-Length at all.
Server::create(static function (Request $request, Response $response): Response {
    $head = $request->method === 'HEAD';
    return match ($request->path) {
        // the plain server: PHP sends the body and the server drops it
        '/plain' => $response->send('eighteen byte body'),
        // a framework that empties the body for HEAD (Symfony's prepare(), Nimbus)
        '/emptied' => $response->send($head ? '' : 'eighteen byte body'),
        // ... and one that also declares the GET body's length
        '/declared' => $head
            ? $response->header('Content-Length', '18')->send('')
            : $response->send('eighteen byte body'),
        // a GET body that is really empty
        '/nothing' => $response->send(''),
        default => $response->status(404)->send('not found'),
    };
})->listen($port, '127.0.0.1');
