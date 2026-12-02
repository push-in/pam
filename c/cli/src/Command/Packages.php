<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Ecosystem\Composer;
use Pam\Cli\Fail;
use Pam\Cli\Io;
use Pam\Cli\Json;
use Pam\Cli\Project;

/** `pam packages [--json]`: direct Composer requirements of the project. */
final class Packages implements Command
{
    public static function names(): array
    {
        return ['packages'];
    }

    public function run(array $args, Io $io): int
    {
        $json = false;
        if (isset($args[0])) {
            if ($args[0] !== '--json') {
                throw new Fail("unknown packages option: {$args[0]}");
            }
            $json = true;
        }
        if (count($args) > 1) {
            throw new Fail('packages accepts only --json');
        }
        $project = Project::current();
        $installed = $project === null ? [] : Composer::installedPackages($project->root);
        if ($json) {
            $io->line(Json::pretty([
                'packages' => array_map(static fn (string $name): array => ['composer' => $name, 'installed' => true], $installed),
                'schema' => 1,
            ]));
            return 0;
        }
        if ($installed === []) {
            $io->line('No direct Composer packages are installed in this project.');
        }
        foreach ($installed as $name) {
            $io->line($name);
        }
        return 0;
    }
}
