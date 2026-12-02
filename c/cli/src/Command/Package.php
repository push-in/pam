<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Ship\Project;
use Pam\Cli\Ship\Release;
use Pam\Cli\Ship\Runtime;

/** `pam package [--output DIR] [--entry FILE]`: a versioned archive and checksum. */
final class Package implements Command
{
    public static function names(): array
    {
        return ['package'];
    }

    public function run(array $args, Io $io): int
    {
        $project = Project::current() ?? throw Runtime::fail('`pam package` must run inside a PAM project');
        if ($project->kind === Project::PRODUCT) {
            return Release::packageProduct($project, $args, $io);
        }
        if ($project->kind === Project::NATIVE) {
            throw Runtime::fail('PAM Native commands require `pam composer require pushinbr/pam-native`');
        }
        return Release::packageServer($project, $args, $io);
    }
}
