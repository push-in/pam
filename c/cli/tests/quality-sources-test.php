<?php

declare(strict_types=1);

// `pam format` and `pam lint` check the project's own sources when no path is
// given: pam.json `sources`, else the existing PSR-4 directories, else src/ or app/.
// Run with any PHP >= 8.2 CLI: php c/cli/tests/quality-sources-test.php
require dirname(__DIR__) . '/src/autoload.php';

use Pam\Cli\Ecosystem\Quality;

$root = sys_get_temp_dir() . '/pam-quality-sources-test-' . getmypid();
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
$failures = 0;
$expect = static function (string $label, array $expected) use ($root, &$failures): void {
    $actual = Quality::defaultSources($root);
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL {$label}: expected " . json_encode($expected) . ', got ' . json_encode($actual) . "\n");
        $failures++;
    }
};

$remove($root);
foreach (['app', 'database/seeders', 'tests'] as $directory) {
    mkdir("{$root}/{$directory}", 0777, true);
}
$expect('fallback app/', ['app']);

file_put_contents("{$root}/composer.json", '{"autoload":{"psr-4":{"App\\\\":"app/","Database\\\\Seeders\\\\":["database/seeders/","missing/"],"Escape\\\\":"../outside/"}},"autoload-dev":{"psr-4":{"Tests\\\\":"tests/","App\\\\":"app"}}}');
$expect('PSR-4 directories', ['app', 'database/seeders', 'tests']);

file_put_contents("{$root}/pam.json", '{"schema":1,"type":1,"name":"Sources","sources":["app/","routes.php","/etc","../up"]}');
$expect('pam.json sources', ['app', 'routes.php']);

file_put_contents("{$root}/pam.json", '{"schema":1,"type":1,"name":"Sources","sources":["/etc"]}');
$expect('no usable pam.json source falls back to PSR-4', ['app', 'database/seeders', 'tests']);

$remove($root);
mkdir("{$root}/src", 0777, true);
mkdir("{$root}/app", 0777, true);
$expect("src/ before app/", ["src"]);

$remove($root);
mkdir($root, 0777, true);
$expect('nothing to check', []);
$remove($root);

if ($failures > 0) {
    exit(1);
}
echo "format sources: 6 cases\n";
