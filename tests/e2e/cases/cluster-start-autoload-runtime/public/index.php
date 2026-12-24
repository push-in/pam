<?php

// A symfony/runtime front controller: under pam start the worker finds the
// autoloader loaded, autoload_runtime.php returns and the worker exits with
// status 0 before it is ready. PAM-E004 names the cause (board #1117).
require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

return static fn (array $context): object => new stdClass();
