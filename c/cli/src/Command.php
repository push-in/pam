<?php

declare(strict_types=1);

namespace Pam\Cli;

/**
 * A `pam` tooling command. Implementations live in src/Command/<Name>.php
 * (class Pam\Cli\Command\<Name>) and are discovered by the Registry.
 */
interface Command
{
    /** @return list<string> names and aliases, e.g. ['init', 'new'] or ['make:controller'] */
    public static function names(): array;

    /** @param list<string> $args arguments after the command name */
    public function run(array $args, Io $io): int;
}
