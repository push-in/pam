<?php

declare(strict_types=1);

namespace Pam\Cli\Ops;

/**
 * How to invoke this `pam` again (for pamd, __manager_local, dev children,
 * test runners). PHP_BINARY is the pam executable; the C binary routes the
 * tooling commands (hidden ones included) to the PHP CLI by itself.
 * PAM_CLI_RUNTIME overrides the binary used for `pam start` (to test `up`
 * against a core that does not implement `start` yet).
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
        return [PHP_BINARY];
    }

    /** @return list<string> */
    public static function runtime(): array
    {
        $runtime = getenv('PAM_CLI_RUNTIME');
        return is_string($runtime) && $runtime !== '' ? [$runtime] : self::self();
    }
}
