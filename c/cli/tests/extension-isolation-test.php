<?php

declare(strict_types=1);

// On a pam with every PHP extension built in (the static Linux x86_64 build,
// the macOS build), `pam extensions` reports PAM-W001 instead of the
// --php-extension arguments, which could not leave anything out; with shared
// modules it still prints them.
// Run with the pam under test: pam c/cli/tests/extension-isolation-test.php
require dirname(__DIR__) . '/src/autoload.php';

use Pam\Cli\Command\Extensions;
use Pam\Cli\Doctor\ExtensionProfile;
use Pam\Cli\Io;

$failures = 0;
$check = static function (string $label, mixed $actual, mixed $expected) use (&$failures): void {
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL {$label}: expected " . json_encode($expected) . ', got ' . json_encode($actual) . "\n");
        $failures++;
    }
};

$root = sys_get_temp_dir() . '/pam-extension-isolation-' . getmypid();
foreach (['empty', 'modules'] as $directory) {
    if (!is_dir("{$root}/{$directory}") && !mkdir("{$root}/{$directory}", 0700, true)) {
        fwrite(STDERR, "cannot create {$root}/{$directory}\n");
        exit(1);
    }
}
touch("{$root}/modules/pdo.so");
// This pam itself may be the static build, which lists its extensions.
$static = function_exists('pam_cli_static_extensions') && pam_cli_static_extensions() !== [];
$previous = getenv('PAM_EXTENSION_DIR');

putenv("PAM_EXTENSION_DIR={$root}/modules");
$check('shared modules present', ExtensionProfile::everyExtensionBuiltIn(), $static);
putenv("PAM_EXTENSION_DIR={$root}/empty");
$check('no shared module', ExtensionProfile::everyExtensionBuiltIn(), true);
putenv("PAM_EXTENSION_DIR={$root}/missing");
$check('unknown extension directory', ExtensionProfile::everyExtensionBuiltIn(), $static);

$report = [
    'projectRoot' => '/srv/app',
    'requirements' => [['extension' => 'pdo', 'sources' => []]],
    'builtinExtensions' => ['json'],
    'providedExtensions' => [],
    'selectedExtensions' => ['pdo'],
    'missingExtensions' => [],
    'arguments' => ['--php-extension', 'pdo'],
];
$render = static function () use ($report): string {
    $output = fopen('php://memory', 'w+b');
    (new ReflectionMethod(Extensions::class, 'human'))->invoke(null, $report, new Io(false, $output, $output));
    rewind($output);
    return (string) stream_get_contents($output);
};

putenv("PAM_EXTENSION_DIR={$root}/empty");
$text = $render();
$check('built in: PAM-W001', str_contains($text, '[PAM-W001]'), true);
$check('built in: no arguments to apply', str_contains($text, '--php-extension pdo'), false);
$check('built in: not called dynamic', str_contains($text, 'Dynamic selection'), false);
if (!$static) {
    putenv("PAM_EXTENSION_DIR={$root}/modules");
    $text = $render();
    $check('shared modules: the arguments', str_contains($text, '  --php-extension pdo'), true);
    $check('shared modules: no PAM-W001', str_contains($text, 'PAM-W001'), false);
}

putenv($previous === false ? 'PAM_EXTENSION_DIR' : "PAM_EXTENSION_DIR={$previous}");
unlink("{$root}/modules/pdo.so");
rmdir("{$root}/modules");
rmdir("{$root}/empty");
rmdir($root);
if ($failures > 0) {
    exit(1);
}
echo "extension isolation: built-in builds report PAM-W001\n";
