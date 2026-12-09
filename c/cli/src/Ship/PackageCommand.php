<?php

declare(strict_types=1);

namespace Pam\Cli\Ship;

use Pam\Cli\Command;
use Pam\Cli\Fail;
use Pam\Cli\Io;
use Pam\Cli\Paths;
use Pam\Cli\Process;
use Pam\Cli\Project;

/**
 * A command that a Composer package provides through `extra.pam.commands`
 * (pam-native: `sign`, `mobile`; pam-desktop: `desktop`; pam-octane:
 * `octane:*`). Application runs
 * the project's registered command first; this class is reached only when
 * none is registered:
 * - a project named among the arguments by its own directory (`pam mobile
 *   doctor ../my-app`, as the pam-native docs write it) runs its own command,
 *   with that argument made absolute, because a package executable runs in its
 *   project's root;
 * - a PHP script of that name still runs, as the Rust CLI did;
 * - anything else is PAM-E005, saying what is missing (`pam <name> --help`
 *   is answered before, by Application).
 */
abstract class PackageCommand implements Command
{
    /** The package that provides the command, for the message. */
    abstract protected static function package(): string;

    /** The `pam init --template` value that creates such a project. */
    abstract protected static function template(): string;

    public function run(array $args, Io $io): int
    {
        $name = static::names()[0];
        foreach ($args as $index => $argument) {
            if ($argument === '' || $argument[0] === '-' || !is_dir($argument)) {
                continue;
            }
            // Only the project's own directory names it: discovery climbs to the
            // ancestors, and an input or output directory inside another project
            // (`pam sign … ../other-app/build`) must not pick that project's command.
            // Discovery starts from the absolute path, because the package's
            // command runs from its project's root (and finds its SDK there),
            // which a relative argument (`pam mobile doctor my-app`) left relative.
            $directory = realpath($argument);
            $project = $directory === false ? null : Project::discover($directory);
            if ($project === null || $directory !== realpath($project->root)) {
                continue;
            }
            $command = $project->findCommand($name);
            if ($command !== null) {
                $args[$index] = $directory;
                return $command->run($project, $args, $io);
            }
        }
        clearstatcache(true, $name);
        if (is_file($name)) {
            return Process::replace(Paths::binary(), ['exec', $name, ...$args], Process::environment());
        }
        if (file_exists($name)) {
            throw new Fail("{$name} is not a file", Fail::NOT_A_FILE);
        }
        $package = static::package();
        $current = Project::current();
        if ($current !== null) {
            throw new Fail(
                "this {$current->label()} project does not provide `pam {$name}`: run `pam composer install`, or add {$package} "
                . "with `pam composer require {$package}`",
                Fail::COMMAND,
            );
        }
        throw new Fail(
            "`pam {$name}` runs inside a project that requires {$package}, or with that project's path as an "
            . 'argument; create one with `pam init --template ' . static::template() . '`',
            Fail::COMMAND,
        );
    }
}
