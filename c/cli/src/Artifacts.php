<?php

declare(strict_types=1);

namespace Pam\Cli;

/**
 * Regenerable development artifacts of a project: footprint, budget and
 * cleanup (port of the artifact half of src/project.rs).
 *
 * Arrays returned here mirror the Rust values: methods documented as
 * "sorted" are already in serde_json::json! key order.
 */
final class Artifacts
{
    public const CACHE = 1;
    public const BUILD = 2;

    public const WITHIN_BUDGET = 1;
    public const EXCEEDED = 2;
    public const INCOMPLETE_SCAN = 3;

    public const MAX_ENTRIES = 100_000;
    public const DEFAULT_DEV_BUDGET_BYTES = 8 * 1024 * 1024 * 1024;
    public const MIN_DEV_BUDGET_BYTES = 256 * 1024 * 1024;

    private const PRODUCT_ALL = [
        ['apps/server/.pam/cache', self::CACHE],
        ['apps/server/.pam/phpunit-cache', self::CACHE],
        ['apps/native/.pam/cache', self::CACHE],
        ['apps/native/.pam/phpunit-cache', self::CACHE],
        ['apps/native/.pam-native/android', self::BUILD],
        ['apps/native/.pam-native/ios', self::BUILD],
        ['apps/desktop/.pam/cache', self::CACHE],
        ['apps/desktop/target', self::BUILD],
    ];

    private const PRODUCT_DEV = [
        ['apps/server/.pam/cache', self::CACHE],
        ['apps/server/.pam/phpunit-cache', self::CACHE],
        ['apps/native/.pam/cache', self::CACHE],
        ['apps/native/.pam/phpunit-cache', self::CACHE],
        ['apps/native/.pam-native/android/app/build', self::BUILD],
        ['apps/native/.pam-native/android/build', self::BUILD],
        ['apps/native/.pam-native/android/gradle-home/caches', self::CACHE],
        ['apps/native/.pam-native/ios/App/DerivedData', self::BUILD],
        ['apps/desktop/target/debug/incremental', self::CACHE],
        ['apps/desktop/target/release/incremental', self::CACHE],
        ['apps/desktop/.pam/cache', self::CACHE],
    ];

    private const ALL = [
        ['.pam/cache', self::CACHE],
        ['.pam/phpunit-cache', self::CACHE],
        ['.pam-native/android', self::BUILD],
        ['.pam-native/ios', self::BUILD],
        ['target', self::BUILD],
    ];

    private const DEV = [
        ['.pam/cache', self::CACHE],
        ['.pam/phpunit-cache', self::CACHE],
        ['.pam-native/android/app/build', self::BUILD],
        ['.pam-native/android/build', self::BUILD],
        ['.pam-native/android/gradle-home/caches', self::CACHE],
        ['.pam-native/android/gradle-home/daemon', self::CACHE],
        ['.pam-native/android/gradle-home/native', self::CACHE],
        ['.pam-native/android/gradle-home/notifications', self::CACHE],
        ['.pam-native/ios/App/DerivedData', self::BUILD],
        ['target/debug/incremental', self::CACHE],
        ['target/release/incremental', self::CACHE],
    ];

    private const WORKSPACE_TOOLING = [
        ['android/.gradle', self::CACHE],
        ['android/.kotlin', self::CACHE],
        ['android/build', self::BUILD],
        ['android/app/build', self::BUILD],
        ['android/plugin-api/build', self::BUILD],
        ['android/macrobenchmark/build', self::BUILD],
        ['.build', self::BUILD],
        ['ios/.build', self::BUILD],
        ['scripts/__pycache__', self::CACHE],
        ['tests/__pycache__', self::CACHE],
        ['benchmarks/__pycache__', self::CACHE],
        ['benchmarks/package/__pycache__', self::CACHE],
        ['.pytest_cache', self::CACHE],
        ['.mypy_cache', self::CACHE],
        ['.ruff_cache', self::CACHE],
    ];

    /** @return list<array{0: string, 1: int}> [relative path, kind code] */
    public static function cleanupTargets(int $kind, bool $all): array
    {
        $targets = $kind === Project::PRODUCT
            ? ($all ? self::PRODUCT_ALL : self::PRODUCT_DEV)
            : ($all ? self::ALL : self::DEV);
        return [...$targets, ...self::WORKSPACE_TOOLING];
    }

    /** Commands suggested after `pam info` / `pam doctor --json`. @return list<string> */
    public static function nextCommands(int $kind): array
    {
        return match ($kind) {
            Project::LARAVEL => ['pam doctor', 'pam dev', 'pam test', 'pam benchmark <url>'],
            Project::PRODUCT => ['pam info', 'pam clean --dry-run', 'read README.md'],
            default => ['pam doctor', 'pam dev', 'pam test', 'pam build'],
        };
    }

    /** The doctor --json `project` value (sorted). */
    public static function diagnosticContext(Project $project): array
    {
        return [
            'developmentArtifacts' => self::footprint($project),
            'nextCommands' => self::nextCommands($project->kind),
            'paths' => [
                'composerManifest' => Paths::join($project->root, 'composer.json'),
                'manifest' => Paths::join($project->root, 'pam.json'),
                'nativeManifest' => Paths::join($project->root, 'pam-native.json'),
            ],
            'root' => $project->root,
            'typeCode' => $project->kind,
            'typeLabel' => $project->label(),
        ];
    }

    /** Footprint of every --all cleanup target (sorted). */
    public static function footprint(Project $project): array
    {
        $root = self::canonicalRoot($project);
        $entries = [];
        $totalBytes = 0;
        $totalFiles = 0;
        $complete = true;
        foreach (self::cleanupTargets($project->kind, true) as [$relative, $kind]) {
            $path = Paths::join($root, $relative);
            $stat = @lstat($path);
            if ($stat === false) {
                if (file_exists($path) || is_link($path)) {
                    throw new Fail("cannot inspect {$path}: " . Paths::lastError());
                }
                $entries[] = self::footprintEntry($relative, $kind, false, 0, 0, true);
                continue;
            }
            if (($stat['mode'] & 0170000) !== 0040000 || !self::isDirect($root, $path)) {
                $complete = false;
                $entries[] = self::footprintEntry($relative, $kind, true, 0, 0, false);
                continue;
            }
            $bytes = 0;
            $files = 0;
            $entryComplete = self::measure($path, $bytes, $files);
            $totalBytes += $bytes;
            $totalFiles += $files;
            $complete = $complete && $entryComplete;
            $entries[] = self::footprintEntry($relative, $kind, true, $bytes, $files, $entryComplete);
        }
        return ['bytes' => $totalBytes, 'complete' => $complete, 'entries' => $entries, 'files' => $totalFiles];
    }

    /** Budget state of a footprint (sorted). */
    public static function budgetReport(array $footprint): array
    {
        $limit = self::devBudget();
        $state = match (true) {
            !($footprint['complete'] ?? false) => self::INCOMPLETE_SCAN,
            ($footprint['bytes'] ?? 0) > $limit => self::EXCEEDED,
            default => self::WITHIN_BUDGET,
        };
        return ['cleanupCommand' => 'pam clean --all', 'limitBytes' => $limit, 'stateCode' => $state];
    }

    /** .pam-native footprint, in DevelopmentArtifacts declaration order. */
    public static function developmentArtifacts(Project $project): array
    {
        $root = Paths::join($project->root, '.pam-native');
        if (!is_dir($root)) {
            return ['root' => $root, 'exists' => false, 'bytes' => 0, 'files' => 0, 'complete' => true];
        }
        $bytes = 0;
        $files = 0;
        $complete = self::measure($root, $bytes, $files);
        return ['root' => $root, 'exists' => true, 'bytes' => $bytes, 'files' => $files, 'complete' => $complete];
    }

    /** PAM_DEV_ARTIFACT_BUDGET_BYTES, bounded. */
    public static function devBudget(): int
    {
        $value = getenv('PAM_DEV_ARTIFACT_BUDGET_BYTES');
        if ($value === false) {
            return self::DEFAULT_DEV_BUDGET_BYTES;
        }
        if (preg_match('/^\+?[0-9]+$/', $value) !== 1 || strlen(ltrim($value, '+0')) > 20) {
            throw new Fail('PAM_DEV_ARTIFACT_BUDGET_BYTES must be an integer byte count');
        }
        $bytes = (int) $value;
        if ($bytes < self::MIN_DEV_BUDGET_BYTES || $bytes > self::DEFAULT_DEV_BUDGET_BYTES || strlen(ltrim($value, '+0')) > 11) {
            throw new Fail(sprintf(
                'PAM_DEV_ARTIFACT_BUDGET_BYTES must be between %d and %d',
                self::MIN_DEV_BUDGET_BYTES,
                self::DEFAULT_DEV_BUDGET_BYTES,
            ));
        }
        return $bytes;
    }

    /**
     * Cleans the project artifacts when they exceed $budget (before `pam dev`).
     * Returns the measured bytes when it cleaned, null otherwise.
     */
    public static function enforceDevBudget(Project $project, int $budget, Io $io): ?int
    {
        if ($budget < self::MIN_DEV_BUDGET_BYTES || $budget > self::DEFAULT_DEV_BUDGET_BYTES) {
            throw new Fail('development artifact budget is outside the supported bounds');
        }
        $footprint = self::footprint($project);
        if (!$footprint['complete']) {
            throw new Fail("cannot enforce the development artifact budget because {$project->root} could not be scanned completely");
        }
        if ($footprint['bytes'] <= $budget) {
            return null;
        }
        $io->errLine(sprintf(
            'PAM development artifacts reached %s (budget %s). Cleaning regenerable project outputs before starting dev.',
            Text::bytes($footprint['bytes']),
            Text::bytes($budget),
        ));
        self::clean($project, true, false, false, $io);
        return $footprint['bytes'];
    }

    /** `pam clean` (and the post-dev cleanup when $emit is false). */
    public static function clean(Project $project, bool $all, bool $dryRun, bool $json, Io $io, bool $emit = true): int
    {
        $root = self::canonicalRoot($project);
        $entries = [];
        foreach (self::cleanupTargets($project->kind, $all) as [$relative, $kind]) {
            $path = Paths::join($root, $relative);
            $stat = @lstat($path);
            if ($stat === false) {
                if (file_exists($path)) {
                    throw new Fail("cannot inspect {$path}: " . Paths::lastError());
                }
                $entries[] = self::cleanupEntry($relative, $kind, false, 0, 0, true);
                continue;
            }
            $type = $stat['mode'] & 0170000;
            if ($type === 0120000) {
                throw new Fail("refusing to clean generated artifact symlink {$path}");
            }
            if ($type !== 0040000) {
                throw new Fail("refusing to clean non-directory artifact {$path}");
            }
            if (!self::isDirect($root, $path)) {
                throw new Fail("refusing to clean artifact path that resolves through a symlink or outside the project: {$path}");
            }
            $bytes = 0;
            $files = 0;
            $complete = self::measure($path, $bytes, $files);
            if (!$complete && !$dryRun) {
                throw new Fail("refusing to clean incompletely scanned artifact {$path}");
            }
            $entries[] = self::cleanupEntry($relative, $kind, true, $bytes, $files, $complete);
        }
        if (!$dryRun) {
            foreach ($entries as &$entry) {
                if (!$entry['existed']) {
                    continue;
                }
                $path = Paths::join($root, $entry['path']);
                $stat = @lstat($path);
                if ($stat === false) {
                    throw new Fail("cannot reinspect {$path}: " . Paths::lastError());
                }
                if (($stat['mode'] & 0170000) !== 0040000 || !self::isDirect($root, $path)) {
                    throw new Fail("refusing to clean artifact that changed after validation: {$path}");
                }
                try {
                    Paths::remove($path);
                } catch (Fail $failure) {
                    throw new Fail("cannot clean {$path}: " . Paths::lastError());
                }
                $entry['removed'] = true;
            }
            unset($entry);
        }
        $bytes = array_sum(array_column($entries, 'bytes'));
        $files = array_sum(array_column($entries, 'files'));
        if (!$emit) {
            return 0;
        }
        if ($json) {
            $io->line(Json::pretty([
                'schemaVersion' => 1,
                'resultCode' => 1,
                'operationCode' => $dryRun ? 1 : ($all ? 3 : 2),
                'projectTypeCode' => $project->kind,
                'root' => $root,
                'bytes' => $bytes,
                'files' => $files,
                'entries' => $entries,
            ]));
            return 0;
        }
        $io->line($io->brand('PAM / CLEAN'));
        $io->line($io->rule() . "\n");
        $io->line('  ' . $io->heading('Project') . '  ' . $root);
        $io->line(sprintf('  %s  %s across %d files', $io->heading($dryRun ? 'Reclaimable' : 'Removed'), Text::bytes($bytes), $files));
        foreach ($entries as $entry) {
            if ($entry['existed']) {
                $io->line(sprintf('  %s  %s (%s)', $entry['removed'] ? '✓' : '·', $entry['path'], Text::bytes($entry['bytes'])));
            }
        }
        if ($dryRun) {
            $io->line(sprintf("\n  Preview only. Run `pam clean%s` to remove these artifacts.", $all ? ' --all' : ''));
        }
        return 0;
    }

    /** Counts regular files and bytes under $root; false when the scan stopped early. */
    public static function measure(string $root, int &$bytes, int &$files): bool
    {
        $handle = @opendir($root);
        if ($handle === false) {
            throw new Fail("cannot inspect {$root}: " . Paths::lastError());
        }
        try {
            while (($name = readdir($handle)) !== false) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                if ($files >= self::MAX_ENTRIES) {
                    return false;
                }
                $path = $root . '/' . $name;
                $stat = @lstat($path);
                if ($stat === false) {
                    throw new Fail("cannot inspect {$path}: " . Paths::lastError());
                }
                $type = $stat['mode'] & 0170000;
                if ($type === 0040000) {
                    if (!self::measure($path, $bytes, $files)) {
                        return false;
                    }
                } elseif ($type === 0100000) {
                    $files++;
                    $bytes += $stat['size'];
                } else {
                    return false;
                }
            }
        } finally {
            closedir($handle);
        }
        return true;
    }

    private static function canonicalRoot(Project $project): string
    {
        $root = realpath($project->root);
        if ($root === false) {
            throw new Fail("cannot resolve project root {$project->root}: No such file or directory (os error 2)");
        }
        return $root;
    }

    private static function isDirect(string $root, string $path): bool
    {
        $resolved = realpath($path);
        if ($resolved === false) {
            throw new Fail("cannot resolve artifact path {$path}: No such file or directory (os error 2)");
        }
        return Paths::startsWith($resolved, $root) && $resolved === $path;
    }

    private static function footprintEntry(string $path, int $kind, bool $exists, int $bytes, int $files, bool $complete): array
    {
        return ['bytes' => $bytes, 'complete' => $complete, 'exists' => $exists, 'files' => $files, 'kindCode' => $kind, 'path' => $path];
    }

    private static function cleanupEntry(string $path, int $kind, bool $existed, int $bytes, int $files, bool $complete): array
    {
        return ['path' => $path, 'kindCode' => $kind, 'existed' => $existed, 'bytes' => $bytes, 'files' => $files, 'complete' => $complete, 'removed' => false];
    }
}
