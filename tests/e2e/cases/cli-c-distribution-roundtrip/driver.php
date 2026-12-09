<?php

// distribution:sign then distribution:verify with a fixed test seed. The
// signed manifest bytes are printed, so the candidate must produce exactly
// the reference's Ed25519 signature and JSON.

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
file_put_contents('files/candidate.tar.gz', "candidate archive\n");
file_put_contents('files/baseline.tar.gz', "baseline archive\n");
file_put_contents('files/dependencies.txt', "php 8.5.0\nopenssl 3.0.2\n");
file_put_contents('files/sbom.json', "{\"components\":[]}\n");
file_put_contents('files/provenance.sha256', hash_file('sha256', 'files/sbom.json') . "  files/sbom.json\n");
// A fixed 32-byte seed; the key file must not be group or world readable.
file_put_contents('signing.key', base64_encode(str_repeat("\x2a", 16) . str_repeat("\x07", 16)) . "\n");
chmod('signing.key', 0600);

$checks = [];
foreach ([3, 1, 2, 4, 5, 7, 6] as $code) {
    $checks[] = ['checkCode' => $code, 'resultCode' => 1, 'durationMillis' => 100 + $code];
}
$draft = [
    'schemaVersion' => 1,
    'releaseVersion' => 'v9.9.9',
    'surfaceCode' => 1,
    'platformCode' => 1,
    'architectureCode' => 1,
    'packageCode' => 1,
    'revision' => str_repeat('a', 40),
    'baselineRevision' => str_repeat('b', 40),
    'hostImage' => 'ubuntu-24.04 "clean" host/é',
    'generatedAtUnixMs' => 1700000000123,
    'artifact' => evidence('files/candidate.tar.gz'),
    'baselineArtifact' => evidence('files/baseline.tar.gz'),
    'dependencyInventory' => evidence('files/dependencies.txt'),
    'provenanceInventory' => evidence('files/provenance.sha256'),
    'installedBytes' => 4096,
    'launchMillis' => 12,
    'firstSuccessMillis' => 34,
    'checks' => $checks,
];
file_put_contents('draft.json', json_encode($draft, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

run(['distribution:sign', 'draft.json', '--key', 'signing.key', '--output', 'evidence.json']);
echo file_get_contents('evidence.json'), "\n";
run(['distribution:verify', 'evidence.json']);
run(['distribution:verify', 'evidence.json', '--json']);

// The output is never overwritten.
run(['distribution:sign', 'draft.json', '--key', 'signing.key', '--output', 'evidence.json']);
run(['distribution:sign', 'draft.json', '--key', 'signing.key', '--output', './draft.json']);

// A signed draft is rejected.
copy('evidence.json', 'signed-draft.json');
run(['distribution:sign', 'signed-draft.json', '--key', 'signing.key', '--output', 'other.json']);

// Key protection and encoding.
chmod('signing.key', 0640);
run(['distribution:sign', 'draft.json', '--key', 'signing.key', '--output', 'other.json']);
chmod('signing.key', 0600);
file_put_contents('short.key', base64_encode(str_repeat("\x01", 31)));
chmod('short.key', 0600);
run(['distribution:sign', 'draft.json', '--key', 'short.key', '--output', 'other.json']);
file_put_contents('bad.key', "not base64!\n");
chmod('bad.key', 0600);
run(['distribution:sign', 'draft.json', '--key', 'bad.key', '--output', 'other.json']);

// Tampering is detected.
file_put_contents('files/candidate.tar.gz', "candidate archive!\n");
run(['distribution:verify', 'evidence.json']);
file_put_contents('files/candidate.tar.gz', "candidate archivE\n");
run(['distribution:verify', 'evidence.json']);
file_put_contents('files/candidate.tar.gz', "candidate archive\n");
file_put_contents('files/sbom.json', "{\"components\":[1]}\n");
run(['distribution:verify', 'evidence.json']);
file_put_contents('files/sbom.json', "{\"components\":[]}\n");
$manifest = json_decode(file_get_contents('evidence.json'), true);
$manifest['launchMillis'] = 13;
file_put_contents('forged.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
run(['distribution:verify', 'forged.json']);
$manifest['launchMillis'] = 12;
$manifest['signingIdentitySha256'] = str_repeat('0', 64);
file_put_contents('forged.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
run(['distribution:verify', 'forged.json']);
run(['distribution:verify', 'missing.json']);
