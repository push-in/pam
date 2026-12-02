<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Ops\Manager\Daemon;
use Pam\Cli\Ops\Manager\LocalCommand;
use Pam\Cli\Ops\Manager\Manager;
use Pam\Cli\Ops\Manager\MasterState;

/** `pam reload` (src/process_manager.rs). */
final class Reload implements Command, LocalCommand
{
    public static function names(): array
    {
        return ['reload'];
    }

    public function run(array $args, Io $io): int
    {
        return Daemon::dispatch('reload', $args, $io, $this);
    }

    public function local(array $args, Io $io): int
    {
        return Manager::signal($args, MasterState::RELOAD_SIGNAL, 'reloading', $io);
    }
}
