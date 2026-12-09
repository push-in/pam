<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Artifacts;
use Pam\Cli\Command;
use Pam\Cli\Doctor\Contract;
use Pam\Cli\Doctor\Diagnostics;
use Pam\Cli\Fail;
use Pam\Cli\Io;
use Pam\Cli\Json;
use Pam\Cli\Paths;
use Pam\Cli\Process;
use Pam\Cli\Project;

/** `pam doctor [--fix] [--ci] [--json] [--schema] [--validate REPORT] [PATH]` (port of main.rs + doctor.rs). */
final class Doctor implements Command
{
    public static function names(): array
    {
        return ['doctor'];
    }

    public function run(array $args, Io $io): int
    {
        $fix = $ci = $json = $schema = false;
        $validate = null;
        $target = null;
        for ($i = 0, $count = count($args); $i < $count; $i++) {
            $argument = $args[$i];
            switch ($argument) {
                case '--fix':
                    $fix = true;
                    break;
                case '--ci':
                    $ci = true;
                    break;
                case '--json':
                    $json = true;
                    break;
                case '--schema':
                    $schema = true;
                    break;
                case '--validate':
                    if ($validate !== null) {
                        throw new Fail('doctor --validate accepts exactly one report path');
                    }
                    if (!isset($args[$i + 1])) {
                        throw new Fail('doctor --validate requires a report path');
                    }
                    $validate = $args[++$i];
                    break;
                default:
                    if (str_starts_with($argument, '-')) {
                        throw new Fail("unknown doctor option: {$argument}");
                    }
                    if ($target !== null) {
                        throw new Fail('doctor accepts at most one project path');
                    }
                    $target = $argument;
            }
        }

        if ($schema) {
            if ($fix || $ci || $json || $validate !== null || $target !== null) {
                throw new Fail('doctor --schema must be used alone');
            }
            $document = Json::decode(Paths::read(Paths::cliRoot() . '/schemas/doctor-report.schema.json'), 'embedded doctor schema');
            $io->line(Json::pretty(Json::sorted($document)));
            return 0;
        }
        if ($validate !== null) {
            if ($fix || $ci || $json || $target !== null) {
                throw new Fail('doctor --validate must be used with exactly one report path');
            }
            Contract::validateFile($validate);
            $io->line("Doctor report valid (schema 1): {$validate}");
            return 0;
        }
        if ($ci) {
            putenv('PAM_COLOR=never');
            $io = new Io($io->jsonErrors());
        }
        $target = self::resolveTarget($target ?? '.');
        if ($json) {
            if ($fix) {
                throw new Fail('doctor --json cannot be combined with --fix; repair first, then audit');
            }
            return self::json($target, $io);
        }

        $project = Project::discover($target);
        if ($fix) {
            if ($project === null) {
                throw new Fail('`pam doctor --fix` requires a recognizable PAM project');
            }
            if ($project->ensureManifest()) {
                $io->line('Created ' . Paths::join($project->root, 'pam.json'));
            }
            if (self::repairDependencies($project->root, $io)) {
                $io->line("Installed the project's locked Composer dependencies.");
            }
        }
        $project?->validate();
        if (function_exists('pam_cli_lean') && pam_cli_lean()) {
            // The audit loads the project and reports on the engine running
            // it: continue on the full one (every extension, runtime prelude),
            // past the repairs already done here.
            $environment = Process::environment();
            $environment['PAM_CLI_FULL_ENGINE'] = '1';
            return Process::replace(Paths::binary(), ['doctor', ...array_values(array_diff($args, ['--fix']))], $environment);
        }
        try {
            return (new Diagnostics($io))->run($target);
        } catch (Fail $error) {
            throw $error->kind === Fail::COMMAND ? new Fail($error->getMessage(), Fail::DOCTOR) : $error;
        }
    }

    /** `resolve_target`: canonical path or PAM-E001. */
    public static function resolveTarget(string $target): string
    {
        $resolved = realpath($target);
        if ($resolved === false) {
            throw Fail::cannotOpen($target, file_exists($target) || is_link($target) ? 13 : 2);
        }
        return $resolved;
    }

    private static function json(string $target, Io $io): int
    {
        $output = Process::capture([Paths::binary(), 'doctor', '--ci', $target]);
        $project = Project::discover($target);
        $context = $project === null ? null : Artifacts::diagnosticContext($project);
        $healthy = $output['code'] === 0;
        if ($healthy && $project !== null) {
            $action = [
                'actionCode' => 1,
                'arguments' => ['dev'],
                'command' => 'pam dev',
                'summary' => 'Start the contextual development session',
                'verificationCommand' => 'pam doctor --json',
            ];
        } elseif ($healthy) {
            $action = [
                'actionCode' => 1,
                'arguments' => [$target],
                'command' => "pam {$target}",
                'summary' => 'Run the verified PHP target',
                'verificationCommand' => "pam doctor {$target} --json",
            ];
        } elseif ($project !== null) {
            $action = [
                'actionCode' => 2,
                'arguments' => ['doctor', '--fix'],
                'command' => 'pam doctor --fix',
                'summary' => 'Repair the active project',
                'verificationCommand' => 'pam doctor --json',
            ];
        } else {
            $action = [
                'actionCode' => 3,
                'arguments' => ['doctor', $target],
                'command' => "pam doctor {$target}",
                'summary' => 'Inspect the target diagnostics',
                'verificationCommand' => "pam doctor {$target} --json",
            ];
        }
        try {
            $composer = Composer::inspect();
        } catch (Fail) {
            $composer = null;
        }
        $io->line(Json::pretty(Json::sorted([
            'composer' => $composer,
            'diagnostics' => rtrim(mb_scrub($output['stdout'], 'UTF-8')),
            'errors' => rtrim(mb_scrub($output['stderr'], 'UTF-8')),
            'exitCode' => $output['code'],
            'healthy' => $healthy,
            'nextActions' => [$action],
            'project' => $context,
            'projectType' => $project?->kind,
            'resultCode' => $healthy ? 1 : 2,
            'root' => $project?->root,
            'schema' => 1,
            'schemaVersion' => 1,
            'target' => $target,
        ])));
        return $healthy ? 0 : 1;
    }

    /** ecosystem.rs repair_dependencies: locked Composer install when vendor/ is missing. */
    private static function repairDependencies(string $root, Io $io): bool
    {
        if (!is_file($root . '/composer.json') || is_file($root . '/vendor/autoload.php')) {
            return false;
        }
        $io->line('Composer dependencies are missing; validating the locked install...');
        foreach ([
            [['install', '--dry-run', '--no-interaction'], 'Composer install preflight'],
            [['install', '--no-interaction', '--prefer-dist'], 'Composer install'],
        ] as [$arguments, $operation]) {
            $status = Process::run([Paths::binary(), 'composer', ...$arguments], $root);
            if ($status !== 0) {
                throw new Fail("{$operation} failed with status {$status}");
            }
        }
        return true;
    }
}
