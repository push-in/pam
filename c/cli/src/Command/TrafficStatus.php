<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Ops\Manager\RolloutCommand;

/** `pam traffic:status` (src/process_manager.rs). */
final class TrafficStatus extends RolloutCommand
{
    protected const NAME = 'traffic:status';
}
