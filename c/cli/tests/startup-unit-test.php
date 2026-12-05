<?php

declare(strict_types=1);

// `pam startup --print/--install` writes a unit that runs the distribution's
// bin/pam-run launcher (it exports the PHP configuration) when it exists.
// Run with any PHP >= 8.2 CLI: php c/cli/tests/startup-unit-test.php
require dirname(__DIR__) . '/src/autoload.php';

use Pam\Cli\Ops\Manager\Manager;

$root = sys_get_temp_dir() . '/pam-startup-unit-test-' . getmypid();
$failures = 0;
$check = static function (string $label, bool $ok) use (&$failures): void {
    if (!$ok) {
        fwrite(STDERR, "FAIL {$label}\n");
        $failures++;
    }
};
mkdir("{$root}/bin", 0777, true);
mkdir("{$root}/libexec", 0777, true);
touch("{$root}/bin/pam");
touch("{$root}/libexec/pam-engine");
$check('no launcher: the binary itself', Manager::serviceLauncher("{$root}/bin/pam") === "{$root}/bin/pam");

file_put_contents("{$root}/bin/pam-run", "#!/bin/sh\n");
$launcher = Manager::serviceLauncher("{$root}/bin/pam");
$unit = Manager::systemdUnit($launcher);
$check('launcher next to bin/pam', $launcher === "{$root}/bin/pam-run");
$check('ExecStart runs the launcher', str_contains($unit, "ExecStart={$root}/bin/pam-run __pamd\n"));
$check('ExecStop runs the launcher', str_contains($unit, "ExecStop={$root}/bin/pam-run daemon stop\n"));
$check('engine in libexec/ finds bin/pam-run', Manager::serviceLauncher("{$root}/libexec/pam-engine") === "{$root}/bin/pam-run");

foreach (['bin/pam-run', 'bin/pam', 'libexec/pam-engine'] as $file) {
    unlink("{$root}/{$file}");
}
rmdir("{$root}/bin");
rmdir("{$root}/libexec");
rmdir($root);
if ($failures > 0) {
    exit(1);
}
echo "startup unit: 5 cases\n";
