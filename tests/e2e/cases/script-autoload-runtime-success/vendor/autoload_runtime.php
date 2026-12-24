<?php

// The guard vendor/autoload_runtime.php from symfony/runtime starts with
// (board #1117): with the autoloader already loaded it returns, and the front
// controller that required it only returns its closure.
if (true === (require_once __DIR__.'/autoload.php') || empty($_SERVER['SCRIPT_FILENAME'])) {
    return;
}

$app = require $_SERVER['SCRIPT_FILENAME'];

exit($app(['argv' => $_SERVER['argv']]));
