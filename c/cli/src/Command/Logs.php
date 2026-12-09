<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Ops\Errors;
use Pam\Cli\Ops\Manager\Daemon;
use Pam\Cli\Ops\Manager\LocalCommand;
use Pam\Cli\Ops\Manager\Manager;

/**
 * `pam logs NAME [options]` (src/process_manager.rs logs). As in the Rust
 * CLI, `pam logs` without a leading application name is a script named
 * `logs`, so `pam logs --help` reports a missing script.
 */
final class Logs implements Command, LocalCommand
{
    public static function names(): array
    {
        return ['logs'];
    }

    public function run(array $args, Io $io): int
    {
        if ($args === [] || str_starts_with($args[0], '-')) {
            if (is_file('logs')) {
                pcntl_exec(PHP_BINARY, ['exec', 'logs', ...$args]);
            }
            if (file_exists('logs')) {
                throw Errors::notAFile('logs is not a file');
            }
            throw Errors::scriptUnavailable('cannot open logs: No such file or directory (os error 2)');
        }
        return Daemon::dispatch('logs', $args, $io, $this);
    }

    public function local(array $args, Io $io): int
    {
        return Manager::logs($args, $io);
    }
}
