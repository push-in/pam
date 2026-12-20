<?php

declare(strict_types=1);

// `pam composer` never runs a Composer below the release floor without a word
// (push-in/pam-team#371): an old `composer` on PATH is passed over for a
// verified download, the cached copy updates itself, and $PAM_COMPOSER and an
// offline machine get PAM-W003. The fake Composers are PHP scripts, run through
// PHP_BINARY as `pam composer` runs the real one.
// Run with the built pam or any PHP >= 8.2 CLI: php c/cli/tests/composer-floor-test.php
require dirname(__DIR__) . '/src/autoload.php';

use Pam\Cli\Command\Composer;
use Pam\Cli\Fail;
use Pam\Cli\Io;

$failures = 0;
$check = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL {$message}\n");
        $failures++;
    }
};

// The floor of each line, and unknown versions.
foreach ([
    ['2.9.5', true], ['2.11.3', true], ['2.11.4', false], ['2.12.0', false], ['2.12.0-RC1', false],
    // The 2.2 LTS line has no floor of its own: its support ends on 2026-12-31
    // and it only exists for PHP < 7.2.5 (push-in/pam-team#503).
    ['2.2.33', true], ['2.2.34', true], ['2.2.99', true], ['1.10.27', true], [null, true],
] as [$version, $below]) {
    $check(Composer::belowFloor($version) === $below, 'belowFloor(' . var_export($version, true) . ') must be ' . var_export($below, true));
}
// Before 2.3 a plain self-update can stay on the old line: the hint moves to 2.x.
foreach ([
    ['2.2.34', 'composer self-update --2'], ['1.10.27', 'composer self-update --2'], ['2.3.0-RC1', 'composer self-update'],
    ['2.9.5', 'composer self-update'], [null, 'composer self-update'],
] as [$version, $command]) {
    $check(Composer::selfUpdateCommand($version) === $command, 'selfUpdateCommand(' . var_export($version, true) . ") must be {$command}");
}

$root = sys_get_temp_dir() . '/pam-composer-floor-' . getmypid();
$bin = "{$root}/bin";
$cache = "{$root}/cache";
@mkdir($bin, 0777, true);
// A fake Composer that reports $version, logs every call, and answers
// self-update by rewriting itself to 2.11.4 (or failing, as offline). Like the
// real one, it reports the update on its stdout.
$fake = static function (string $file, string $version, bool $selfUpdateWorks = true) use ($root): void {
    @mkdir(dirname($file), 0777, true);
    $log = var_export("{$root}/calls.log", true);
    $update = $selfUpdateWorks
        ? 'echo "Upgrading to version 2.11.4 (stable channel).\n"; file_put_contents(__FILE__, str_replace(' . var_export("'{$version}'", true) . ', "\'2.11.4\'", file_get_contents(__FILE__))); touch(__FILE__, time() + 5); exit(0);'
        : 'fwrite(STDERR, "(test Composer) self-update: offline\n"); exit(1);';
    file_put_contents($file, <<<PHP
<?php
\$version = '{$version}';
file_put_contents({$log}, basename(__FILE__) . ' ' . implode(' ', array_slice(\$argv, 1)) . "\\n", FILE_APPEND);
if (in_array('--version', \$argv, true)) { echo "Composer version {\$version} 2026-12-09 16:16:00\\n"; exit(0); }
if (in_array('self-update', \$argv, true)) { {$update} }
exit(0);
PHP);
};
$calls = static fn (): array => is_file("{$root}/calls.log") ? file("{$root}/calls.log", FILE_IGNORE_NEW_LINES) : [];
$reset = static function () use ($root, $bin, $cache): void {
    foreach (["{$bin}/composer", "{$cache}/pam/composer.phar", "{$cache}/pam/composer.phar.version", "{$root}/calls.log"] as $file) {
        @unlink($file);
    }
};
$run = static function (?callable $install = null): array {
    $stdout = fopen('php://memory', 'w+b');
    $stderr = fopen('php://memory', 'w+b');
    $io = new Io(false, $stdout, $stderr);
    $path = Composer::resolveOrInstall($io, $install);
    rewind($stdout);
    rewind($stderr);
    return [$path, (string) stream_get_contents($stderr), (string) stream_get_contents($stdout)];
};
putenv("XDG_CACHE_HOME={$cache}");
putenv("PATH={$bin}:/usr/bin:/bin");
putenv('PAM_COMPOSER');
$installed = static function (Io $io, string $target) use ($fake): void {
    $fake($target, '2.11.4');
};
$offline = static function (Io $io, string $target): void {
    throw new Fail('Composer bootstrap download failed with exit status 6: Could not resolve host: getcomposer.org');
};

// 1. An old composer on PATH is passed over for a verified download.
$reset();
$fake("{$bin}/composer", '2.9.5');
[$path, $err] = $run($installed);
$check($path === "{$cache}/pam/composer.phar", "PATH Composer 2.9.5 must give way to the verified copy, got {$path}");
$check(str_contains($err, '[PAM-W003]') && str_contains($err, "passed over {$bin}/composer (Composer 2.9.5, below 2.11.4)")
    && str_contains($err, "PAM_COMPOSER={$bin}/composer"), "no PAM-W003 for the passed-over Composer: {$err}");

// 1b. A 2.2 LTS composer on PATH is below the floor too: passed over, with the --2 hint.
$reset();
$fake("{$bin}/composer", '2.2.34');
[$path, $err] = $run($installed);
$check($path === "{$cache}/pam/composer.phar", "PATH Composer 2.2.34 must give way to the verified copy, got {$path}");
$check(str_contains($err, "passed over {$bin}/composer (Composer 2.2.34, below 2.11.4)") && str_contains($err, '(`composer self-update --2`)'),
    "no --2 hint for the passed-over 2.2 Composer: {$err}");

// 2. Offline, the old composer on PATH still runs, with the warning.
$reset();
$fake("{$bin}/composer", '2.9.5');
[$path, $err] = $run($offline);
$check($path === "{$bin}/composer", "offline, the PATH Composer must still run, got {$path}");
$check(str_contains($err, '[PAM-W003]') && str_contains($err, 'Could not resolve host'), "no offline PAM-W003: {$err}");

// 3. A composer on PATH at the floor runs, with nothing to say.
$reset();
$fake("{$bin}/composer", '2.11.4');
[$path, $err] = $run(static function (): void {
    throw new LogicException('nothing may be downloaded');
});
$check($path === "{$bin}/composer" && $err === '', "PATH Composer 2.11.4 must run silently, got {$path}: {$err}");

// 4. The cached copy below the floor updates itself with self-update. What
// Composer prints goes to stderr: stdout belongs to the command the user ran
// (`pam composer show --format=json > show.json`).
$reset();
$fake("{$cache}/pam/composer.phar", '2.10.0');
[$path, $err, $out] = $run();
$check($path === "{$cache}/pam/composer.phar", "the cache must stay the Composer, got {$path}");
$check(in_array('composer.phar self-update --no-interaction --no-ansi', $calls(), true), 'self-update was not run: ' . implode(' | ', $calls()));
$check(!str_contains($err, '[PAM-W003]') && Composer::version("{$cache}/pam/composer.phar") === '2.11.4', "the updated cache still warns: {$err}");
$check(str_contains($err, "Pam is updating Composer 2.10.0 in {$cache}/pam/composer.phar") && str_contains($err, 'Upgrading to version 2.11.4 (stable channel).'),
    "self-update's lines must go to stderr: {$err}");
$check($out === '', "self-update wrote to the command's stdout: {$out}");

// 5. Offline, self-update fails: the old cached copy runs, with the warning.
$reset();
$fake("{$cache}/pam/composer.phar", '2.10.0', false);
[$path, $err] = $run();
$check($path === "{$cache}/pam/composer.phar", "offline, the cached Composer must still run, got {$path}");
$check(str_contains($err, '[PAM-W003]') && str_contains($err, 'Composer 2.10.0') && str_contains($err, 'did not update it'), "no PAM-W003 after a failed self-update: {$err}");

// 5b. A cached copy on the 2.2 LTS line updates with --2: a plain self-update
// can keep the LTS channel.
$reset();
$fake("{$cache}/pam/composer.phar", '2.2.34');
[$path, $err] = $run();
$check(in_array('composer.phar self-update --2 --no-interaction --no-ansi', $calls(), true), 'the 2.2 LTS cache must self-update with --2: ' . implode(' | ', $calls()));
$check(!str_contains($err, '[PAM-W003]') && Composer::version("{$cache}/pam/composer.phar") === '2.11.4', "the updated 2.2 cache still warns: {$err}");
$check(str_contains($err, 'with `composer self-update --2`...'), "the progress line must name the --2 update: {$err}");

// 6. The cached copy's version is asked once, then kept with its size and mtime.
$reset();
$fake("{$cache}/pam/composer.phar", '2.11.4');
$run();
$run();
$versions = count(array_filter($calls(), static fn (string $call): bool => str_ends_with($call, '--version --no-ansi')));
$check($versions === 1, "the cached Composer's version must be asked once, was asked {$versions} times");

// 7. PAM_COMPOSER is the user's choice: below the floor it runs, with the warning.
$reset();
$fake("{$root}/mine/composer.phar", '2.9.5');
putenv("PAM_COMPOSER={$root}/mine/composer.phar");
[$path, $err] = $run();
$check($path === "{$root}/mine/composer.phar" && str_contains($err, '[PAM-W003]') && str_contains($err, 'PAM_COMPOSER'), "PAM_COMPOSER 2.9.5 must run with a warning, got {$path}: {$err}");
$check(str_contains($err, 'update it with `composer self-update`,'), "PAM_COMPOSER 2.9.5 must get the plain self-update hint: {$err}");
// The 2.2 LTS line warns too, with the update that leaves it.
$fake("{$root}/mine/composer.phar", '2.2.34');
[$path, $err] = $run();
$check($path === "{$root}/mine/composer.phar" && str_contains($err, '[PAM-W003]') && str_contains($err, 'Composer 2.2.34, below 2.11.4')
    && str_contains($err, '`composer self-update --2`'), "PAM_COMPOSER 2.2.34 must run with the --2 hint, got {$path}: {$err}");
$fake("{$root}/mine/composer.phar", '2.11.4');
[$path, $err] = $run();
$check($err === '', "PAM_COMPOSER 2.11.4 must run silently: {$err}");
// A wrapper that does not answer --version (the e2e cases' fakes) runs silently too.
file_put_contents("{$root}/mine/wrapper.php", "<?php\necho 'not a Composer';\nexit(2);\n");
putenv("PAM_COMPOSER={$root}/mine/wrapper.php");
[$path, $err] = $run();
$check($path === "{$root}/mine/wrapper.php" && $err === '', "a PAM_COMPOSER without a version must run silently: {$err}");
putenv("PAM_COMPOSER={$root}/mine/composer.phar");

// 8. pam doctor's view, without downloading or updating anything.
$inspected = Composer::inspect();
$check($inspected === ['source' => 'PAM_COMPOSER', 'path' => "{$root}/mine/composer.phar", 'version' => '2.11.4', 'status' => 'ok'], 'inspect(PAM_COMPOSER): ' . json_encode($inspected));
putenv('PAM_COMPOSER');
$reset();
$fake("{$bin}/composer", '2.9.5');
$inspected = Composer::inspect();
$check($inspected === ['source' => 'PATH', 'path' => "{$bin}/composer", 'version' => '2.9.5', 'status' => 'warn'], 'inspect(PATH): ' . json_encode($inspected));
$reset();
putenv("PATH={$bin}");
$inspected = Composer::inspect();
putenv("PATH={$bin}:/usr/bin:/bin");
$check($inspected['source'] === 'none' && $inspected['status'] === 'missing', 'inspect(none): ' . json_encode($inspected));

// 9. The report contract (the PHP side of `pam doctor --validate`): the
// composer field is optional, and checked when present.
$caseRoot = dirname(__DIR__, 3) . '/tests/e2e/cases/cli-a-doctor-validate-composer';
foreach (['report.json' => null, 'report-2.2.30.json' => null, 'inconsistent.json' => 'composer.source, composer.status and composer.path are inconsistent'] as $file => $error) {
    try {
        \Pam\Cli\Doctor\Contract::validate(json_decode((string) file_get_contents("{$caseRoot}/{$file}"), false, 512, JSON_THROW_ON_ERROR));
        $check($error === null, "{$file} must be rejected: {$error}");
    } catch (Fail $failure) {
        $check($failure->getMessage() === $error, "{$file}: " . $failure->getMessage());
    }
}

exec('rm -rf ' . escapeshellarg($root));
echo "composer floor: " . ($failures === 0 ? 'ok' : "{$failures} failures") . "\n";
exit($failures > 0 ? 1 : 0);
