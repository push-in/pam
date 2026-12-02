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
            $status = self::pam($project, ['format', '--check', 'src']);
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
            return self::runPhpTool($project, $phpstan, ['analyse', '--no-progress', '--memory-limit=1G']);
        }
        $io->line($gates === 0
            ? 'No optional formatter or static analyzer is installed; project contracts passed.'
            : 'Quality contracts passed. PHPStan is not installed; static analysis was skipped.');
        return 0;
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
