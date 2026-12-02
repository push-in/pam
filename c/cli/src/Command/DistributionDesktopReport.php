<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Ship\Distribution;

/** `pam distribution:desktop-report`: native Desktop installer trust report. */
final class DistributionDesktopReport implements Command
{
    public static function names(): array
    {
        return ['distribution:desktop-report'];
    }

    public function run(array $args, Io $io): int
    {
        $output = Distribution::desktopReport(array_values($args));
        $io->out("Desktop platform verification: {$output}\n");
        return 0;
    }
}
