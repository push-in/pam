<?php

declare(strict_types=1);

namespace Pam\Cli\Ops;

/**
 * How to invoke this `pam` again (for pamd, __manager_local, dev children,
 * test runners). PHP_BINARY is the pam executable. PAM_CLI_ENTRY (test
 * scaffolding) inserts the PHP entry script when the binary does not route
 * commands to the PHP CLI by itself. PAM_CLI_RUNTIME overrides the binary
 * used for `pam start` (testing against a core without `start`).
 */
final class Executable
{
    public static function path(): string
    {
        return PHP_BINARY;
    }

    /** @return list<string> */
    public static function self(): array
    {
        $entry = getenv('PAM_CLI_ENTRY');
        return is_string($entry) && $entry !== '' ? [PHP_BINARY, $entry] : [PHP_BINARY];
    }

    /** @return list<string> */
    public static function runtime(): array
    {
        $runtime = getenv('PAM_CLI_RUNTIME');
        return is_string($runtime) && $runtime !== '' ? [$runtime] : self::self();
    }
}
