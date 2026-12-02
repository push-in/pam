<?php
echo "test gate: ", implode(" ", array_slice($argv, 1)), "\n";
fwrite(STDERR, "test gate diagnostics on stderr\n");
