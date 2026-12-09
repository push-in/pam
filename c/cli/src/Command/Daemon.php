<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Ops\Manager\Daemon as Pamd;
use Pam\Cli\Ops\Manager\LocalCommand;
use Pam\Cli\Ops\Manager\Manager;

/** `pam daemon` (src/process_manager.rs). */
final class Daemon implements Command, LocalCommand
{
    public static function names(): array
    {
        return ['daemon'];
    }

    public function run(array $args, Io $io): int
    {
        return Pamd::dispatch('daemon', $args, $io, $this);
    }

    public function local(array $args, Io $io): int
    {
        return Manager::daemon($args, $io);
    }
}
