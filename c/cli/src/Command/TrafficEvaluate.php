<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Ops\Manager\RolloutCommand;

/** `pam traffic:evaluate` (src/process_manager.rs). */
final class TrafficEvaluate extends RolloutCommand
{
    protected const NAME = 'traffic:evaluate';
}
