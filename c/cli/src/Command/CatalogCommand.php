<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Doctor\CatalogDocument;
use Pam\Cli\Fail;
use Pam\Cli\Io;
use Pam\Cli\Json;
use Pam\Cli\Paths;

/** `pam catalog --json|--schema|--compat-schema|--validate FILE [--json]|--compat BASE CAND [--json]`. */
final class CatalogCommand implements Command
{
    public static function names(): array
    {
        return ['catalog'];
    }

    public function run(array $args, Io $io): int
    {
        $count = count($args);
        if ($args === ['--json']) {
            $io->line(CatalogDocument::json());
            return 0;
        }
        if ($args === ['--schema']) {
            $io->out(Paths::read(Paths::cliRoot() . '/schemas/cli-catalog.schema.json'));
            return 0;
        }
        if ($args === ['--compat-schema']) {
            $io->out(Paths::read(Paths::cliRoot() . '/schemas/cli-catalog-compatibility.schema.json'));
            return 0;
        }
        if (($args[0] ?? null) === '--validate' && ($count === 2 || ($count === 3 && $args[2] === '--json'))) {
            $commandCount = count(CatalogDocument::read($args[1]));
            if ($count === 3) {
                $io->line(Json::compact(['commandCount' => $commandCount, 'schemaVersion' => 1, 'valid' => true]));
            } else {
                $io->line("CLI catalog valid (schema 1, {$commandCount} commands): {$args[1]}");
            }
            return 0;
        }
        if (($args[0] ?? null) === '--compat' && ($count === 3 || ($count === 4 && $args[3] === '--json'))) {
            $report = CatalogDocument::compare($args[1], $args[2]);
            $compatible = $report['changes'] === [];
            if ($count === 4) {
                $io->line(Json::pretty([
                    'baselineCommandCount' => $report['baseline'],
                    'candidateCommandCount' => $report['candidate'],
                    'changes' => $report['changes'],
                    'compatible' => $compatible,
                    'schemaVersion' => 1,
                ]));
            } elseif ($compatible) {
                $io->line("CLI catalogs compatible ({$report['baseline']} baseline, {$report['candidate']} candidate commands)");
            } else {
                $io->line('CLI catalogs incompatible:');
                foreach ($report['changes'] as $change) {
                    $io->line("  changeCode={$change['changeCode']} command={$change['command']}");
                }
            }
            return $compatible ? 0 : 1;
        }
        throw new Fail('catalog requires `--json`, `--schema`, `--compat-schema`, `--validate FILE [--json]`, or `--compat BASELINE CANDIDATE [--json]`');
    }
}
