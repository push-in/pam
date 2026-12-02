<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Ops\Manager\Daemon;
use Pam\Cli\Ops\Manager\LocalCommand;
use Pam\Cli\Ops\Manager\Manager;

/** `pam describe` (src/process_manager.rs). */
final class Describe implements Command, LocalCommand
{
    public static function names(): array
    {
        return ['describe'];
    }

    public function run(array $args, Io $io): int
    {
        return Daemon::dispatch('describe', $args, $io, $this);
    }

    public function local(array $args, Io $io): int
    {
        return Manager::inspect('describe', $args, $io);
    }
}
