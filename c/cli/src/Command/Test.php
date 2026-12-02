<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Ops\Args;
use Pam\Cli\Ops\Errors;
use Pam\Cli\Ops\Executable;
use Pam\Cli\Ops\Project;
use Pam\Cli\Ops\Proc;

/**
 * `pam test [target] [--pest|--phpunit] [runner arguments...]`
 * (the `test` branch of src/main.rs and commands::test).
 *
 * Runs the project's Pest (preferred) or PHPUnit binary inside PAM from the
 * Composer root. The Rust CLI executed the runner in its own Embed process;
 * here it runs in a child `pam <runner>` so this CLI process stays clean.
 */
final class Test implements Command
{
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
        $pest = "{$project['vendor']}/pestphp/pest/bin/pest";
        $phpunit = "{$project['vendor']}/phpunit/phpunit/phpunit";
        $usingPest = !$forcePhpunit && ($forcePest || is_file($pest));
        $runner = !$forcePhpunit && $usingPest ? $pest : $phpunit;
        if (!is_file($runner)) {
            throw Errors::command("no test runner found in {$project['vendor']}; install Pest or PHPUnit with Composer");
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
}
