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
        return new Fail($message, Fail::COMMAND);
    }

    /**
     * PAM-E005, exit 70: a managed application exited before it was ready. The
     * remediation names its error log, where the application wrote why.
     */
    public static function exitedBeforeReadiness(string $message, string $errorLog): Fail
    {
        return new Fail($message, Fail::COMMAND, fix: "read {$errorLog}: the application wrote there why it exited");
    }

    /** CliError::Dev: PAM-E003, exit 70. */
    public static function dev(string $message): Fail
    {
        return new Fail($message, Fail::DEVELOPMENT);
    }

    /** CliError::ScriptUnavailable: PAM-E001, exit 66. */
    public static function scriptUnavailable(string $message): Fail
    {
        return new Fail($message, Fail::SCRIPT_UNAVAILABLE);
    }

    /** CliError::NotAFile: PAM-E002, exit 66. */
    public static function notAFile(string $message): Fail
    {
        return new Fail($message, Fail::NOT_A_FILE);
    }
}
