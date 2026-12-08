<?php

declare(strict_types=1);

// `pam test` and the `test` script of composer.json: without runner arguments
// the script runs through `pam composer run-script` (a fake Composer here);
// runner arguments, --phpunit/--pest and PAM_TEST_COMPOSER_SCRIPT run the
// runner instead, since Composer would append the arguments to every command
// of a list script. At the root of a product workspace it tests every
// surface, then the contract.
$bin = is_link('/proc/self/exe') ? readlink('/proc/self/exe') : PHP_BINARY; // PHP_BINARY: macOS has no /proc
$case = getcwd();

/** @return array{code: int, stdout: string, stderr: string} */
function pam(array $argv, string $cwd, array $env = []): array
{
    global $bin;
    $out = tempnam(sys_get_temp_dir(), 'pam-e2e-out');
    $err = tempnam(sys_get_temp_dir(), 'pam-e2e-err');
    $environment = getenv();
    unset($environment['PAM_TEST_COMPOSER_SCRIPT']);
    foreach ($env as $name => $value) {
        $environment[$name] = $value;
    }
    $process = proc_open([$bin, ...$argv], [['file', '/dev/null', 'r'], ['file', $out, 'w'], ['file', $err, 'w']], $pipes, $cwd, $environment);
    $code = proc_close($process);
    $result = ['code' => $code, 'stdout' => file_get_contents($out), 'stderr' => file_get_contents($err)];
    unlink($out);
    unlink($err);
    return $result;
}

function step(string $title, array $argv, string $cwd, array $env = []): void
{
    $result = pam($argv, $cwd, $env);
    echo "## {$title}\n", '$ pam ', implode(' ', $argv), "\n[exit {$result['code']}]\n", $result['stdout'];
    if ($result['stderr'] !== '') {
        echo "[stderr]\n", $result['stderr'];
    }
    echo "\n";
}

function write(string $path, string $contents): void
{
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }
    file_put_contents($path, $contents);
}

function manifest(array $document): string
{
    return json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
}

// The fake Composer prints its arguments, the directory it runs in and the
// guard, and fails in the directory named by FAKE_COMPOSER_FAIL_IN.
write("{$case}/fake-composer.php", <<<'PHP'
<?php
echo 'composer ', json_encode(array_slice($argv, 1)), ' in ', basename(getcwd()), ' guard=', getenv('PAM_TEST_COMPOSER_SCRIPT') ?: '-', "\n";
exit(getenv('FAKE_COMPOSER_FAIL_IN') === basename(getcwd()) ? 5 : 0);
PHP);
$composer = ['PAM_COMPOSER' => "{$case}/fake-composer.php"];
$runner = <<<'PHP'
<?php
echo 'phpunit ', json_encode(array_slice($argv, 1)), ' in ', basename(getcwd()), "\n";
exit(4);
PHP;

$app = "{$case}/app";
write("{$app}/composer.json", manifest(['require' => new stdClass(), 'scripts' => ['test' => 'phpunit']]));
write("{$app}/vendor/phpunit/phpunit/phpunit", $runner);
step('the test script runs through Composer', ['test'], $app, $composer);
step('runner arguments run the runner', ['test', '--filter', 'Example'], $app, $composer);
step('--phpunit runs PHPUnit, not the script', ['test', '--phpunit'], $app, $composer);
step('inside the script, pam test runs the runner', ['test'], $app, [...$composer, 'PAM_TEST_COMPOSER_SCRIPT' => '1']);

$list = "{$case}/list";
write("{$list}/composer.json", manifest(['require' => new stdClass(), 'scripts' => ['test' => ['@php clear.php --ansi', '@php tests.php']]]));
write("{$list}/vendor/phpunit/phpunit/phpunit", $runner);
step('a list script runs through Composer', ['test'], $list, $composer);
step('runner arguments never reach a list script', ['test', '--filter', 'Example'], $list, $composer);

$plain = "{$case}/plain";
write("{$plain}/composer.json", manifest(['require' => new stdClass(), 'scripts' => ['test' => []]]));
write("{$plain}/vendor/phpunit/phpunit/phpunit", $runner);
step('an empty test script falls back to the runner', ['test'], $plain, $composer);

$scriptOnly = "{$case}/script-only";
write("{$scriptOnly}/composer.json", manifest(['require' => new stdClass(), 'scripts' => ['test' => '@php tests/run.php']]));
step('runner arguments without a runner explain the script', ['test', '--filter', 'Example'], $scriptOnly, $composer);

$product = "{$case}/product";
write("{$product}/pam.json", manifest(['schema' => 1, 'type' => 6, 'name' => 'shop', 'version' => '1.0.0', 'workspace' => [
    'surfaceCodes' => [1, 2, 3],
    'contractPath' => 'packages/contracts',
    'designTokenPath' => 'packages/contracts/design-tokens.json',
]]));
write("{$product}/packages/contracts/tests/contract.php", "<?php\necho \"contract verified\\n\";\n");
foreach (['server' => 1, 'native' => 2, 'desktop' => 4] as $surface => $type) {
    write("{$product}/apps/{$surface}/pam.json", manifest(['schema' => 1, 'type' => $type, 'name' => $surface, 'version' => '1.0.0']));
    write("{$product}/apps/{$surface}/composer.json", manifest(['require' => new stdClass(), 'scripts' => ['test' => 'phpunit']]));
}
step('a product workspace tests every surface, then the contract', ['test'], $product, $composer);
step('a failing surface stops the run with its status', ['test'], $product, [...$composer, 'FAKE_COMPOSER_FAIL_IN' => 'native']);
step('runner arguments need a surface', ['test', '--filter', 'Example'], $product, $composer);
