<?php

declare(strict_types=1);

namespace Pam\Cli\Ship;

use Pam\Cli\Command;
use Pam\Cli\Fail;
use Pam\Cli\Io;

/**
 * A command that a Composer package provides through `extra.pam.commands`
 * (pam-native: `sign`, `mobile`; pam-desktop: `desktop`; pam-octane:
 * `octane:*`). The Rust CLI has no built-in for these names: it runs the
 * project's registered command, and otherwise treats the name as a PHP
 * script path (so outside such a project the result is PAM-E001).
 */
abstract class PackageCommand implements Command
{
    public function run(array $args, Io $io): int
    {
        $name = static::names()[0];
        $project = Project::current();
        if ($project !== null) {
            $command = $project->command($name);
            if ($command !== null) {
                return $project->run($command, $args);
            }
        }
        return self::runAsScript($name, $args);
    }

    /** @param list<string> $args */
    public static function runAsScript(string $name, array $args): int
    {
        clearstatcache(true, $name);
        if (!file_exists($name)) {
            throw Runtime::unavailable("cannot open {$name}: " . Runtime::osError($name));
        }
        if (!is_file($name)) {
            throw new Fail(Fail::NOT_A_FILE, "{$name} is not a file");
        }
        return Runtime::passthru([Runtime::executable(), realpath($name), ...$args]);
    }
}
