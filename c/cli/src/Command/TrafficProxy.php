<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Ops\Manager\Daemon;
use Pam\Cli\Ops\Manager\TrafficProxy as Ingress;

/** Hidden `pam __traffic_proxy CONFIG STATE METRICS`: the detached release traffic ingress. */
final class TrafficProxy implements Command
{
    public static function names(): array
    {
        return ['__traffic_proxy'];
    }

    public function run(array $args, Io $io): int
    {
        return Daemon::guard(static function () use ($args): int {
            if (count($args) !== 3) {
                throw new \RuntimeException('__traffic_proxy requires config, state and metrics paths');
            }
            return Ingress::serve($args[0], $args[1], $args[2]);
        });
    }
}
