<?php

declare(strict_types=1);

use Pam\Http\Psr7\Factory;
use Pam\Http\Psr15\Pipeline;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

require dirname(__DIR__) . '/vendor/autoload.php';

// Any PHP error, deprecations included, fails the run (the PHPUnit suites use
// failOnDeprecation for the same purpose).
error_reporting(E_ALL);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if ((error_reporting() & $severity) === 0) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

$factory = new Factory();
$request = $factory->createServerRequest('GET', 'https://example.test/users/42');
$handler = new class($factory) implements RequestHandlerInterface {
    public function __construct(private readonly Factory $factory)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return $this->factory->createResponse(204)->withHeader('x-path', $request->getUri()->getPath());
    }
};

$response = (new Pipeline($handler))->handle($request);
if ($response->getStatusCode() !== 204 || $response->getHeaderLine('x-path') !== '/users/42') {
    throw new RuntimeException('PSR-7/15 interoperability smoke failed.');
}

fwrite(STDOUT, "pam-http-psr-ok\n");
