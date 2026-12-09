<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Ship\PackageCommand;

/** `pam mobile <command>`: delegated to pushinbr/pam-native's `bin/pam-native` executable (see PackageCommand). */
final class Mobile extends PackageCommand
{
    public static function names(): array
    {
        return ['mobile'];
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
