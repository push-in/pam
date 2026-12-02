<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Fail;
use Pam\Cli\Io;
use Pam\Cli\Json;
use Pam\Cli\Project;

/** `pam commands [--json|--names]`: application and package commands. */
final class Commands implements Command
{
    public static function names(): array
    {
        return ['commands'];
    }

    public function run(array $args, Io $io): int
    {
        $json = $names = false;
        if (isset($args[0])) {
            match ($args[0]) {
                '--json' => $json = true,
                '--names' => $names = true,
                default => throw new Fail("unknown commands option: {$args[0]}"),
            };
        }
        if (count($args) > 1) {
            throw new Fail('commands accepts only --json or --names');
        }
        $project = Project::current() ?? throw new Fail('`pam commands` must run inside a PAM project');
        $commands = $project->registeredCommands();
        if ($names) {
            foreach ($commands as $command) {
                $io->line($command->name);
            }
        } elseif ($json) {
            $io->line(Json::pretty([
                'commands' => array_map(
                    static fn ($command): array => ['description' => $command->description, 'name' => $command->name],
                    $commands,
                ),
                'schema' => 1,
            ]));
        } elseif ($commands === []) {
            $io->line('No application or package commands are registered.');
        } else {
            foreach ($commands as $command) {
                $io->line(self::pad($command->name, 28) . ' ' . $command->description);
            }
        }
        return 0;
    }

    /** Rust `{:<N}` (pads by characters). */
    private static function pad(string $value, int $width): string
    {
        return $value . str_repeat(' ', max(0, $width - mb_strlen($value, 'UTF-8')));
    }
}
