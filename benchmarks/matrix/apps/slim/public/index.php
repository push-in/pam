<?php

declare(strict_types=1);

// PHP-FPM: Slim's own front controller, the application built on every request.

require __DIR__ . '/../vendor/autoload.php';

PamBench\Slim\routes(Slim\Factory\AppFactory::create())->run();
