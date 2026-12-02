<?php

declare(strict_types=1);

namespace Pam\Cli\Ops;

use Pam\Cli\Fail;

/** The only place part B builds Fail exceptions (adapt here if the Fail contract changes). */
final class Errors
{
    /** CliError::Commands: PAM-E005, exit 70. */
    public static function command(string $message): Fail
    {
        return new Fail(Fail::COMMAND, $message);
    }

    /** CliError::Dev: PAM-E003, exit 70. */
    public static function dev(string $message): Fail
    {
        return new Fail(Fail::DEVELOPMENT, $message);
    }

    /** CliError::ScriptUnavailable: PAM-E001, exit 66. */
    public static function scriptUnavailable(string $message): Fail
    {
        return new Fail(Fail::SCRIPT_UNAVAILABLE, $message);
    }

    /** CliError::NotAFile: PAM-E002, exit 66. */
    public static function notAFile(string $message): Fail
    {
        return new Fail(Fail::NOT_A_FILE, $message);
    }
}
