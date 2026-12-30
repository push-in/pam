<?php

// PAM: pam-codeigniter, as `vendor/bin/pam-codeigniter start` runs it: that
// command gives `pam start` the package's worker script with the public
// directory and the address in the environment; the matrix runs
// `pam start pam.php`, so this file sets the same values (from the PAM_HOST
// and PAM_PORT the matrix gives `pam start`) and runs that script.

$_SERVER['PAM_CODEIGNITER_PUBLIC'] = __DIR__.'/public';
$_SERVER['PAM_CODEIGNITER_HOST'] = getenv('PAM_HOST') ?: '127.0.0.1';
$_SERVER['PAM_CODEIGNITER_PORT'] = getenv('PAM_PORT') ?: '8080';

require __DIR__.'/vendor/pushinbr/pam-codeigniter/bin/pam-codeigniter-worker.php';
