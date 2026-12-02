<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Ops\Json;
use Pam\Cli\Ops\Manager\Daemon;
use Pam\Cli\Ops\Manager\LocalCommand;
use Pam\Cli\Ops\Manager\MasterState;
use Pam\Cli\Ops\Manager\Paths;
use Pam\Cli\Ops\Manager\Records;
use Pam\Cli\Ops\Manager\ResourceMonitor;
use Pam\Cli\Ops\Term;

/** `pam monit [--json]`: live resources of every managed application (through pamd). */
final class Monit implements Command, LocalCommand
{
    public static function names(): array
    {
        return ['monit'];
    }

    public function run(array $args, Io $io): int
    {
        return Daemon::dispatch('monit', $args, $io, $this);
    }

    public function local(array $args, Io $io): int
    {
        $json = self::parseJsonOnly($args, 'monit');
        $records = Records::all(Paths::load());
        $ui = Term::stdout($io);
        if ($json) {
            $applications = array_map(static fn (array $record): array => Records::applicationJson($record, Records::runningState($record)), $records);
            $ui->line(Json::encode(['applications' => $applications, 'schemaVersion' => 1]));
            return 0;
        }
        $ui->line("PAM MONIT\nNAME\tSTATE\tPID\tWORKERS\tRSS_BYTES\tTASKS\tALERT");
        foreach ($records as $record) {
            $state = Records::runningState($record);
            $online = $state !== null && MasterState::isRunning($state);
            $resources = $online ? ResourceMonitor::processTree($state['pid']) : ResourceMonitor::empty();
            $ui->line(implode("\t", [
                $record['name'],
                $online ? 'online' : 'stopped',
                $state['pid'] ?? 0,
                $state['workers'] ?? 0,
                $resources['rssBytes'],
                $resources['tasks'],
                Records::resourceAlertState($record, $resources),
            ]));
        }
        return 0;
    }

    /** parse_json_only(). */
    public static function parseJsonOnly(array $args, string $command): bool
    {
        if ($args === []) {
            return false;
        }
        if ($args === ['--json']) {
            return true;
        }
        throw new \RuntimeException("{$command} accepts only --json");
    }
}
