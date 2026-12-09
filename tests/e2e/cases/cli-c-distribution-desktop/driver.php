<?php

// distribution:desktop-report for a macOS installer, then sign and verify
// Desktop evidence bound to that report. verifiedAtUnix is the only
// time-dependent value and is masked.

$bin = is_link('/proc/self/exe') ? readlink('/proc/self/exe') : PHP_BINARY; // PHP_BINARY: macOS has no /proc

function run(array $argv): void
{
    global $bin;
    $process = proc_open([$bin, ...$argv], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    echo '$ pam ', implode(' ', $argv), "\n", $out, $err, "[exit {$code}]\n\n";
}

function evidence(string $path): array
{
    return ['path' => $path, 'sha256' => hash_file('sha256', $path), 'bytes' => filesize($path)];
}

@mkdir('files');
foreach ([
    'candidate.dmg' => "signed macOS installer\n",
    'baseline.dmg' => "previous installer\n",
    'publisher.cer' => "publisher certificate DER\n",
    'codesign.log' => "codesign valid\n",
    'notarization.log' => "notarization valid\n",
    'sandbox.log' => "sandbox denied undeclared access\n",
    'update-recovery.log' => "rollback restored\n",
    'dependencies.txt' => "php 8.5.0\n",
] as $name => $contents) {
    file_put_contents("files/{$name}", $contents);
}
file_put_contents('files/provenance.sha256', hash_file('sha256', 'files/codesign.log') . "  files/codesign.log\n"
    . hash_file('sha256', 'files/sandbox.log') . "  files/sandbox.log\n");
file_put_contents('signing.key', base64_encode(str_repeat("\x11", 32)));
chmod('signing.key', 0600);

$report = ['distribution:desktop-report', '--artifact', 'files/candidate.dmg', '--platform-code', '2', '--package-code', '5',
    '--publisher-certificate', 'files/publisher.cer', '--signature-proof', 'files/codesign.log',
    '--sandbox-proof', 'files/sandbox.log', '--update-recovery-proof', 'files/update-recovery.log'];
// macOS requires the notarization proof.
run([...$report, '--output', 'platform.json']);
run([...$report, '--notarization-proof', 'files/notarization.log', '--output', 'platform.json']);
echo preg_replace('/"verifiedAtUnix": [0-9]+/', '"verifiedAtUnix": <TIME>', file_get_contents('platform.json')), "\n";
run([...$report, '--notarization-proof', 'files/notarization.log', '--output', 'platform.json']);
run(['distribution:desktop-report', '--artifact', 'files/candidate.dmg', '--platform-code', '1', '--package-code', '5',
    '--publisher-certificate', 'files/publisher.cer', '--signature-proof', 'files/codesign.log',
    '--sandbox-proof', 'files/sandbox.log', '--update-recovery-proof', 'files/update-recovery.log', '--output', 'files/linux.json']);
run(['distribution:desktop-report', '--artifact', '../outside.dmg', '--output', 'files/x.json']);

$checks = [];
foreach (range(1, 7) as $code) {
    $checks[] = ['checkCode' => $code, 'resultCode' => 1, 'durationMillis' => $code];
}
$draft = [
    'schemaVersion' => 1,
    'surfaceCode' => 3,
    'platformCode' => 2,
    'architectureCode' => 2,
    'packageCode' => 5,
    'revision' => str_repeat('1', 40),
    'baselineRevision' => str_repeat('2', 64),
    'hostImage' => 'macos-15',
    'generatedAtUnixMs' => 1,
    'artifact' => evidence('files/candidate.dmg'),
    'baselineArtifact' => evidence('files/baseline.dmg'),
    'dependencyInventory' => evidence('files/dependencies.txt'),
    'provenanceInventory' => evidence('files/provenance.sha256'),
    'platformVerification' => evidence('platform.json'),
    'installedBytes' => 1,
    'launchMillis' => 1,
    'firstSuccessMillis' => 1,
    'checks' => $checks,
];
file_put_contents('draft.json', json_encode($draft));
run(['distribution:sign', 'draft.json', '--key', 'signing.key', '--output', 'evidence.json']);
run(['distribution:verify', 'evidence.json']);

// A Desktop installer without platform verification is not certifiable.
unset($draft['platformVerification']);
file_put_contents('draft-without-report.json', json_encode($draft));
run(['distribution:sign', 'draft-without-report.json', '--key', 'signing.key', '--output', 'other.json']);

// A report that does not bind the certified installer is rejected.
file_put_contents('files/candidate.dmg', "rebuilt installer\n");
$draft['artifact'] = evidence('files/candidate.dmg');
$draft['platformVerification'] = evidence('platform.json');
file_put_contents('draft-rebuilt.json', json_encode($draft));
run(['distribution:sign', 'draft-rebuilt.json', '--key', 'signing.key', '--output', 'other.json']);
