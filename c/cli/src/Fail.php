<?php

declare(strict_types=1);

namespace Pam\Cli;

/** Test scaffolding (replaced by part A). CLI error with a kind from c/src/pamc.h. */
final class Fail extends \RuntimeException
{
    public const SCRIPT_UNAVAILABLE = 1;
    public const NOT_A_FILE = 2;
    public const DEVELOPMENT = 3;
    public const CLUSTER = 4;
    public const COMMAND = 5;
    public const DOCTOR = 6;
    public const RUNTIME = 7;
    public const SERVER = 8;

    public function __construct(public readonly int $kind, string $message)
    {
        parent::__construct($message);
    }
}
