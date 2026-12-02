<?php

declare(strict_types=1);

namespace Pam\Cli;

/** Version of the running `pam` binary. */
final class Version
{
    /** PAMC_VERSION of c/src/pamc.h; PAM_VERSION overrides it (tests, packaging). */
    public const CURRENT = '3.0.0-dev';

    public static function current(): string
    {
        $override = getenv('PAM_VERSION');
        return is_string($override) && $override !== '' ? $override : self::CURRENT;
    }
}
