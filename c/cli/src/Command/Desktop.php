<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Ship\PackageCommand;

/** `pam desktop <command>`: provided by pushinbr/pam-desktop (see PackageCommand). */
final class Desktop extends PackageCommand
{
    public static function names(): array
    {
        return ['desktop'];
    }

    protected static function package(): string
    {
        return 'pushinbr/pam-desktop';
    }

    protected static function template(): string
    {
        return 'desktop';
    }
}
