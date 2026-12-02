<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Ship\Distribution;
use Pam\Cli\Ship\Runtime;

/** `pam distribution:sign <draft> --key <private-key> --output <manifest>`. */
final class DistributionSign implements Command
{
    public static function names(): array
    {
        return ['distribution:sign'];
    }

    public function run(array $args, Io $io): int
    {
        $draft = array_shift($args) ?? throw Runtime::fail('distribution:sign requires a draft manifest');
        $paths = ['--key' => null, '--output' => null];
        while ($args !== []) {
            $option = array_shift($args);
            if (!array_key_exists($option, $paths)) {
                throw Runtime::fail("unknown distribution:sign option: {$option}");
            }
            if ($paths[$option] !== null) {
                throw Runtime::fail("{$option} may be provided only once");
            }
            $paths[$option] = array_shift($args) ?? throw Runtime::fail("{$option} requires a path");
        }
        $key = $paths['--key'] ?? throw Runtime::fail('distribution:sign requires --key <private-key>');
        $output = $paths['--output'] ?? throw Runtime::fail('distribution:sign requires --output <manifest>');
        Distribution::sign($draft, $key, $output);
        $io->out("Signed distribution evidence: {$output}\n");
        return 0;
    }
}
