<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Ops\Manager\RolloutCommand;

/** `pam traffic:promote` (src/process_manager.rs). */
final class TrafficPromote extends RolloutCommand
{
    protected const NAME = 'traffic:promote';
}
