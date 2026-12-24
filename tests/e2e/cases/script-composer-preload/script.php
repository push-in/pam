<?php

// No symfony/runtime front controller here, though the project has its
// vendor/autoload_runtime file: pam still preloads vendor/autoload.php, so the
// class is there without a require (board #1117).
echo class_exists(\Fixture\Loaded::class, false) ? "preloaded\n" : "not preloaded\n";
