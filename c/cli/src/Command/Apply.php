<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Ops\Manager\Daemon;
use Pam\Cli\Ops\Manager\Ecosystem;
use Pam\Cli\Ops\Manager\LocalCommand;

/** `pam apply` (src/process_manager.rs). */
final class Apply implements Command, LocalCommand
{
    public static function names(): array
    {
        return ['apply'];
    }

    public function run(array $args, Io $io): int
    {
        return Daemon::dispatch('apply', $args, $io, $this);
    }

    public function local(array $args, Io $io): int
    {
        return Ecosystem::reconcile($args, true, $io);
    }
}
