<?php

declare(strict_types=1);

use Pam\Http\Response;
use Pam\Http\Server;

// PAM reads mb_regex_encoding() at the worker's first request and puts it back
// after a request that changed it. PHP 8.6 deprecates the function: those
// calls are PAM's, not the script's, so they print nothing before the first
// response's headers and leave nothing in error_get_last(); a call from the
// script still gets PHP's deprecation.
$port = (int) (getenv('PAM_PORT') ?: 3000);
ini_set('display_errors', '1');
// Session files in the case's temporary copy, so that every run starts empty.
ini_set('session.save_path', __DIR__);
$regex = function_exists('mb_regex_encoding');
$first = null;

Server::createNative(static function (Response $response) use ($regex, &$first): Response {
    $headersSent = headers_sent();
    $lastError = error_get_last()['message'] ?? 'none';
    $session = session_start();
    $encoding = $regex ? @mb_regex_encoding() : 'none';
    $first ??= ['headers' => $headersSent, 'error' => $lastError, 'session' => $session, 'encoding' => $encoding];
    $response = $response->header('Content-Type', 'text/plain');
    switch (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH)) {
        case '/first':
            return $response->send(sprintf(
                "headers sent: %s\nlast error: %s\nsession: %s\n",
                var_export($first['headers'], true),
                $first['error'],
                var_export($first['session'], true),
            ));
        case '/set':
            if (!$regex) {
                return $response->send("set: true\nscript deprecation: as PHP\n");
            }
            error_clear_last();
            $set = @mb_regex_encoding($encoding === 'EUC-JP' ? 'UTF-8' : 'EUC-JP');
            $deprecated = str_contains(error_get_last()['message'] ?? '', 'mb_regex_encoding() is deprecated');
            return $response->send(sprintf(
                "set: %s\nscript deprecation: %s\n",
                var_export($set, true),
                $deprecated === (PHP_VERSION_ID >= 80600) ? 'as PHP' : 'differs',
            ));
        default:
            return $response->send(sprintf(
                "encoding: %s\nlast error: %s\n",
                $encoding === $first['encoding'] ? 'boot' : $encoding,
                $lastError,
            ));
    }
})->listen($port);
