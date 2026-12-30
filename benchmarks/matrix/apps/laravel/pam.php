<?php

// PAM through Laravel Octane: what `php artisan octane:start --server=pam`
// runs, pam-octane's worker script under `pam start`. That command gives the
// script the base path and the address in the environment; the matrix runs
// `pam start pam.php`, so this file sets the same values (from the PAM_HOST and
// PAM_PORT the matrix gives `pam start`) and runs that script. Worker recycling
// is off on both Octane servers (README.md).

$_SERVER['APP_BASE_PATH'] = __DIR__;
$_SERVER['OCTANE_HOST'] = getenv('PAM_HOST') ?: '127.0.0.1';
$_SERVER['OCTANE_PORT'] = getenv('PAM_PORT') ?: '8000';

require __DIR__.'/vendor/pushinbr/pam-octane/bin/pam-octane-worker.php';
