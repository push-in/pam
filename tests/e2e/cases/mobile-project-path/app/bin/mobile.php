<?php
// The project named on the command line runs its own `mobile`, with the path made absolute.
echo "mobile:", implode(",", array_slice($argv, 1)), "\n";
