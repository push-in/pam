<?php

// PAM: pam-leaf, as `vendor/bin/pam-leaf start` runs it: that command gives
// `pam start` the package's worker script with LEAF_WORKER=1 and the entry
// script in the environment. LEAF_WORKER must be set before Composer's
// autoloader runs, which PAM loads before this script, so it comes from
// server.env (README.md); the entry script and the address the matrix gives
// `pam start` (PAM_HOST, PAM_PORT) are set here, as `--host`/`--port` would.

$_SERVER['PAM_LEAF_ENTRY'] = __DIR__.'/app.php';
$_SERVER['PAM_LEAF_HOST'] = getenv('PAM_HOST') ?: '127.0.0.1';
$_SERVER['PAM_LEAF_PORT'] = getenv('PAM_PORT') ?: '8000';

require __DIR__.'/vendor/pushinbr/pam-leaf/bin/pam-leaf-worker.php';
