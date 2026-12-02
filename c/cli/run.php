<?php

declare(strict_types=1);

/*
 * Test scaffolding (replaced by part A): a tiny runner for the part B
 * commands. `pam c/cli/run.php <command> [args...]`; anything that is not a
 * part B command is handed to the pam binary itself.
 */

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Pam\\Cli\\')) {
        $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, 8)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

$arguments = array_slice($argv, 1);
$name = array_shift($arguments) ?? '';
$io = new Pam\Cli\Io();

foreach (glob(__DIR__ . '/src/Command/*.php') ?: [] as $file) {
    $class = 'Pam\\Cli\\Command\\' . basename($file, '.php');
    if (!is_subclass_of($class, Pam\Cli\Command::class) || !in_array($name, $class::names(), true)) {
        continue;
    }
    try {
        exit((new $class())->run($arguments, $io));
    } catch (Pam\Cli\Fail $failure) {
        $remediation = [
            1 => 'check that the path exists and points to the intended file',
            2 => 'check that the path exists and points to the intended file',
            3 => 'fix the reported development error, then restart `pam dev`',
            4 => 'run `pam doctor`, inspect worker logs, then retry the command',
            5 => 'run `pam --help` or `pam help <command>` for valid usage',
            6 => 'run `pam doctor --fix`, then repeat `pam doctor`',
            7 => 'run `pam doctor` and inspect the PHP runtime diagnostics',
            8 => 'inspect the server configuration and retry after `pam doctor`',
        ][$failure->kind];
        $verify = match ($failure->kind) { 1, 2 => 'pam doctor', 5 => 'pam --help', default => 'pam doctor --json' };
        fprintf(STDERR, "× ERROR [PAM-E%03d] %s\n  Fix: %s\n  Verify: %s\n", $failure->kind, $failure->getMessage(), $remediation, $verify);
        exit($failure->kind <= 2 ? 66 : 70);
    }
}

pcntl_exec(PHP_BINARY, $name === '' ? $arguments : [$name, ...$arguments]);
exit(70);
