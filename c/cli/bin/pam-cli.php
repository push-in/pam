<?php

declare(strict_types=1);

// Entry point of the PAM tooling commands, run by the `pam` binary inside its
// embedded PHP: argv = [this script, command, args...].
require dirname(__DIR__) . '/src/autoload.php';

exit(\Pam\Cli\Application::main($_SERVER['argv'] ?? $argv ?? []));
