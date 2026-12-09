<?php

declare(strict_types=1);

// PAM's Laravel front controller (c/cli/templates/laravel/pam.php).

use Pam\Laravel\Application;

$app = Application::boot(__DIR__);
$app->listen(
    port: (int) (getenv('PAM_PORT') ?: 3000),
    host: '127.0.0.1',
    options: [
        'maxConcurrentRequests' => 1,
        'responseStreamQueueCapacity' => 16,
        'maxResponseBytes' => 256 * 1024 * 1024,
        'maxResponseChunkBytes' => 1024 * 1024,
        'exposeErrors' => false,
    ],
);
