<?php

declare(strict_types=1);

namespace Pam\Cli\Ecosystem;

use Pam\Cli\Fail;
use Pam\Cli\Io;
use Pam\Cli\Paths;
use Pam\Cli\Process;
use Pam\Cli\Project;
use Pam\Cli\Text;

/** Composer-backed ecosystem operations (port of src/ecosystem.rs). */
final class Composer
{
    /** `pam composer <arguments>` in $directory with inherited stdio; returns its status. */
    public static function run(string $directory, array $arguments): int
    {
        return Process::run([Paths::binary(), 'composer', ...$arguments], $directory, null, 'cannot run Composer');
    }

    /** Runs Composer and fails with "<operation> failed with status N". */
    public static function success(string $directory, array $arguments, string $operation): void
    {
        $status = self::run($directory, $arguments);
        if ($status !== 0) {
            throw new Fail("{$operation} failed with status {$status}");
        }
    }

    /** vendor/package of a requirement such as vendor/package:^1.0. */
    public static function packageName(string $requirement): string
    {
        $colon = strpos($requirement, ':');
        $name = $colon === false ? $requirement : substr($requirement, 0, $colon);
        $parts = explode('/', $name);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '' || preg_match('#^[a-z0-9/._-]*$#', $name) !== 1) {
            throw new Fail(sprintf(
                '%s is not a Composer package; use vendor/package (for example pushinbr/pam-native-auth)',
                Text::debug($requirement),
            ));
        }
        return $name;
    }

    /** Sorted direct requirements (require + require-dev). @return list<string> */
    public static function installedPackages(string $project): array
    {
        $path = Paths::join($project, 'composer.json');
        if (!is_file($path)) {
            return [];
        }
        $manifest = Project::readJson($path);
        $names = [];
        foreach (['require', 'require-dev'] as $section) {
            if (is_array($manifest[$section] ?? null) && (!array_is_list($manifest[$section]) || $manifest[$section] === [])) {
                foreach (array_keys($manifest[$section]) as $name) {
                    $names[] = (string) $name;
                }
            }
        }
        $names = array_values(array_unique($names));
        sort($names, SORT_STRING);
        return $names;
    }

    public static function add(string $project, string $requested, Io $io): int
    {
        $name = self::packageName($requested);
        $io->line("Checking metadata for {$name}...");
        self::success($project, ['show', $name, '--all'], 'package metadata lookup');
        $io->line('Validating dependency compatibility without changing the project...');
        self::success($project, ['require', $requested, '--dry-run', '--no-interaction'], 'Composer dependency preflight');
        $io->line("Installing {$requested}...");
        self::success($project, ['require', $requested, '--no-interaction'], 'Composer install');
        $io->line("Installed {$name} with Composer.");
        return 0;
    }

    public static function remove(string $project, string $requested, Io $io): int
    {
        $name = self::packageName($requested);
        self::success($project, ['remove', $name, '--dry-run', '--no-interaction'], 'Composer removal preflight');
        self::success($project, ['remove', $name, '--no-interaction'], 'Composer removal');
        $io->line("Removed {$name} with Composer.");
        return 0;
    }

    /** Installs locked dependencies when vendor/ is missing; true when it ran. */
    public static function repairDependencies(string $project, Io $io): bool
    {
        if (!is_file(Paths::join($project, 'composer.json')) || is_file(Paths::join($project, 'vendor/autoload.php'))) {
            return false;
        }
        $io->line('Composer dependencies are missing; validating the locked install...');
        self::success($project, ['install', '--dry-run', '--no-interaction'], 'Composer install preflight');
        self::success($project, ['install', '--no-interaction', '--prefer-dist'], 'Composer install');
        return true;
    }
}
