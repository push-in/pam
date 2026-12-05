<?php

declare(strict_types=1);

namespace Pam\Cli\Ops\Manager;

use Pam\Cli\Ops\Fs;

/**
 * Per-application resource history (src/process_manager.rs ResourceHistory):
 * <state>/history/<name>.json = {schemaVersion: 1, name, entries: [
 *   {observedAtMillis, stateCode, workers, rssBytes, tasks, alertStateCode}]},
 * at most 120 entries, sampled by pamd every 60 s.
 */
final class ResourceHistory
{
    public const MAX_ENTRIES = 120;
    public const SAMPLE_INTERVAL_SECONDS = 60;

    /** record_resource_history(): appends one sample per managed application. */
    public static function record(Paths $paths): void
    {
        $observedAt = (int) floor(microtime(true) * 1000);
        foreach (Records::all($paths) as $record) {
            $state = MasterState::tryRead($record['masterStateFile']);
            $online = $state !== null && MasterState::isRunning($state);
            $resources = $online ? ResourceMonitor::processTree($state['pid']) : ResourceMonitor::empty();
            $history = self::read($paths, $record['name']);
            $history['entries'][] = [
                'observedAtMillis' => $observedAt,
                'stateCode' => $online ? 1 : 2,
                'workers' => $state['workers'] ?? 0,
                'rssBytes' => $resources['rssBytes'],
                'tasks' => $resources['tasks'],
                'alertStateCode' => ResourceMonitor::alertState($record, $resources),
            ];
            if (count($history['entries']) > self::MAX_ENTRIES) {
                $history['entries'] = array_slice($history['entries'], -self::MAX_ENTRIES);
            }
            Fs::writePrivateJson($paths->resourceHistory($record['name']), $history);
        }
    }

    /** read_resource_history(): the validated history, or an empty one. @throws \RuntimeException */
    public static function read(Paths $paths, string $name): array
    {
        $path = $paths->resourceHistory($name);
        if (!file_exists($path)) {
            return ['schemaVersion' => 1, 'name' => $name, 'entries' => []];
        }
        $history = Fs::readPrivateJson($path);
        $fields = ['observedAtMillis', 'stateCode', 'workers', 'rssBytes', 'tasks', 'alertStateCode'];
        if (!is_array($history) || !is_int($history['schemaVersion'] ?? null) || !is_string($history['name'] ?? null)
            || !is_array($history['entries'] ?? null) || !array_is_list($history['entries'])) {
            throw new \RuntimeException('invalid manager JSON: invalid resource history');
        }
        $entries = [];
        foreach ($history['entries'] as $entry) {
            $clean = [];
            foreach ($fields as $field) {
                if (!is_array($entry) || !is_int($entry[$field] ?? null) || $entry[$field] < 0) {
                    throw new \RuntimeException("invalid manager JSON: missing field `{$field}`");
                }
                $clean[$field] = $entry[$field];
            }
            $entries[] = $clean;
        }
        $invalid = $history['schemaVersion'] !== 1 || $history['name'] !== $name || count($entries) > self::MAX_ENTRIES;
        foreach ($entries as $index => $entry) {
            if (!in_array($entry['stateCode'], [1, 2], true) || $entry['alertStateCode'] < 1 || $entry['alertStateCode'] > 5
                || $entry['workers'] > 256
                || ($index > 0 && $entries[$index - 1]['observedAtMillis'] > $entry['observedAtMillis'])) {
                $invalid = true;
            }
        }
        if ($invalid) {
            throw new \RuntimeException('invalid resource history contract');
        }
        return ['schemaVersion' => 1, 'name' => $name, 'entries' => $entries];
    }
}
