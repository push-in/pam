<?php

declare(strict_types=1);

use App\Controllers\PingController;
use Nimbus\RouteRegistrar;

/** @var RouteRegistrar $router */

$router->get('api/ping', [PingController::class, 'show']);
