<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Ops\Manager\Daemon;
use Pam\Cli\Ops\Manager\LocalCommand;
use Pam\Cli\Ops\Manager\Manager;

/** `pam scale` (src/process_manager.rs). */
final class Scale implements Command, LocalCommand
{
    public static function names(): array
    {
        return ['scale'];
    }

    public function run(array $args, Io $io): int
    {
        return Daemon::dispatch('scale', $args, $io, $this);
    }

    public function local(array $args, Io $io): int
    {
        return Manager::scale($args, $io);
    }
}
