<?php

// FrankenPHP worker mode, as Symfony documents it: the front controller is the
// worker script, and symfony/runtime picks its FrankenPhpWorkerRunner (it sees
// FRANKENPHP_WORKER), with its defaults. The same code as public/index.php,
// which the Caddyfile of the matrix cannot name as the worker (it runs
// worker.php).

use App\Kernel;

require_once __DIR__.'/vendor/autoload_runtime.php';

return static fn (array $context): Kernel => new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']);
