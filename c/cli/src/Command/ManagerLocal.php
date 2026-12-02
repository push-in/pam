<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Ops\Errors;
use Pam\Cli\Ops\Manager\Commands;
use Pam\Cli\Ops\Manager\Daemon;

/** `pam __manager_local COMMAND ...`: what pamd runs for a client request (in the client's directory). */
final class ManagerLocal implements Command
{
    public static function names(): array
    {
        return ['__manager_local'];
    }

    public function run(array $args, Io $io): int
    {
        $command = array_shift($args);
        if ($command === null) {
            throw Errors::command('__manager_local command requires a value');
        }
        $class = Commands::LOCAL[$command] ?? throw Errors::command("unsupported PAM process-manager command: {$command}");
        return Daemon::runLocal(new $class(), $args, $io);
    }
}
