<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Ecosystem\Quality;
use Pam\Cli\Fail;
use Pam\Cli\Io;
use Pam\Cli\Project;

/** `pam outdated [--all]`: Composer outdated (direct requirements by default). */
final class Outdated implements Command
{
    public static function names(): array
    {
        return ['outdated'];
    }

    public function run(array $args, Io $io): int
    {
        $direct = true;
        foreach ($args as $argument) {
            if ($argument !== '--all') {
                throw new Fail("unknown outdated option: {$argument}");
            }
            $direct = false;
        }
        $project = Project::current() ?? throw new Fail('`pam outdated` must run inside a PAM project');
        return Quality::outdated($project->root, $direct);
    }
}
