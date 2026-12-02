<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Ops\Manager\Daemon;
use Pam\Cli\Ops\Manager\LocalCommand;
use Pam\Cli\Ops\Manager\Pamd as Server;

/** `pam __pamd`: the per-user process-manager daemon (started by `pam daemon start` or on demand). */
final class Pamd implements Command, LocalCommand
{
    public static function names(): array
    {
        return ['__pamd'];
    }

    public function run(array $args, Io $io): int
    {
        return Daemon::runLocal($this, $args, $io);
    }

    public function local(array $args, Io $io): int
    {
        return Server::serve();
    }
}
