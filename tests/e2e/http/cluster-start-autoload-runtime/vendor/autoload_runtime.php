<?php

// The guard vendor/autoload_runtime.php from symfony/runtime starts with: with
// the autoloader already loaded (a preload), it returns and nothing is served.
if (true === (require_once __DIR__.'/autoload.php') || empty($_SERVER['SCRIPT_FILENAME'])) {
    return;
}

$app = require $_SERVER['SCRIPT_FILENAME'];

exit($app()->run());
