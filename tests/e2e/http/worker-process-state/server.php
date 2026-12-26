<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

// Process state a request changes ends with it, back to what the bootstrap
// left (push-in/pam-team#1241). What the bootstrap set stays: a Dotenv
// PutenvAdapter's variables, a framework's error handler.
putenv('WORKER_BOOT_ENV=boot');
$_ENV['WORKER_BOOT_ENV'] = 'boot';
set_error_handler(static fn (): bool => false);
$bootHandler = set_error_handler(null);
restore_error_handler();
libxml_use_internal_errors(true);

$port = (int) (getenv('PAM_PORT') ?: 3000);
$bootDirectory = getcwd();
$otherDirectory = sys_get_temp_dir();
$state = static fn (): array => [
    'env' => getenv('WORKER_BOOT_ENV'),
    'request_env' => getenv('WORKER_REQUEST_ENV'),
    '_env' => $_ENV['WORKER_BOOT_ENV'] ?? null,
    '_env_request' => $_ENV['WORKER_REQUEST_ENV'] ?? null,
    'cwd' => getcwd(),
    'umask' => umask(),
    'libxml_errors' => count(libxml_get_errors()),
    'internal_errors' => libxml_use_internal_errors(),
];
$boot = $state();
if ($bootDirectory === $otherDirectory) {
    throw new RuntimeException('the worker already runs in ' . $otherDirectory);
}

// The first five mt_rand() of seed 42, from an engine of its own.
$seed42 = (static function (): array {
    $engine = new Random\Engine\Mt19937(42);
    $draws = [];
    for ($index = 0; $index < 5; $index++) {
        $draws[] = unpack('V', $engine->generate())[1] >> 1;
    }
    return $draws;
})();

$handlerIsBoot = static function () use ($bootHandler): bool {
    $current = set_error_handler(null);
    restore_error_handler();
    return $current === $bootHandler;
};
$change = static function () use ($otherDirectory): void {
    putenv('WORKER_BOOT_ENV=request');
    putenv('WORKER_REQUEST_ENV=request');
    $_ENV['WORKER_BOOT_ENV'] = 'request';
    $_ENV['WORKER_REQUEST_ENV'] = 'request';
    chdir($otherDirectory);
    umask(0o077);
    set_error_handler(static fn (): bool => true);
    simplexml_load_string('<not-closed>');
};
$show = static fn (Response $response): Response => $response->json([
    'boot' => $state() === $boot,
    'handler' => $handlerIsBoot(),
]);

Server::create(static function (Request $request, Response $response) use ($show, $change, $state, $boot, $seed42): Response {
    switch ($request->path) {
        case '/show':
            return $show($response);
        case '/set':
            $change();
            return $show($response);
        case '/set-wait':
            // change the state, then stay suspended while other requests run
            $change();
            \Pam\Async\delay((int) $request->getQuery('ms', '500') / 1000);
            return $show($response);
        case '/seed':
            mt_srand(42);
            return $response->json(['seeded' => true]);
        case '/draw':
            $draws = [];
            for ($index = 0; $index < 5; $index++) {
                $draws[] = mt_rand();
            }
            return $response->json(['seed42' => $draws === $seed42]);
        case '/seed42-check':
            // the oracle of /draw: a seeded generator gives exactly $seed42
            mt_srand(42);
            $draws = [];
            for ($index = 0; $index < 5; $index++) {
                $draws[] = mt_rand();
            }
            return $response->json(['seed42' => $draws === $seed42]);
    }
    return $response->status(404)->send('not found');
})->listen($port);
