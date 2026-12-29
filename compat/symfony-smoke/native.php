<?php

declare(strict_types=1);

// The kernel on Pam's native handler, as a symfony/runtime runner serves it:
// Request::createFromGlobals(), Response::send() (header(), echo and
// fastcgi_finish_request()), then kernel.terminate after the client has the
// response.
use PamSymfonySmoke\Kernel;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

require __DIR__ . '/vendor/autoload.php';

$kernel = new Kernel((string) (getenv('APP_ENV') ?: 'prod'), (bool) getenv('APP_DEBUG'));
$kernel->boot();

\Pam\Http\Server::createNative(static function () use ($kernel): void {
    $request = SymfonyRequest::createFromGlobals();
    $response = $kernel->handle($request);
    $response->send();
    $kernel->terminate($request, $response);
})->listen((int) (getenv('PAM_PORT') ?: 8080));
