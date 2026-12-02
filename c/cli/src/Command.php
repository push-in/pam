<?php

declare(strict_types=1);

namespace Pam\Cli;

/** Test scaffolding (replaced by part A). */
interface Command
{
    /** @return list<string> */
    public static function names(): array;

    /** @param list<string> $args */
    public function run(array $args, Io $io): int;
}
