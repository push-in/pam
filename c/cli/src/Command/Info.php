<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Artifacts;
use Pam\Cli\Command;
use Pam\Cli\Fail;
use Pam\Cli\Io;
use Pam\Cli\Json;
use Pam\Cli\Paths;
use Pam\Cli\Project;
use Pam\Cli\Text;
use Pam\Cli\Version;

/** `pam info [--json]` (port of project::info). */
final class Info implements Command
{
    public static function names(): array
    {
        return ['info'];
    }

    public function run(array $args, Io $io): int
    {
        $json = false;
        if (isset($args[0])) {
            if ($args[0] !== '--json') {
                throw new Fail("unknown info option: {$args[0]}");
            }
            $json = true;
        }
        if (count($args) > 1) {
            throw new Fail('info accepts only --json');
        }
        $project = Project::current() ?? throw new Fail('`pam info` must run inside a PAM project');

        $manifestPath = Paths::join($project->root, 'pam.json');
        $hasManifest = is_file($manifestPath);
        $manifest = $hasManifest ? Json::decode(Paths::read($manifestPath), $manifestPath) : null;
        $field = static fn (string $key): mixed => $manifest instanceof \stdClass || !is_array($manifest) ? null : ($manifest[$key] ?? null);
        $development = Artifacts::developmentArtifacts($project);
        $footprint = Artifacts::footprint($project);
        $budget = Artifacts::budgetReport($footprint);
        $next = Artifacts::nextCommands($project->kind);

        if ($json) {
            $io->line(Json::pretty(Json::sorted([
                'root' => $project->root,
                'type' => $project->kind,
                'typeLabel' => $project->label(),
                'manifest' => $hasManifest,
                'composer' => is_file(Paths::join($project->root, 'composer.json')),
                'nativeManifest' => is_file(Paths::join($project->root, 'pam-native.json')),
                'pamVersion' => Version::current(),
                'name' => $field('name'),
                'version' => $field('version'),
                'native' => $field('native'),
                'developmentArtifacts' => $development,
                'artifactFootprint' => $footprint,
                'artifactBudget' => $budget,
                'nextCommands' => $next,
            ])));
            return 0;
        }
        $row = static fn (string $label, string $value): string => '  ' . $io->heading($label) . '  ' . $value;
        $io->line($io->brand('PAM / PROJECT'));
        $io->line($io->rule());
        $io->line();
        $io->line($row('Type', $project->label()));
        $io->line($row('Root', $project->root));
        $io->line($row('Manifest', $hasManifest ? 'pam.json' : 'legacy discovery'));
        $io->line($row('PAM', Version::current()));
        if (is_string($field('name'))) {
            $io->line($row('Name', $field('name')));
        }
        if (is_string($field('version'))) {
            $io->line($row('Version', $field('version')));
        }
        $io->line();
        $io->line($io->heading('DEVELOPMENT'));
        $io->line($row('Artifacts', sprintf(
            '%s across %d files%s',
            Text::bytes($footprint['bytes']),
            $footprint['files'],
            $footprint['complete'] ? '' : ' (partial scan)',
        )));
        $io->line($row('Dev budget', sprintf('%s · state code %d', Text::bytes($budget['limitBytes']), $budget['stateCode'])));
        $io->line($row('Location', $project->root));
        $io->line();
        $io->line($io->heading('NEXT'));
        foreach ($next as $command) {
            $io->line('  ' . $io->command($command));
        }
        return 0;
    }
}
