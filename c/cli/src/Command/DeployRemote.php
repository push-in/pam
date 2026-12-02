<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Ship\RemoteDeploy;
use Pam\Cli\Ship\Runtime;

/** `pam deploy:remote HOST [options]`: ssh/rsync deploy with readiness-gated activation. */
final class DeployRemote implements Command
{
    public static function names(): array
    {
        return ['deploy:remote'];
    }

    public function run(array $args, Io $io): int
    {
        if (in_array($args[0] ?? null, ['--help', '-h'], true)) {
            return Runtime::focusedHelp('deploy:remote');
        }
        return RemoteDeploy::run($args, $io);
    }
}
