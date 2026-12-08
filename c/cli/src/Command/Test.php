<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Ops\Args;
use Pam\Cli\Ops\Errors;
use Pam\Cli\Ops\Executable;
use Pam\Cli\Ops\Json;
use Pam\Cli\Ops\Project;
use Pam\Cli\Ops\Proc;
use Pam\Cli\Ship\Release;

/**
 * `pam test [target] [--pest|--phpunit] [runner arguments...]`
 * (the `test` branch of src/main.rs and commands::test).
 *
 * Without runner arguments, when composer.json declares a `test` script, it
 * runs that script through `pam composer run-script test`, the `composer test`
 * convention (like `npm test`). With runner arguments or --pest/--phpunit it
 * runs the project's Pest (preferred) or PHPUnit binary inside PAM from the
 * Composer root, in a child `pam <runner>` so this CLI process stays clean:
 * Composer would append the arguments to every command of a list script. At
 * the root of a product workspace it runs the tests of every surface and the
 * contract test.
 */
final class Test implements Command
{
    /**
     * Set while `pam test` runs the Composer `test` script, so that a script
     * which calls `pam test` itself runs the test runner instead of recursing.
     */
    private const SCRIPT_GUARD = 'PAM_TEST_COMPOSER_SCRIPT';

    public static function names(): array
    {
        return ['test'];
    }

    public function run(array $args, Io $io): int
    {
        $context = Project::current();
        if ($context !== null && $context['kind'] === Project::RAW && !is_file(Project::join($context['root'], 'composer.json'))) {
            if ($args !== []) {
                throw Errors::command('raw projects without Composer do not have a configured test runner');
            }
            $io->out("No test runner is configured for this raw PAM project; runtime contracts are covered by `pam doctor`.\n");
            return 0;
        }
        if ($context !== null && $context['kind'] === Project::PRODUCT && getcwd() === $context['root']) {
            if ($args !== []) {
                throw Errors::command('run `pam test` with a path or runner arguments from apps/server, apps/native or apps/desktop');
            }
            return self::product($context['root'], $io);
        }
        $target = isset($args[0]) && !str_starts_with($args[0], '-')
            ? Args::resolveTarget(array_shift($args))
            : Args::resolveTarget('.');

        try {
            $project = Project::composer($target);
        } catch (\RuntimeException $error) {
            throw Errors::command($error->getMessage());
        }
        if ($project === null) {
            throw Errors::command("no composer.json found from {$target}");
        }
        $forcePhpunit = in_array('--phpunit', $args, true);
        $forcePest = in_array('--pest', $args, true);
        if ($forcePhpunit && $forcePest) {
            throw Errors::command('choose only one of --pest or --phpunit');
        }
        $args = array_values(array_filter($args, static fn (string $argument): bool => $argument !== '--phpunit' && $argument !== '--pest'));
        $script = getenv(self::SCRIPT_GUARD) === false && self::hasTestScript($project['manifest']);
        if ($script && $args === [] && !$forcePhpunit && !$forcePest) {
            return self::composerScript($project['root']);
        }
        $pest = "{$project['vendor']}/pestphp/pest/bin/pest";
        $phpunit = "{$project['vendor']}/phpunit/phpunit/phpunit";
        $usingPest = !$forcePhpunit && ($forcePest || is_file($pest));
        $runner = !$forcePhpunit && $usingPest ? $pest : $phpunit;
        if (!is_file($runner)) {
            throw Errors::command($script
                ? "no test runner found in {$project['vendor']}; runner arguments need Pest or PHPUnit, and `pam test` without them runs the `test` script of composer.json"
                : "no test runner found in {$project['vendor']}; install Pest or PHPUnit with Composer, or declare a `test` script in composer.json");
        }
        if ($usingPest && !in_array('--fail-on-empty-test-suite', $args, true)) {
            $args[] = '--fail-on-empty-test-suite';
        }
        if (!is_dir($project['root'])) {
            throw Errors::command("cannot enter Composer project {$project['root']}: " . Args::osError($project['root']));
        }
        try {
            $status = Proc::foreground([Executable::path(), $runner, ...$args], null, $project['root']);
        } catch (\RuntimeException $error) {
            throw Errors::command($error->getMessage());
        }
        if ($usingPest && $status === 0) {
            $io->out("Pest completed successfully inside the Pam Embed SAPI.\n");
        }
        return $status;
    }

    /** composer.json declares a non-empty `test` script. */
    private static function hasTestScript(string $manifest): bool
    {
        $contents = @file_get_contents($manifest);
        if ($contents === false) {
            throw Errors::command("cannot read {$manifest}: " . Args::osError($manifest));
        }
        try {
            $composer = Json::decode($contents);
        } catch (\JsonException $error) {
            throw Errors::command("invalid {$manifest}: {$error->getMessage()}");
        }
        $script = is_array($composer) && is_array($composer['scripts'] ?? null) ? ($composer['scripts']['test'] ?? null) : null;
        return (is_string($script) && trim($script) !== '') || (is_array($script) && $script !== []);
    }

    /**
     * `pam composer run-script --timeout=0 test` from the Composer root. The
     * timeout is off because a test suite may run longer than Composer's
     * default of 300 seconds.
     */
    private static function composerScript(string $root): int
    {
        $environment = getenv();
        $environment[self::SCRIPT_GUARD] = '1';
        try {
            return Proc::foreground([Executable::path(), 'composer', 'run-script', '--timeout=0', 'test'], $environment, $root);
        } catch (\RuntimeException $error) {
            throw Errors::command($error->getMessage());
        }
    }

    /** Every surface of a product workspace, then its contract test; stops at the first failure. */
    private static function product(string $root, Io $io): int
    {
        foreach (Release::productTestCommands() as [$directory, $arguments]) {
            $io->out("\n$ (cd {$directory} && pam " . implode(' ', $arguments) . ")\n");
            fflush(STDOUT);
            try {
                $status = Proc::foreground([Executable::path(), ...$arguments], null, Project::join($root, $directory));
            } catch (\RuntimeException $error) {
                throw Errors::command($error->getMessage());
            }
            if ($status !== 0) {
                return $status;
            }
        }
        return 0;
    }
}
