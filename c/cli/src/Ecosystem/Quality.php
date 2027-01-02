<?php

declare(strict_types=1);

namespace Pam\Cli\Ecosystem;

use Pam\Cli\Fail;
use Pam\Cli\Io;
use Pam\Cli\Paths;
use Pam\Cli\Process;

/** Formatter, lint gates and dependency updates (port of src/quality.rs). */
final class Quality
{
    /** @param list<string> $paths */
    public static function format(string $project, bool $check, array $paths): int
    {
        $command = self::formatter($project, $check, $paths)
            ?? throw new Fail('no supported formatter is installed; PAM recognizes pam-native-format, Laravel Pint, PHP-CS-Fixer, and PHPCBF');
        return self::runPhpTool($project, $command[0], $command[1]);
    }

    public static function lint(string $project, Io $io): int
    {
        $gates = 0;
        if (self::formatter($project, true, []) !== null) {
            $gates++;
            // `pam format` resolves the project's source directories itself.
            $status = self::pam($project, ['format', '--check']);
            if ($status !== 0) {
                return $status;
            }
        }
        if (is_file(Paths::join($project, 'composer.json'))) {
            $gates++;
            $status = self::pam($project, ['composer', 'validate', '--strict', '--no-interaction']);
            if ($status !== 0) {
                return $status;
            }
        }
        $phpstan = Paths::join($project, 'vendor/bin/phpstan');
        if (is_file($phpstan)) {
            $paths = self::phpstanPaths($project);
            if ($paths === []) {
                $io->errLine('PHPStan has no phpstan.neon and the project none of app/, bootstrap/, database/, routes.php, src/, tests/.');
                $io->errLine($io->muted('  Fix: create phpstan.neon with the `paths` to analyse.', true));
            } elseif ($paths !== null) {
                $io->line('PHPStan has no phpstan.neon; analysing ' . implode(', ', $paths)
                    . '. Fix: list `paths` in phpstan.neon to choose them.');
            }
            return self::runPhpTool($project, $phpstan, ['analyse', '--no-progress', '--memory-limit=1G', ...($paths ?? [])]);
        }
        $io->line($gates === 0
            ? 'No optional formatter or static analyzer is installed; project contracts passed.'
            : 'Quality contracts passed. PHPStan is not installed; static analysis was skipped.');
        return 0;
    }

    /**
     * What `pam lint` passes to PHPStan: null when the project has a PHPStan
     * config (its `paths` decide), else the directories and files of the PAM
     * templates that exist. PHPStan without a config and without a path stops
     * with "At least one path must be specified to analyse".
     *
     * @return list<string>|null
     */
    public static function phpstanPaths(string $project): ?array
    {
        foreach (['phpstan.neon', 'phpstan.neon.dist', 'phpstan.dist.neon'] as $config) {
            if (is_file(Paths::join($project, $config))) {
                return null;
            }
        }
        $paths = [];
        foreach (['app', 'bootstrap', 'database', 'routes.php', 'src', 'tests'] as $path) {
            if (file_exists(Paths::join($project, $path))) {
                $paths[] = $path;
            }
        }
        return $paths;
    }

    /**
     * Source paths `pam format` and `pam lint` check when none are given:
     * `sources` in pam.json, else the existing PSR-4 directories of
     * composer.json (`autoload` and `autoload-dev`), else `src/` or `app/`.
     * An empty result lets the formatter apply its own default.
     *
     * @return list<string>
     */
    public static function defaultSources(string $project): array
    {
        $read = static function (string $name) use ($project): ?array {
            $source = @file_get_contents(Paths::join($project, $name));
            $value = $source === false ? null : json_decode($source, true);
            return is_array($value) ? $value : null;
        };
        // Relative paths inside the project only: no absolute path, no `..`.
        $relative = static function (mixed $path): ?string {
            if (!is_string($path)) {
                return null;
            }
            $trimmed = rtrim($path, '/');
            if ($trimmed === '') {
                return '.';
            }
            if ($trimmed[0] === '/' || str_contains($trimmed, "\0")) {
                return null;
            }
            foreach (explode('/', $trimmed) as $component) {
                if ($component === '..') {
                    return null;
                }
            }
            return $trimmed;
        };
        $sources = [];

        $declared = $read('pam.json')['sources'] ?? null;
        if (is_array($declared)) {
            foreach ($declared as $path) {
                $path = $relative($path);
                if ($path !== null && !in_array($path, $sources, true)) {
                    $sources[] = $path;
                }
            }
            if ($sources !== []) {
                return $sources;
            }
        }

        $manifest = $read('composer.json');
        foreach (['autoload', 'autoload-dev'] as $section) {
            $mappings = $manifest[$section]['psr-4'] ?? null;
            if (!is_array($mappings)) {
                continue;
            }
            foreach ($mappings as $value) {
                foreach (is_array($value) ? $value : [$value] as $path) {
                    $path = $relative($path);
                    if ($path === null || $path === 'vendor' || str_starts_with($path, 'vendor/')
                        || !is_dir(Paths::join($project, $path)) || in_array($path, $sources, true)) {
                        continue;
                    }
                    $sources[] = $path;
                }
            }
        }

        if ($sources === []) {
            foreach (['src', 'app'] as $fallback) {
                if (is_dir(Paths::join($project, $fallback))) {
                    return [$fallback];
                }
            }
        }
        return $sources;
    }

    public static function outdated(string $project, bool $direct): int
    {
        return Composer::run($project, $direct ? ['outdated', '--direct'] : ['outdated']);
    }

    /**
     * @param list<string> $paths
     * @return array{0: string, 1: list<string>}|null
     */
    private static function formatter(string $project, bool $check, array $paths): ?array
    {
        $binary = static fn (string $name): string => Paths::join($project, 'vendor/bin/' . $name);
        if (is_file($native = $binary('pam-native-format'))) {
            return [$native, [...($check ? ['--check'] : []), ...($paths === [] ? ['src'] : $paths)]];
        }
        if (is_file($pint = $binary('pint'))) {
            return [$pint, [...($check ? ['--test'] : []), ...$paths]];
        }
        if (is_file($fixer = $binary('php-cs-fixer'))) {
            return [$fixer, ['fix', ...($check ? ['--dry-run', '--diff'] : []), ...($paths === [] ? ['.'] : $paths)]];
        }
        if (is_file($phpcbf = $binary($check ? 'phpcs' : 'phpcbf'))) {
            return [$phpcbf, $paths === [] ? ['.'] : $paths];
        }
        return null;
    }

    private static function pam(string $project, array $arguments): int
    {
        return Process::run([Paths::binary(), ...$arguments], $project, null, 'cannot run PAM quality gate');
    }

    /**
     * Composer bin proxies and PHAR tools own their bootstrap: they run in a
     * fresh embedded PHP without the application's autoloader (PAM_EXEC_ISOLATED).
     *
     * @param list<string> $arguments
     */
    private static function runPhpTool(string $project, string $tool, array $arguments): int
    {
        $environment = Process::environment();
        $environment['PAM_EXEC_ISOLATED'] = '1';
        return Process::run([Paths::binary(), 'exec', $tool, ...$arguments], $project, $environment);
    }
}
