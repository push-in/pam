<?php

declare(strict_types=1);

// PAM: the Slim application as the PSR-15 handler of a Nimbus app, as
// https://pamphp.com/packages/psr-frameworks/ shows. Built once per worker.

require __DIR__ . '/vendor/autoload.php';

$slim = PamBench\Slim\routes(Slim\Factory\AppFactory::create(new Pam\Http\Psr7\Factory()));

$app = new Nimbus\App();
$app->handler($slim);
$app->listen((int) (getenv('PAM_PORT') ?: 3000), (string) (getenv('PAM_HOST') ?: '127.0.0.1'));
