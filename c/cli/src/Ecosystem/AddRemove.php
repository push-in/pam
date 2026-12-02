<?php

declare(strict_types=1);

namespace Pam\Cli\Ecosystem;

use Pam\Cli\Command;
use Pam\Cli\Fail;
use Pam\Cli\Io;
use Pam\Cli\Paths;
use Pam\Cli\Project;

/**
 * `pam add|remove <vendor/package>` (legacy Composer aliases) and
 * `pam add|remove target <name>` (PAM Native targets).
 */
abstract class AddRemove implements Command
{
    abstract protected function adding(): bool;

    public function run(array $args, Io $io): int
    {
        $verb = $this->adding() ? 'add' : 'remove';
        if ($args === []) {
            throw new Fail("pam {$verb} requires a capability name");
        }
        $capability = $args[0];
        if ($capability === 'target') {
            if (!isset($args[1])) {
                throw new Fail("pam {$verb} target requires a target: android, ios, android-tv, tizen or webos");
            }
            if (count($args) > 2) {
                throw new Fail("pam {$verb} target accepts one target at a time");
            }
            $project = Project::current();
            if ($project === null || !is_file(Paths::join($project->root, 'pam-native.json'))) {
                throw new Fail("`pam {$verb} target` must run inside a PAM Native app (pam-native.json)");
            }
            return NativeTargets::change($project->root, $args[1], $this->adding(), $io);
        }
        if (count($args) > 1) {
            throw new Fail("pam {$verb} accepts one capability at a time");
        }
        $project = Project::current() ?? throw new Fail("`pam {$verb}` must run inside a PAM project");
        return $this->adding()
            ? Composer::add($project->root, $capability, $io)
            : Composer::remove($project->root, $capability, $io);
    }
}
