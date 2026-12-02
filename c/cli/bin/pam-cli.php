<?php

declare(strict_types=1);

// Entry point of the PAM tooling commands, run by the `pam` binary inside its
// embedded PHP: argv = [this script, command, args...].
require dirname(__DIR__) . '/src/autoload.php';

try {
    $__pamCliStatus = \Pam\Cli\Application::main($_SERVER['argv'] ?? []);
} catch (\Pam\Cli\Observe\BootScript $__pamCliBoot) {
    // inspect/routes/diagnostics: the application script runs here, at global
    // scope, so its top-level variables are globals as in a normal run.
    $__pamCliBoot->begin();
    try {
        require $__pamCliBoot->script;
        $__pamCliBoot->end(null);
    } catch (\Throwable $__pamCliError) {
        $__pamCliBoot->end($__pamCliError);
    }
    $__pamCliStatus = $__pamCliBoot->finish();
}
exit($__pamCliStatus);
