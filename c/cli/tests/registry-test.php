<?php

declare(strict_types=1);

// Registry::COMMANDS must list exactly the commands of src/Command.
// Run with any PHP >= 8.2 CLI: php c/cli/tests/registry-test.php
require dirname(__DIR__) . '/src/autoload.php';

$table = \Pam\Cli\Registry::table();
ksort($table, SORT_STRING);
$scanned = \Pam\Cli\Registry::scan();
if ($table !== $scanned) {
    fwrite(STDERR, "Registry::COMMANDS is out of date with src/Command:\n");
    foreach (array_diff_assoc($scanned, $table) as $name => $class) {
        fwrite(STDERR, "  missing  {$name} => {$class}\n");
    }
    foreach (array_diff_assoc($table, $scanned) as $name => $class) {
        fwrite(STDERR, "  stale    {$name} => {$class}\n");
    }
    exit(1);
}
echo 'registry: ', count($table), " commands\n";
