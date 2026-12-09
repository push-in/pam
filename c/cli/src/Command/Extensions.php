<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Doctor\ExtensionProfile;
use Pam\Cli\Fail;
use Pam\Cli\Io;
use Pam\Cli\Json;

/** `pam extensions [--no-dev] [--json|--toml] [PATH]` (port of src/extension_profile.rs). */
final class Extensions implements Command
{
    public static function names(): array
    {
        return ['extensions'];
    }

    public function run(array $args, Io $io): int
    {
        $includeDev = true;
        $json = false;
        $toml = false;
        $target = null;
        foreach ($args as $argument) {
            if ($argument === '--no-dev') {
                $includeDev = false;
            } elseif ($argument === '--json') {
                $json = true;
            } elseif ($argument === '--toml') {
                $toml = true;
            } elseif (str_starts_with($argument, '-')) {
                throw new Fail("unknown extensions option: {$argument}");
            } elseif ($target === null) {
                $target = $argument;
            } else {
                throw new Fail('extensions accepts at most one project path');
            }
        }
        if ($json && $toml) {
            throw new Fail('extensions --json and --toml are mutually exclusive');
        }
        $report = ExtensionProfile::derive($target ?? '.', $includeDev);
        if ($json) {
            $io->line(Json::pretty($report));
        } elseif ($toml && $report['ready']) {
            self::toml($report, $io);
        } else {
            self::human($report, $io);
        }
        return $report['ready'] ? 0 : 1;
    }

    private static function human(array $report, Io $io): void
    {
        $static = ExtensionProfile::everyExtensionBuiltIn();
        $io->line('Composer PHP extension profile (schema 1)');
        $io->line("Project: {$report['projectRoot']}");
        $io->line('Requirements: ' . count($report['requirements']));
        $io->line('Built into PHP: ' . implode(', ', $report['builtinExtensions']));
        $io->line('Provided by packages: ' . implode(', ', $report['providedExtensions']));
        $io->line(($static ? 'Selection (built into this pam): ' : 'Dynamic selection: ') . implode(', ', $report['selectedExtensions']));
        if ($report['missingExtensions'] !== []) {
            $io->line('Missing: ' . implode(', ', $report['missingExtensions']));
            $io->line('Install the missing extensions and run `pam extensions` again.');
            return;
        }
        if ($static) {
            // Linux x86_64 and macOS link every extension into pam: nothing to isolate.
            $io->line('[PAM-W001] This pam has every PHP extension built in: --php-extension and the extension profile have no effect on it.');
            $io->line('Harden workers with disable_functions in an .ini file of PAM_PHP_INI_SCAN_DIR (docs/process-manager.md).');
            return;
        }
        if ($report['arguments'] === []) {
            $io->line('No --php-extension arguments are required by the locked project.');
        } else {
            $io->line('Review and append these explicit arguments to pam start or pam up:');
            $io->line('  ' . implode(' ', $report['arguments']));
        }
        $io->line('Compatible mode remains the default until you apply these arguments.');
    }

    private static function toml(array $report, Io $io): void
    {
        if (ExtensionProfile::everyExtensionBuiltIn()) {
            $io->line('# [PAM-W001] no effect on this pam: every PHP extension is built in (docs/process-manager.md)');
        }
        $extensions = implode(', ', array_map(static fn (string $extension): string => "\"{$extension}\"", $report['selectedExtensions']));
        $io->line('[applications.APP.php_extension_profile]');
        $io->line('kind_code = ' . ($report['includeDev'] ? 2 : 1));
        $io->line("manifest_sha256 = \"{$report['manifestSha256']}\"");
        $io->line("lock_sha256 = \"{$report['lockSha256']}\"");
        $io->line("lock_content_hash = \"{$report['lockContentHash']}\"");
        $io->line("extensions = [{$extensions}]");
    }
}
