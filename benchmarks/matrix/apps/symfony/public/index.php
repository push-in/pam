<?php

// Symfony's front controller (symfony/skeleton): PHP-FPM runs it for every request.

use App\Kernel;

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

return static fn (array $context): Kernel => new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']);
