<?php
echo "bundle ", implode(",", array_slice($argv, 1)), "\n";
require __DIR__ . "/../src/greeting.php";
