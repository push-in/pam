<?php

declare(strict_types=1);

// Runs `pam self-update` (the PHP command) with an injected update authority,
// for c/cli/tests/self-update-test.sh. Usage:
//   pam self-update-harness.php <identity|none> [self-update arguments...]

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Pam\\Cli\\')) {
        $path = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, 8)) . '.php';
        if (is_file($path)) {
            require $path;
        }
    }
});

$arguments = array_slice($_SERVER['argv'], 1);
$identity = array_shift($arguments);
$authority = new Pam\Cli\Ship\UpdateAuthority($identity === 'none' ? [] : [$identity]);
$command = new Pam\Cli\Command\SelfUpdate($authority, dirname(__DIR__, 3) . '/install.sh');
try {
    exit($command->run($arguments, new Pam\Cli\Io()));
} catch (Pam\Cli\Fail $failure) {
    fprintf(STDERR, "× ERROR [PAM-E%03d] %s\n", $failure->kind, $failure->getMessage());
    exit($failure->kind <= 2 ? 66 : 70);
}
