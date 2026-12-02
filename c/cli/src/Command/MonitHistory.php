<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Ops\Json;
use Pam\Cli\Ops\Manager\Daemon;
use Pam\Cli\Ops\Manager\LocalCommand;
use Pam\Cli\Ops\Manager\Paths;
use Pam\Cli\Ops\Manager\Records;
use Pam\Cli\Ops\Manager\ResourceHistory;
use Pam\Cli\Ops\Manager\Validate;
use Pam\Cli\Ops\Term;

/** `pam monit:history [NAME] [--limit N] [--record] [--json]` (resource_history). */
final class MonitHistory implements Command, LocalCommand
{
    public static function names(): array
    {
        return ['monit:history'];
    }

    public function run(array $args, Io $io): int
    {
        return Daemon::dispatch('monit:history', $args, $io, $this);
    }

    public function local(array $args, Io $io): int
    {
        $name = null;
        $json = false;
        $record = false;
        $limit = ResourceHistory::MAX_ENTRIES;
        for ($index = 0; $index < count($args); $index++) {
            $argument = $args[$index];
            if ($argument === '--json') {
                $json = true;
            } elseif ($argument === '--record') {
                $record = true;
            } elseif ($argument === '--limit') {
                $limit = Validate::requiredPositive($args[++$index] ?? null, '--limit');
                if ($limit > ResourceHistory::MAX_ENTRIES) {
                    throw new \RuntimeException('--limit cannot exceed ' . ResourceHistory::MAX_ENTRIES);
                }
            } elseif (str_starts_with($argument, '-')) {
                throw new \RuntimeException("unknown monit:history option: {$argument}");
            } elseif ($name === null) {
                $name = $argument;
            } else {
                throw new \RuntimeException('monit:history accepts at most one application name');
            }
        }
        if ($name !== null) {
            Validate::name($name);
        }
        $paths = Paths::load();
        if ($record) {
            ResourceHistory::record($paths);
        }
        $histories = [];
        foreach (Records::all($paths) as $application) {
            if ($name !== null && $name !== $application['name']) {
                continue;
            }
            $history = ResourceHistory::read($paths, $application['name']);
            if (count($history['entries']) > $limit) {
                $history['entries'] = array_slice($history['entries'], -$limit);
            }
            $histories[] = $history;
        }
        if ($name !== null && $histories === []) {
            throw new \RuntimeException('unknown managed application ' . Json::encode($name));
        }
        $ui = Term::stdout($io);
        if ($json) {
            $ui->line(Json::encode(Json::sorted([
                'applications' => $histories,
                'retentionLimit' => ResourceHistory::MAX_ENTRIES,
                'sampleIntervalSeconds' => ResourceHistory::SAMPLE_INTERVAL_SECONDS,
                'schemaVersion' => 1,
            ])));
            return 0;
        }
        $ui->line("PAM RESOURCE HISTORY (latest {$limit} samples)\nNAME\tOBSERVED_AT_MS\tSTATE\tWORKERS\tRSS_BYTES\tTASKS\tALERT");
        foreach ($histories as $history) {
            foreach ($history['entries'] as $entry) {
                $ui->line(implode("\t", [$history['name'], $entry['observedAtMillis'], $entry['stateCode'], $entry['workers'], $entry['rssBytes'], $entry['tasks'], $entry['alertStateCode']]));
            }
        }
        return 0;
    }
}
