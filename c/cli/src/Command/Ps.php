<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Ops\Manager\Daemon;
use Pam\Cli\Ops\Manager\LocalCommand;
use Pam\Cli\Ops\Manager\Manager;

/** `pam ps` (src/process_manager.rs). */
final class Ps implements Command, LocalCommand
{
    public static function names(): array
    {
        return ['ps'];
    }

    public function run(array $args, Io $io): int
    {
        return Daemon::dispatch('ps', $args, $io, $this);
    }

    public function local(array $args, Io $io): int
    {
        return Manager::list($args, $io);
    }
}
