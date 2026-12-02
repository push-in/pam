<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Ship\Project;
use Pam\Cli\Ship\Release as Gates;
use Pam\Cli\Ship\Runtime;

/** `pam release [--check]`: every local release gate, then `pam package`. */
final class Release implements Command
{
    public static function names(): array
    {
        return ['release'];
    }

    public function run(array $args, Io $io): int
    {
        $checkOnly = false;
        if ($args !== []) {
            if ($args[0] !== '--check') {
                throw Runtime::fail("unknown release option: {$args[0]}");
            }
            $checkOnly = true;
        }
        if (count($args) > 1) {
            throw Runtime::fail('release accepts only --check');
        }
        $project = Project::current() ?? throw Runtime::fail('`pam release` must run inside a PAM project');
        return Gates::release($project, $checkOnly, $io);
    }
}
