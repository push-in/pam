<?php

declare(strict_types=1);

namespace Pam\Cli\Ship;

use Pam\Cli\Command;
use Pam\Cli\Fail;
use Pam\Cli\Io;
use Pam\Cli\Paths;
use Pam\Cli\Process;

/**
 * A command that a Composer package provides through `extra.pam.commands`
 * (pam-native: `sign`, `mobile`; pam-desktop: `desktop`; pam-octane:
 * `octane:*`). Application runs the project's registered command first; this
 * class is reached only when none is registered, and then does what the Rust
 * CLI did for these names: treat the name as a PHP script path (PAM-E001
 * when no such file exists).
 */
abstract class PackageCommand implements Command
{
    public function run(array $args, Io $io): int
    {
        $name = static::names()[0];
        clearstatcache(true, $name);
        if (is_file($name)) {
            return Process::replace(Paths::binary(), ['exec', $name, ...$args], Process::environment());
        }
        if (file_exists($name)) {
            throw new Fail("{$name} is not a file", Fail::NOT_A_FILE);
        }
        throw Fail::cannotOpen($name);
    }
}
