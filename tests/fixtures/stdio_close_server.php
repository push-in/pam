<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

// Board #418: a script's fclose(STDOUT) closes fd 1, like php-cli. The server it then
// starts gets /dev/null there, and a handler's fclose(STDOUT) leaves the worker's fd 1 alone.
if (getenv('PAM_TEST_CLOSE_AT_BOOT') === '1') {
    fclose(STDOUT);
}

Server::create(static function (Request $request, Response $response): Response {
    if ($request->path === '/close' && is_resource(STDOUT)) {
        fclose(STDOUT);
    }
    // Linux (the contracts' runner): what fd 1 and 2 of the serving process are.
    return $response->json(['fd1' => @readlink('/proc/self/fd/1'), 'fd2' => @readlink('/proc/self/fd/2')]);
})->listen((int) getenv('PAM_TEST_PORT'));
