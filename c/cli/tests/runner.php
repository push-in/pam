<?php

declare(strict_types=1);

// Test scaffolding for part C (replaced by part A's skeleton): dispatches the
// part C commands and forwards anything else to the reference `pam`.

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Pam\\Cli\\')) {
        $path = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, 8)) . '.php';
        if (is_file($path)) {
            require $path;
        }
    }
});

$argv = $_SERVER['argv'];
array_shift($argv);
$json = false;
if (($argv[0] ?? null) === '--json-errors') {
    $json = true;
    array_shift($argv);
}
$name = $argv[0] ?? '';
$commands = [];
foreach (glob(dirname(__DIR__) . '/src/Command/*.php') as $file) {
    $class = 'Pam\\Cli\\Command\\' . basename($file, '.php');
    if (class_exists($class) && is_subclass_of($class, Pam\Cli\Command::class)) {
        foreach ($class::names() as $commandName) {
            $commands[$commandName] = $class;
        }
    }
}
if (!isset($commands[$name])) {
    $reference = getenv('PAM_REF_BIN') ?: 'pam';
    $process = proc_open([$reference, ...($json ? ['--json-errors'] : []), ...$argv], [STDIN, STDOUT, STDERR], $pipes);
    exit(proc_close($process));
}
array_shift($argv);
if (getenv('PAM_CLI_TEST_BIN')) {
    Pam\Cli\Ship\Runtime::$executable = getenv('PAM_CLI_TEST_BIN');
}
$io = new Pam\Cli\Io();
try {
    exit((new $commands[$name]())->run($argv, $io));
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
    $code = $failure->kind <= 2 ? 66 : 70;
    if ($json) {
        echo json_encode(['errorCode' => $failure->kind, 'exitCode' => $code, 'message' => $failure->getMessage(),
            'remediation' => $remediation, 'schema' => 1, 'verificationCommand' => $verify],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
    } else {
        fprintf(STDERR, "× ERROR [PAM-E%03d] %s\n  Fix: %s\n  Verify: %s\n", $failure->kind, $failure->getMessage(), $remediation, $verify);
    }
    exit($code);
}
