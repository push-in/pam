<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Ops\Manager\RolloutCommand;

/** `pam traffic:start` (src/process_manager.rs). */
final class TrafficStart extends RolloutCommand
{
    protected const NAME = 'traffic:start';
}
