<?php

// `cache:warmup` for the prod environment with whatever PHP runs it. bin/console
// goes through vendor/autoload_runtime.php, which returns at once under a PHP
// that has loaded the project's autoloader already (PAM does, before any
// script), so the harness warms the cache through the console application here.

declare(strict_types=1);

use App\Kernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;

require_once dirname(__DIR__).'/vendor/autoload.php';

$application = new Application(new Kernel('prod', false));
$application->setAutoExit(false);

exit($application->run(new ArrayInput(['command' => 'cache:warmup', '--no-interaction' => true])));
