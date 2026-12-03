<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Ops\Manager\RolloutCommand;

/** `pam traffic:abort` (src/process_manager.rs). */
final class TrafficAbort extends RolloutCommand
{
    protected const NAME = 'traffic:abort';
}
