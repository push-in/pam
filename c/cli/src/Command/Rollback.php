<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Ops\Manager\RolloutCommand;

/** `pam rollback` (src/process_manager.rs). */
final class Rollback extends RolloutCommand
{
    protected const NAME = 'rollback';
}
