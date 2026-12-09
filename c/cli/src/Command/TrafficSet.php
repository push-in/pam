<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Ops\Manager\RolloutCommand;

/** `pam traffic:set` (src/process_manager.rs). */
final class TrafficSet extends RolloutCommand
{
    protected const NAME = 'traffic:set';
}
