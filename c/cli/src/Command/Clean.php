<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Artifacts;
use Pam\Cli\Command;
use Pam\Cli\Fail;
use Pam\Cli\Io;
use Pam\Cli\Project;

/** `pam clean [--all] [--dry-run] [--json] [path]`. */
final class Clean implements Command
{
    public static function names(): array
    {
        return ['clean'];
    }

    public function run(array $args, Io $io): int
    {
        $all = $dryRun = $json = false;
        $target = null;
        foreach ($args as $argument) {
            match (true) {
                $argument === '--all' => $all = true,
                $argument === '--dry-run' => $dryRun = true,
                $argument === '--json' => $json = true,
                str_starts_with($argument, '-') => throw new Fail("unknown clean option: {$argument}"),
                $target === null => $target = $argument,
                default => throw new Fail('clean accepts at most one project path'),
            };
        }
        $target ??= '.';
        $resolved = realpath($target);
        if ($resolved === false) {
            throw Fail::cannotOpen($target);
        }
        $project = Project::discoverCleanable($resolved)
            ?? throw new Fail('`pam clean` must target a PAM project or Rust workspace');
        return Artifacts::clean($project, $all, $dryRun, $json, $io);
    }
}
