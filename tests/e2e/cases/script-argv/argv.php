<?php
echo $argc, "\n";
echo json_encode($argv, JSON_UNESCAPED_SLASHES), "\n";
echo json_encode($_SERVER['argv'], JSON_UNESCAPED_SLASHES), "\n";
echo $_SERVER['argc'], "\n";
