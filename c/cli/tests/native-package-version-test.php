<?php

declare(strict_types=1);

// pam init reads the version of a local PAM_NATIVE_PACKAGE_PATH checkout from
// Protocol::SDK_VERSION and falls back to the Cargo.toml of releases that still
// carry the Rust crates.
// Run with any PHP >= 8.2 CLI: php c/cli/tests/native-package-version-test.php
require dirname(__DIR__) . '/src/autoload.php';

$root = sys_get_temp_dir() . '/pam-native-version-test-' . getmypid();
$write = static function (string $path, string $contents): void {
    if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0777, true)) {
        throw new RuntimeException("cannot create {$path}");
    }
    file_put_contents($path, $contents);
};
$remove = static function (string $path) use (&$remove): void {
    if (is_dir($path) && !is_link($path)) {
        foreach (scandir($path) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                $remove($path . '/' . $name);
            }
        }
        rmdir($path);
    } elseif (file_exists($path) || is_link($path)) {
        unlink($path);
    }
};
$composer = "{\"name\": \"pushinbr/pam-native\"}\n";
$protocol = static fn (string $declaration): string => "<?php\n\nfinal class Protocol\n{\n    {$declaration}\n}\n";
$cargo = "[workspace]\n\n[workspace.package]\nversion = \"1.40.2\"\nedition = \"2024\"\n";

$cases = [
    'repository root without Cargo.toml' => [[
        'composer.json' => $composer,
        'packages/native/src/Protocol.php' => $protocol("public const string SDK_VERSION = '1.55.0';"),
    ], '', '1.55.0'],
    'packages/native of a checkout without Cargo.toml' => [[
        'packages/native/composer.json' => $composer,
        'packages/native/src/Protocol.php' => $protocol("public const string SDK_VERSION = '1.55.1';"),
    ], '/packages/native', '1.55.1'],
    'SDK version wins over Cargo.toml' => [[
        'composer.json' => $composer,
        'Cargo.toml' => $cargo,
        'packages/native/src/Protocol.php' => $protocol("public const string SDK_VERSION = '1.54.16';"),
    ], '', '1.54.16'],
    'untyped constant of older releases' => [[
        'composer.json' => $composer,
        'packages/native/src/Protocol.php' => $protocol("public const SDK_VERSION = '1.20.3';"),
    ], '', '1.20.3'],
    'Cargo.toml fallback at the root' => [[
        'composer.json' => $composer,
        'Cargo.toml' => $cargo,
    ], '', '1.40.2'],
    'Cargo.toml fallback above packages/native' => [[
        'Cargo.toml' => $cargo,
        'packages/native/composer.json' => $composer,
        'packages/native/src/Protocol.php' => $protocol("public const string SDK_VERSION = 'dev';"),
    ], '/packages/native', '1.40.2'],
    'no version source' => [[
        'composer.json' => $composer,
    ], '', null],
];

$method = new ReflectionMethod(\Pam\Cli\Init\Scaffold::class, 'localNativeRepository');
$previous = getenv('PAM_NATIVE_PACKAGE_PATH');
$failures = 0;
try {
    foreach ($cases as $name => [$files, $package, $expected]) {
        $remove($root);
        foreach ($files as $path => $contents) {
            $write($root . '/' . $path, $contents);
        }
        putenv('PAM_NATIVE_PACKAGE_PATH=' . $root . $package);
        $repository = $method->invoke(null);
        $actual = $repository['definition']['options']['versions']['pushinbr/pam-native'] ?? null;
        if ($actual !== $expected || ($expected !== null && $repository['package'] !== 'pushinbr/pam-native')) {
            fwrite(STDERR, "{$name}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . "\n");
            $failures++;
        }
    }
} finally {
    $remove($root);
    putenv($previous === false ? 'PAM_NATIVE_PACKAGE_PATH' : 'PAM_NATIVE_PACKAGE_PATH=' . $previous);
}
if ($failures > 0) {
    exit(1);
}
echo 'native package version: ', count($cases), " cases\n";
