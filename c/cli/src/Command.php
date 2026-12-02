<?php

declare(strict_types=1);

// Test scaffolding for part C; part A provides the real contract.

namespace Pam\Cli;

interface Command
{
    /** @return list<string> */
    public static function names(): array;

    /** @param list<string> $args */
    public function run(array $args, Io $io): int;
}
