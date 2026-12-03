<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Ops\Manager\RolloutCommand;

/** `pam traffic:stop` (src/process_manager.rs). */
final class TrafficStop extends RolloutCommand
{
    protected const NAME = 'traffic:stop';
}
