<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Ecosystem\Quality;
use Pam\Cli\Fail;
use Pam\Cli\Io;
use Pam\Cli\Project;

/** `pam format [--check] [paths...]`. */
final class Format implements Command
{
    public static function names(): array
    {
        return ['format'];
    }

    public function run(array $args, Io $io): int
    {
        $project = Project::current() ?? throw new Fail('`pam format` must run inside a PAM project');
        $check = false;
        $paths = [];
        foreach ($args as $argument) {
            if ($argument === '--check') {
                $check = true;
            } else {
                $paths[] = $argument;
            }
        }
        return Quality::format($project->root, $check, $paths === [] ? Quality::defaultSources($project->root) : $paths);
    }
}
