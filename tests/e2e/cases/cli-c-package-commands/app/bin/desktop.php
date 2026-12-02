<?php
echo "desktop script: ", implode(" ", array_slice($argv, 1)), " binary=", getenv("PAM_BINARY") ? "set" : "unset", "\n";
