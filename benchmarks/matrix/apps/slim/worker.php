<?php

declare(strict_types=1);

// FrankenPHP worker mode: the application built once per worker, then
// frankenphp_handle_request() for every request (https://frankenphp.dev/docs/worker/).

require __DIR__ . '/vendor/autoload.php';

ignore_user_abort(true);
$app = PamBench\Slim\routes(Slim\Factory\AppFactory::create());
$handler = static function () use ($app): void {
    $app->run();
};
while (frankenphp_handle_request($handler)) {
    gc_collect_cycles();
}
