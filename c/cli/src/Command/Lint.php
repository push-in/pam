<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Ecosystem\Quality;
use Pam\Cli\Fail;
use Pam\Cli\Io;
use Pam\Cli\Project;

/** `pam lint`: formatter check, composer validate, then PHPStan when installed. */
final class Lint implements Command
{
    public static function names(): array
    {
        return ['lint'];
    }

    public function run(array $args, Io $io): int
    {
        if ($args !== []) {
            throw new Fail('lint does not accept arguments');
        }
        $project = Project::current() ?? throw new Fail('`pam lint` must run inside a PAM project');
        return Quality::lint($project->root, $io);
    }
}
