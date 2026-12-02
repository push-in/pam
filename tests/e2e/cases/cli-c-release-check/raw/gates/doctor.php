<?php
echo "doctor gate: ", implode(" ", array_slice($argv, 1)), " color=", getenv("PAM_COLOR"), "\n";
