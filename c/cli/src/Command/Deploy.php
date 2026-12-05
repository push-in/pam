<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Ops\Manager\RolloutCommand;

/** `pam deploy` (src/process_manager.rs). */
final class Deploy extends RolloutCommand
{
    protected const NAME = 'deploy';
}
