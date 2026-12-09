<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Ship\PackageCommand;

/** `pam sign`: release-signing validation, provided by pushinbr/pam-native (see PackageCommand). */
final class Sign extends PackageCommand
{
    public static function names(): array
    {
        return ['sign'];
    }

    protected static function package(): string
    {
        return 'pushinbr/pam-native';
    }

    protected static function template(): string
    {
        return 'native';
    }
}
