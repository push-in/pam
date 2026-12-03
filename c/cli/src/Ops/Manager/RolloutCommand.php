<?php

declare(strict_types=1);

namespace Pam\Cli\Ops\Manager;

use Pam\Cli\Command;
use Pam\Cli\Io;

/** A release command (deploy, rollback, traffic:*): daemon-managed, arguments checked like Rust, body not ported yet. */
abstract class RolloutCommand implements Command, LocalCommand
{
    protected const NAME = '';

    public static function names(): array
    {
        return [static::NAME];
    }

    public function run(array $args, Io $io): int
    {
        return Daemon::dispatch(static::NAME, $args, $io, $this);
    }

    public function local(array $args, Io $io): int
    {
        Rollout::parse(static::NAME, $args);
        throw new \RuntimeException('`' . static::NAME . '` is not available in the C core yet');
    }
}
