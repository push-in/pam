<?php

declare(strict_types=1);

use Nimbus\App;

$root = dirname(__DIR__);

$app = new App();
$app->routes($root . '/routes.php');

return $app;
