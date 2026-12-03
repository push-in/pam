<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Ops\Manager\RolloutCommand;

/** `pam deploy:history` (src/process_manager.rs). */
final class DeployHistory extends RolloutCommand
{
    protected const NAME = 'deploy:history';
}
