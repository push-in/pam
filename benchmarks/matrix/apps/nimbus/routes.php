<?php

declare(strict_types=1);

use App\BenchController;
use Nimbus\RouteRegistrar;

/** @var RouteRegistrar $router */

$router->get('plaintext', [BenchController::class, 'plaintext']);
$router->get('json', [BenchController::class, 'json']);
$router->get('db', [BenchController::class, 'db']);
$router->get('queries', [BenchController::class, 'queries']);
$router->get('fortunes', [BenchController::class, 'fortunes']);
$router->get('session', [BenchController::class, 'session']);
$router->post('upload', [BenchController::class, 'upload']);
$router->get('_runtime', [BenchController::class, 'runtime']);
