<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Ops\Manager\Daemon;
use Pam\Cli\Ops\Manager\Ecosystem;
use Pam\Cli\Ops\Manager\LocalCommand;

/** `pam config:check` (src/process_manager.rs). */
final class ConfigCheck implements Command, LocalCommand
{
    public static function names(): array
    {
        return ['config:check'];
    }

    public function run(array $args, Io $io): int
    {
        return Daemon::dispatch('config:check', $args, $io, $this);
    }

    public function local(array $args, Io $io): int
    {
        return Ecosystem::check($args, $io);
    }
}
