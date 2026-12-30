<?php

// PAM, in one of two ways (SYMFONY_PAM, read when the worker starts):
//
// - "package" (the default): pam-symfony-runtime, as `vendor/bin/pam-symfony
//   start` runs it. That command gives `pam start` the package's worker script
//   with the project and the front controller in the environment; the matrix
//   runs `pam start pam.php`, so this file sets the same two values and runs
//   that script.
// - "runner": symfony/runtime's own PamWorkerRunner (a symfony/runtime that
//   has it, see SYMFONY_RUNTIME_SRC in README.md, and a pam with
//   pam_handle_requests()). This is what Symfony's generated runtime autoloader
//   does for public/index.php. PAM may have loaded the project's Composer
//   autoloader before this script, and that autoloader then returns at once,
//   so its steps are here.
//
// Either way each worker boots the kernel once.

declare(strict_types=1);

use Symfony\Component\Runtime\SymfonyRuntime;

if ((getenv('SYMFONY_PAM') ?: 'package') === 'package') {
    $_SERVER['PAM_SYMFONY_PROJECT_DIR'] = __DIR__;
    $_SERVER['PAM_SYMFONY_FRONT_CONTROLLER'] = __DIR__.'/public/index.php';

    require __DIR__.'/vendor/pushinbr/pam-symfony-runtime/bin/pam-symfony-worker.php';
}
if (getenv('SYMFONY_PAM') !== 'runner') {
    fwrite(STDERR, "pam.php: SYMFONY_PAM must be package or runner\n");
    exit(64);
}

require_once __DIR__.'/vendor/autoload.php';
if (!class_exists(Symfony\Component\Runtime\Runner\PamWorkerRunner::class)) {
    fwrite(STDERR, "pam.php: this symfony/runtime has no PamWorkerRunner; install one with SYMFONY_RUNTIME_SRC (README.md)\n");
    exit(64);
}

$_SERVER['SCRIPT_FILENAME'] = __DIR__.'/public/index.php';
$app = require $_SERVER['SCRIPT_FILENAME'];
$runtime = new SymfonyRuntime(['env' => 'prod', 'disable_dotenv' => true, 'project_dir' => __DIR__]);
[$app, $arguments] = $runtime->getResolver($app)->resolve();

exit($runtime->getRunner($app(...$arguments))->run());
