<?php

// A symfony/runtime front controller whose runtime does not listen, like
// SymfonyRuntime's HttpKernelRunner: under pam start the worker runs it
// (the Composer autoload is not preloaded), it returns and the
// worker exits with status 0 before it is ready. PAM-E004 names the cause.
require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

return static function (array $context): int {
    echo 'runner returned without listening', \PHP_EOL;

    return 0;
};
