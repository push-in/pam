<?php

declare(strict_types=1);

// Runs `pam self-update` (the PHP command) with an injected update authority,
// for c/cli/tests/self-update-test.sh. Usage:
//   pam self-update-harness.php <identity|none> [self-update arguments...]

require dirname(__DIR__) . '/src/autoload.php';

$arguments = array_slice($_SERVER['argv'], 1);
$identity = array_shift($arguments);
$authority = new Pam\Cli\Ship\UpdateAuthority($identity === 'none' ? [] : [$identity]);
$command = new Pam\Cli\Command\SelfUpdate($authority, dirname(__DIR__, 3) . '/install.sh');
$io = new Pam\Cli\Io(false);
try {
    exit($command->run($arguments, $io));
} catch (Pam\Cli\Fail $failure) {
    exit($failure->report($io));
}
