<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Ops\Manager\Daemon;
use Pam\Cli\Ops\Manager\LocalCommand;
use Pam\Cli\Ops\Manager\Manager;

/** `pam up` (src/process_manager.rs). */
final class Up implements Command, LocalCommand
{
    public static function names(): array
    {
        return ['up'];
    }

    public function run(array $args, Io $io): int
    {
        return Daemon::dispatch('up', $args, $io, $this);
    }

    public function local(array $args, Io $io): int
    {
        return Manager::up($args, $io);
    }
}
