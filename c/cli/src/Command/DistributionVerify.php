<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Ship\Distribution;
use Pam\Cli\Ship\Json;
use Pam\Cli\Ship\Runtime;

/** `pam distribution:verify <manifest> [--json]`: offline evidence verification. */
final class DistributionVerify implements Command
{
    public static function names(): array
    {
        return ['distribution:verify'];
    }

    public function run(array $args, Io $io): int
    {
        $manifest = null;
        $json = false;
        foreach ($args as $argument) {
            if ($argument === '--json') {
                $json = true;
            } elseif (str_starts_with($argument, '-')) {
                throw Runtime::fail("unknown distribution:verify option: {$argument}");
            } elseif ($manifest !== null) {
                throw Runtime::fail('distribution:verify accepts exactly one manifest path');
            } else {
                $manifest = $argument;
            }
        }
        if ($manifest === null) {
            throw Runtime::fail('distribution:verify requires a manifest path');
        }
        $result = Distribution::verify($manifest);
        if ($json) {
            $io->out(Json::encode($result, true, true) . "\n");
        } else {
            $io->out(sprintf(
                "Distribution evidence valid (surface %d, platform %d, package %d): %s\n",
                $result['surfaceCode'],
                $result['platformCode'],
                $result['packageCode'],
                $manifest,
            ));
        }
        return 0;
    }
}
