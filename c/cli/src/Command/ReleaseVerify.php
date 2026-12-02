<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Ship\Project;
use Pam\Cli\Ship\Release;
use Pam\Cli\Ship\Runtime;

/** `pam release:verify [manifest]`: offline check of a PAM Product release index. */
final class ReleaseVerify implements Command
{
    public static function names(): array
    {
        return ['release:verify'];
    }

    public function run(array $args, Io $io): int
    {
        $project = Project::current() ?? throw Runtime::fail('`pam release:verify` must run inside a PAM project');
        if ($project->kind !== Project::PRODUCT) {
            throw Runtime::fail('`pam release:verify` requires a PAM Product workspace');
        }
        if (count($args) > 1) {
            throw Runtime::fail('release:verify accepts at most one manifest path');
        }
        $manifest = $args === [] ? $project->root . '/dist/product-release.json' : Runtime::join($project->root, $args[0]);
        return Release::verifyProductRelease($project->root, $manifest, $io);
    }
}
