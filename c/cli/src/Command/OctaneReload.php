<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Ship\PackageCommand;

/** `pam octane:reload`: provided by pushinbr/pam-octane's `bin/pam-octane` (see PackageCommand). */
final class OctaneReload extends PackageCommand
{
    public static function names(): array
    {
        return ['octane:reload'];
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
