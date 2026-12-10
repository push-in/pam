<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Ship\PackageCommand;

/** `pam octane:stop`: provided by pushinbr/pam-octane's `bin/pam-octane` (see PackageCommand). */
final class OctaneStop extends PackageCommand
{
    public static function names(): array
    {
        return ['octane:stop'];
    }

    protected static function package(): string
    {
        return 'pushinbr/pam-octane';
    }

    protected static function template(): string
    {
        return 'laravel';
    }
}
