<?php

declare(strict_types=1);

// A managed application that exits before it is ready reports PAM-E005 with a
// remediation that names its error log, in the text and the JSON envelope;
// other failures keep the generic remediation of their kind.
// Run with any PHP >= 8.2 CLI: php c/cli/tests/readiness-error-test.php
require dirname(__DIR__) . '/src/autoload.php';

use Pam\Cli\Fail;
use Pam\Cli\Io;
use Pam\Cli\Ops\Errors;

$failures = 0;
$check = static function (string $label, mixed $actual, mixed $expected) use (&$failures): void {
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL {$label}: expected " . json_encode($expected) . ', got ' . json_encode($actual) . "\n");
        $failures++;
    }
};
$report = static function (Fail $failure, bool $json): array {
    $stdout = fopen('php://memory', 'w+b');
    $stderr = fopen('php://memory', 'w+b');
    $code = $failure->report(new Io($json, $stdout, $stderr));
    rewind($stdout);
    rewind($stderr);
    return [$code, (string) stream_get_contents($stdout), (string) stream_get_contents($stderr)];
};

$log = '/home/alice/.local/state/pam/logs/octane-app-1a2b3c4d.error.log';
$failure = Errors::exitedBeforeReadiness("application \"octane-app-1a2b3c4d\" exited before readiness with exit status: 70; inspect {$log}", $log);
$check('kind', $failure->kind, Fail::COMMAND);
$check('remediation', $failure->remediation(), "read {$log}: the application wrote there why it exited");

[$code, $stdout, $stderr] = $report($failure, false);
$check('text exit code', $code, 70);
$check('text stdout', $stdout, '');
$check('text error line', str_contains($stderr, '[PAM-E005] application "octane-app-1a2b3c4d" exited before readiness'), true);
$check('text fix line', str_contains($stderr, "  Fix: read {$log}: the application wrote there why it exited"), true);
$check('text has no usage hint', str_contains($stderr, 'pam help <command>'), false);

[$code, $stdout] = $report($failure, true);
$envelope = json_decode($stdout, true);
$check('json exit code', $code, 70);
$check('json errorCode', $envelope['errorCode'] ?? null, 5);
$check('json remediation', $envelope['remediation'] ?? null, "read {$log}: the application wrote there why it exited");

$check('usage errors keep their remediation', Errors::command('unknown option')->remediation(), 'run `pam --help` or `pam help <command>` for valid usage');
$check('a kind keeps its remediation', (new Fail('x', Fail::CLUSTER))->remediation(), 'run `pam doctor`, inspect worker logs, then retry the command');

if ($failures > 0) {
    exit(1);
}
echo "readiness error: 12 checks\n";
