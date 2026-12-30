<?php

// FrankenPHP worker mode through Laravel Octane: what `php artisan
// octane:frankenphp` runs, the worker script Octane publishes in public/
// (vendor/laravel/octane/src/Commands/stubs/frankenphp-worker.php) with the
// paths of this app.

$_SERVER['APP_BASE_PATH'] = __DIR__;
$_SERVER['APP_PUBLIC_PATH'] = __DIR__.'/public';

require __DIR__.'/vendor/laravel/octane/bin/frankenphp-worker.php';
