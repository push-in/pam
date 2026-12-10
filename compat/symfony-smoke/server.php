<?php

declare(strict_types=1);

// Serves the kernel the way an application would on Pam: built once, and
// booted before the first request unless PAM_SMOKE_BOOT=lazy.
use PamSymfonySmoke\Kernel;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

require __DIR__ . '/vendor/autoload.php';

$kernel = new Kernel((string) (getenv('APP_ENV') ?: 'prod'), (bool) getenv('APP_DEBUG'));
if (getenv('PAM_SMOKE_BOOT') !== 'lazy') {
    $kernel->boot();
}

\Pam\Http\Server::create(static function (\Pam\Http\Request $request, \Pam\Http\Response $response) use ($kernel): \Pam\Http\Response {
    $symfonyRequest = SymfonyRequest::createFromGlobals();
    $symfonyResponse = $kernel->handle($symfonyRequest);
    $response->status($symfonyResponse->getStatusCode());
    foreach ($symfonyResponse->headers->allPreserveCaseWithoutCookies() as $name => $values) {
        foreach ($values as $value) {
            $response->header((string) $name, (string) $value);
        }
    }
    $response->send((string) $symfonyResponse->getContent());
    $kernel->terminate($symfonyRequest, $symfonyResponse);

    return $response;
})->listen((int) (getenv('PAM_PORT') ?: 8080));
