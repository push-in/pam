<?php
echo "desktop script: ", implode(" ", array_slice($argv, 1)), " binary=", getenv("PAM_BINARY") ? "set" : "unset",
    " scan_dir=", match (getenv("PHP_INI_SCAN_DIR")) { false => "unset", "/host/conf.d" => "host", "" => "empty", default => "pam" }, "\n";
