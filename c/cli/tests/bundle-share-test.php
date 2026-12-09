<?php

declare(strict_types=1);

// `pam build` copies what the binary reads from share/pam: the runtime
// prelude and, from a static build, ICU's data (share/pam/icu), without
// which intl is loaded but NumberFormatter and IntlDateFormatter throw.
// Run with any PHP >= 8.2 CLI: php c/cli/tests/bundle-share-test.php
require dirname(__DIR__) . '/src/autoload.php';

use Pam\Cli\Ship\Bundle;

$work = sys_get_temp_dir() . '/pam-bundle-share-test-' . getmypid();
$failures = 0;
$check = static function (string $label, bool $ok) use (&$failures): void {
    if (!$ok) {
        fwrite(STDERR, "FAIL {$label}\n");
        $failures++;
    }
};
$write = static function (string $path, string $contents): void {
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }
    file_put_contents($path, $contents);
};
/** Every regular file under $directory, relative and sorted. */
$tree = static function (string $directory): array {
    if (!is_dir($directory)) {
        return [];
    }
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
        $files[] = substr((string) $file, strlen($directory) + 1);
    }
    sort($files);
    return $files;
};
$remove = static function (string $path) use (&$remove): void {
    if (is_link($path) || is_file($path)) {
        unlink($path);
        return;
    }
    if (!is_dir($path)) {
        return;
    }
    foreach (scandir($path) as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            $remove("{$path}/{$entry}");
        }
    }
    rmdir($path);
};

putenv('PAM_RUNTIME_DIR');
// The static build of Linux x86_64: the engine reads ICU's data from share/pam/icu.
$static = "{$work}/static";
foreach (['share/pam/runtime/bootstrap.php' => '<?php // prelude', 'share/pam/runtime/catalog.json' => '{}',
    'share/pam/runtime/.hidden' => 'x', 'share/pam/runtime/android/runtime.aar' => 'aar',
    'share/pam/icu/icudt70l.dat' => 'icu data', 'share/pam/cli/bin/pam-cli.php' => '<?php // tooling',
    'share/pam/native/README.md' => 'sdk'] as $relative => $contents) {
    $write("{$static}/{$relative}", $contents);
}
Bundle::copyShare($static, "{$work}/bundle-static");
$check('static build: the prelude and the ICU data, no tooling, SDK or Android runtimes',
    $tree("{$work}/bundle-static") === ['share/pam/icu/icudt70l.dat', 'share/pam/runtime/bootstrap.php', 'share/pam/runtime/catalog.json']);
$check('the ICU data is copied byte for byte', @file_get_contents("{$work}/bundle-static/share/pam/icu/icudt70l.dat") === 'icu data');
$check('the ICU data is 0644', (fileperms("{$work}/bundle-static/share/pam/icu/icudt70l.dat") & 0777) === 0644);

// A shared build (Linux aarch64, macOS): ICU comes with lib/, share/pam has no icu.
$shared = "{$work}/shared";
$write("{$shared}/share/pam/runtime/bootstrap.php", '<?php // prelude');
Bundle::copyShare($shared, "{$work}/bundle-shared");
$check('shared build: the prelude only', $tree("{$work}/bundle-shared") === ['share/pam/runtime/bootstrap.php']);
$check('shared build: no empty share/pam/icu', !file_exists("{$work}/bundle-shared/share/pam/icu"));

// PAM_RUNTIME_DIR replaces the prelude, not the ICU data of the installation.
$write("{$work}/prelude/bootstrap.php", '<?php // development prelude');
putenv("PAM_RUNTIME_DIR={$work}/prelude");
Bundle::copyShare($static, "{$work}/bundle-override");
putenv('PAM_RUNTIME_DIR');
$check('PAM_RUNTIME_DIR: its prelude and the installation\'s ICU data',
    $tree("{$work}/bundle-override") === ['share/pam/icu/icudt70l.dat', 'share/pam/runtime/bootstrap.php']
    && file_get_contents("{$work}/bundle-override/share/pam/runtime/bootstrap.php") === '<?php // development prelude');

$remove($work);
if ($failures > 0) {
    exit(1);
}
echo "bundle share: 6 cases\n";
