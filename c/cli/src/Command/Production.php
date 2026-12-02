<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Project;
use Pam\Cli\Ship\Runtime;

/** `pam production certify [options]`: the package-provided `production:certify` suite. */
final class Production implements Command
{
    public static function names(): array
    {
        return ['production'];
    }

    public function run(array $args, Io $io): int
    {
        if ($args === []) {
            throw Runtime::fail('usage: pam production certify [options]');
        }
        $action = array_shift($args);
        if ($action !== 'certify') {
            throw Runtime::fail("unknown production action: {$action}; expected certify");
        }
        $project = Project::current() ?? throw Runtime::fail('`pam production certify` must run inside a PAM project');
        $command = $project->findCommand('production:certify') ?? throw Runtime::fail(
            'this project does not provide production certification; install pushinbr/pam-native',
        );
        return $command->run($project, $args, $io);
    }
}
