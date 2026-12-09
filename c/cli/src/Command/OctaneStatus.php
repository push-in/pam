<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Ship\PackageCommand;

/** `pam octane:status`: provided by pushinbr/pam-octane's `bin/pam-octane` (see PackageCommand). */
final class OctaneStatus extends PackageCommand
{
    public static function names(): array
    {
        return ['octane:status'];
    }
}
