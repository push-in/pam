<?php
// "helper.php" is not in the cwd: PHP must fall back to the script directory.
require 'helper.php';
require __DIR__ . '/lib/util.php';
echo helper(), " ", util(), "\n";
echo basename(getcwd()) === 'app' ? "cwd is script dir\n" : "cwd is case dir\n";
