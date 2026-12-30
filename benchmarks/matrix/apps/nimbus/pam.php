<?php

declare(strict_types=1);

// PAM: the app of `pam init --template api` (index.php + bootstrap/app.php),
// with the benchmark routes. Nimbus runs on the PAM runtime only, so this app
// has no entry for the other servers.

require __DIR__ . '/vendor/autoload.php';

$app = new Nimbus\App();
$app->routes(__DIR__ . '/routes.php');
$app->listen((int) (getenv('PAM_PORT') ?: 3000), (string) (getenv('PAM_HOST') ?: '127.0.0.1'));
