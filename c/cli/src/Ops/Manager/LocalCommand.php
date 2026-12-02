<?php

declare(strict_types=1);

namespace Pam\Cli\Ops\Manager;

use Pam\Cli\Io;

/** A process-manager command body: runs in this process (directly, or inside pamd's `__manager_local`). */
interface LocalCommand
{
    /** @param list<string> $args arguments after the command name */
    public function local(array $args, Io $io): int;
}
