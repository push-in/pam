<?php
$first = fgets(STDIN);
$rest = stream_get_contents(STDIN);
echo "first=", trim((string) $first), "\n";
echo "rest=", json_encode($rest), "\n";
echo "eof=", var_export(feof(STDIN), true), "\n";
