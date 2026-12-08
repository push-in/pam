<?php

declare(strict_types=1);

namespace Pam\Cli\Ship;

use Pam\Cli\Io;
use Pam\Cli\Project;

/** `pam release`, `pam package` and `pam release:verify` (port of src/ship.rs). */
final class Release
{
    private const PRODUCT_MANIFEST_LIMIT = 1024 * 1024;

    public static function release(Project $project, bool $checkOnly, Io $io): int
    {
        $executable = Runtime::binary();
        $io->out("PAM release gate for {$project->label()}\n");
        if ($project->kind === Project::PRODUCT) {
            foreach (self::productReleaseCommands($checkOnly) as [$directory, $arguments]) {
                $line = implode(' ', $arguments);
                $io->out("\n$ (cd {$directory} && pam {$line})\n");
                $status = self::gate($executable, $arguments, Runtime::join($project->root, $directory), 'cannot run PAM Product release gate');
                if ($status !== 0) {
                    throw Runtime::fail("Product release gate `(cd {$directory} && pam {$line})` failed with " . self::exitStatus($status));
                }
            }
            $io->out($checkOnly
                ? "\nCross-surface release checks passed; no distributable was created.\n"
                : "\nCross-surface release candidate was indexed in dist/.\n");
            return 0;
        }
        foreach (self::releaseCommands($project->kind, $checkOnly) as $arguments) {
            $line = implode(' ', $arguments);
            $io->out("\n$ pam {$line}\n");
            $status = self::gate($executable, $arguments, $project->root, 'cannot run PAM release gate');
            if ($status !== 0) {
                throw Runtime::fail("release gate `pam {$line}` failed with " . self::exitStatus($status));
            }
        }
        $io->out($checkOnly
            ? "\nRelease checks passed; no distributable was created.\n"
            : "\nRelease candidate passed every local gate and was packaged in dist/.\n");
        return 0;
    }

    /** @param list<string> $arguments */
    private static function gate(string $executable, array $arguments, string $directory, string $error): int
    {
        // Rust flushes stdout per line; flush ours before the child writes.
        fflush(STDOUT);
        $process = @proc_open([$executable, ...$arguments], [STDIN, STDOUT, STDERR], $pipes, $directory, [...getenv(), 'PAM_COLOR' => 'never']);
        if (!is_resource($process)) {
            throw Runtime::fail("{$error}: " . Runtime::osError($directory));
        }
        $status = proc_close($process);
        Runtime::resync();
        return $status;
    }

    /** Rust `ExitStatus` display. */
    private static function exitStatus(int $status): string
    {
        return $status < 0 ? 'signal: unknown' : "exit status: {$status}";
    }

    /** @return list<array{0: string, 1: list<string>}> */
    public static function productReleaseCommands(bool $checkOnly): array
    {
        $commands = [
            ['.', ['doctor', '--ci', 'apps/server']],
            ['.', ['doctor', '--ci', 'apps/native']],
            ['.', ['doctor', '--ci', 'apps/desktop']],
            ['apps/server', ['lint']],
            ['apps/native', ['lint']],
            ['apps/desktop', ['lint']],
            ...self::productTestCommands(),
        ];
        if (!$checkOnly) {
            $commands[] = ['.', ['package']];
            $commands[] = ['.', ['release:verify']];
        }
        return $commands;
    }

    /**
     * The tests of a product workspace, run from its root by `pam test` and
     * by the release gate: each surface, then the cross-surface contract.
     *
     * @return list<array{0: string, 1: list<string>}>
     */
    public static function productTestCommands(): array
    {
        return [
            ['apps/server', ['test']],
            ['apps/native', ['test']],
            ['apps/desktop', ['test']],
            ['.', ['packages/contracts/tests/contract.php']],
        ];
    }

    /** @return list<list<string>> */
    public static function releaseCommands(int $kind, bool $checkOnly): array
    {
        $commands = [['doctor', '--ci'], ['lint'], ['test']];
        if ($kind === Project::NATIVE) {
            $commands[] = ['sign'];
        }
        if (!$checkOnly) {
            $commands[] = ['package'];
        }
        return $commands;
    }

    /** @param list<string> $arguments */
    public static function packageServer(Project $project, array $arguments, Io $io): int
    {
        $output = $project->root . '/dist';
        $entry = null;
        for ($index = 0; $index < count($arguments); $index++) {
            $argument = $arguments[$index];
            if ($argument === '--output') {
                $path = $arguments[++$index] ?? throw Runtime::fail('--output requires a directory');
                $output = str_starts_with($path, '/') ? $path : Runtime::join($project->root, $path);
            } elseif ($argument === '--entry') {
                $entry = $arguments[++$index] ?? throw Runtime::fail('--entry requires a PHP file');
            } else {
                throw Runtime::fail("unknown package option: {$argument}");
            }
        }
        $entry ??= self::defaultEntry($project);
        [$name, $version] = self::packageIdentity($project->root);
        $stem = "{$name}-{$version}-" . Runtime::os() . '-' . Runtime::arch();
        if (!is_dir($output) && !@mkdir($output, 0777, true)) {
            throw Runtime::fail("cannot create {$output}: " . Runtime::osError(dirname($output)));
        }
        $bundle = $output . '/' . $stem;
        $archive = $output . '/' . $stem . '.tar.gz';
        if (file_exists($archive)) {
            throw Runtime::fail("refusing to overwrite package {$archive}; remove it or choose --output");
        }
        // The bundle's own success lines are part of `pam package` output, as in Rust.
        Bundle::build($project->root, $bundle, $entry, $io);
        fflush(STDOUT);
        $tar = @proc_open(['tar', '-czf', $archive, $stem], [STDIN, STDOUT, STDERR], $pipes, $output);
        if (!is_resource($tar)) {
            throw Runtime::fail('cannot create production archive with tar: No such file or directory (os error 2)');
        }
        $status = proc_close($tar);
        Runtime::resync();
        if ($status !== 0) {
            throw Runtime::fail('production archive failed with ' . self::exitStatus($status));
        }
        [$digest] = Files::sha256($archive, null, "cannot hash {$archive}: %s", '');
        $checksum = $output . '/' . $stem . '.tar.gz.sha256';
        if (@file_put_contents($checksum, "{$digest}  {$stem}.tar.gz\n") === false) {
            throw Runtime::fail("cannot write {$checksum}: " . Runtime::osError($output));
        }
        $io->out("Packaged {$archive}\n");
        $io->out("Checksum {$checksum}\n");
        return 0;
    }

    private static function defaultEntry(Project $project): string
    {
        if ($project->kind === Project::LARAVEL && is_file($project->root . '/pam.php')) {
            return 'pam.php';
        }
        return is_file($project->root . '/public/index.php') ? 'public/index.php' : 'index.php';
    }

    /** @return array{0: string, 1: string} safe name and version */
    public static function packageIdentity(string $root): array
    {
        $name = basename($root);
        if ($name === '' || $name === '/') {
            $name = 'pam-app';
        }
        $version = '0.1.0';
        foreach (['pam.json', 'composer.json'] as $filename) {
            $path = $root . '/' . $filename;
            if (!is_file($path)) {
                continue;
            }
            $source = @file_get_contents($path);
            if ($source === false) {
                throw Runtime::fail("cannot read {$path}: " . Runtime::osError($path));
            }
            try {
                $manifest = Json::decode($source);
            } catch (\JsonException $error) {
                throw Runtime::fail("invalid {$path}: " . $error->getMessage());
            }
            if (!$manifest instanceof \stdClass) {
                continue;
            }
            if (isset($manifest->name) && is_string($manifest->name)) {
                $parts = explode('/', $manifest->name);
                $name = end($parts);
            }
            if (isset($manifest->version) && is_string($manifest->version)) {
                $version = $manifest->version;
            }
        }
        $safe = static function (string $value): string {
            $result = '';
            // Rust maps characters (not bytes): each non-ASCII character is one '-'.
            foreach (preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY) ?: str_split($value) as $character) {
                $result .= strlen($character) === 1 && (ctype_alnum($character) || $character === '.' || $character === '-')
                    ? strtolower($character)
                    : '-';
            }
            return trim($result, '-');
        };
        $name = $safe($name);
        $version = $safe($version);
        if ($name === '' || $version === '') {
            throw Runtime::fail('package name and version must contain safe characters');
        }
        return [$name, $version];
    }

    /** @param list<string> $arguments */
    public static function packageProduct(Project $project, array $arguments, Io $io): int
    {
        $root = $project->root;
        $output = $root . '/dist';
        for ($index = 0; $index < count($arguments); $index++) {
            $argument = $arguments[$index];
            if ($argument === '--output') {
                $path = $arguments[++$index] ?? throw Runtime::fail('--output requires a directory');
                $output = str_starts_with($path, '/') ? $path : Runtime::join($root, $path);
            } else {
                throw Runtime::fail("unknown product package option: {$argument}");
            }
        }
        $artifacts = [];
        foreach ([1 => 'server', 2 => 'native', 3 => 'desktop'] as $surfaceCode => $application) {
            $directory = "{$root}/apps/{$application}/dist";
            $entries = @scandir($directory, SCANDIR_SORT_NONE);
            if ($entries === false) {
                throw Runtime::fail(sprintf(
                    '%s artifacts are missing at %s: %s; run `pam package` inside apps/%s first',
                    $application,
                    $directory,
                    Runtime::osError($directory),
                    $application,
                ));
            }
            $surface = [];
            foreach ($entries as $filename) {
                if ($filename === '.' || $filename === '..') {
                    continue;
                }
                $path = $directory . '/' . $filename;
                $stat = Files::lstat($path) ?? throw Runtime::fail("cannot inspect {$path}: No such file or directory (os error 2)");
                if (Files::isSymlink($stat)) {
                    throw Runtime::fail("product release artifact cannot be a symbolic link: {$path}");
                }
                if (!Files::isRegular($stat)) {
                    continue;
                }
                if (!mb_check_encoding($filename, 'UTF-8')) {
                    throw Runtime::fail("product release artifact name must be valid UTF-8: {$path}");
                }
                if (str_starts_with($filename, '.') || str_ends_with($filename, '.sha256')) {
                    continue;
                }
                if (strlen($filename) > 200 || !self::portableName($filename)) {
                    throw Runtime::fail("product release artifact name is not portable: {$path}");
                }
                [$sha256, $size] = Files::sha256($path, null, "cannot open {$path} for hashing: %s", "artifact is too large to index: {$path}");
                $after = Files::lstat($path);
                if ($after === null || Files::isSymlink($after) || $after['size'] !== $stat['size']
                    || $after['mtime'] !== $stat['mtime'] || $size !== $stat['size']) {
                    throw Runtime::fail("product artifact changed while it was hashed: {$path}");
                }
                $surface[] = [
                    'surfaceCode' => $surfaceCode,
                    'path' => "apps/{$application}/dist/{$filename}",
                    'sizeBytes' => $size,
                    'sha256' => $sha256,
                ];
            }
            if ($surface === []) {
                throw Runtime::fail("no distributable found in {$directory}; run `pam package` inside apps/{$application} first");
            }
            array_push($artifacts, ...$surface);
        }
        usort($artifacts, static fn (array $left, array $right): int => strcmp($left['path'], $right['path']));
        if (count($artifacts) > 64) {
            throw Runtime::fail('product releases support at most 64 top-level artifacts');
        }
        [$name, $version] = self::packageIdentity($root);
        // serde_json::json! builds a sorted map.
        $document = [
            'artifacts' => array_map(static fn (array $artifact): array => self::sorted($artifact), $artifacts),
            'name' => $name,
            'schemaVersionCode' => 1,
            'version' => $version,
        ];
        $evidence = self::productVisualEvidence($root);
        if ($evidence !== null) {
            $document['visualEvidence'] = $evidence;
        }
        $encoded = Json::encode($document, true, true) . "\n";
        if (!is_dir($output) && !@mkdir($output, 0777, true)) {
            throw Runtime::fail("cannot create {$output}: " . Runtime::osError(dirname($output)));
        }
        $manifest = $output . '/product-release.json';
        Files::writeNew($manifest, $encoded, "refusing to overwrite {$manifest}: %s", "cannot write {$manifest}: %s");
        $checksum = $output . '/product-release.json.sha256';
        try {
            Files::writeNew(
                $checksum,
                hash('sha256', $encoded) . "  product-release.json\n",
                "refusing to overwrite {$checksum}: %s",
                "cannot write {$checksum}: %s",
            );
        } catch (\Throwable $error) {
            @unlink($manifest);
            throw $error;
        }
        $io->out("Product release manifest {$manifest}\n");
        $io->out("Checksum {$checksum}\n");
        return 0;
    }

    /** @param array<string, mixed> $value */
    private static function sorted(array $value): array
    {
        ksort($value, SORT_STRING);
        return $value;
    }

    public static function portableName(string $filename): bool
    {
        return $filename !== '' && strlen($filename) <= 200
            && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $filename) === 1;
    }

    /** @return list<array<string, mixed>>|null */
    private static function productVisualEvidence(string $root): ?array
    {
        $reports = [
            [1, 'light', 'artifacts/product-visual-light.json'],
            [2, 'dark', 'artifacts/product-visual-dark.json'],
        ];
        $present = count(array_filter($reports, static fn (array $report): bool => is_file("{$root}/{$report[2]}")));
        if ($present === 0) {
            return null;
        }
        if ($present !== count($reports)) {
            throw Runtime::fail('visual certification requires both light and dark reports');
        }
        $canonicalRoot = Files::canonical($root) ?? $root;
        [$tokenSha256] = self::sha256Regular($canonicalRoot, "{$root}/packages/contracts/design-tokens.json", 64 * 1024);
        $evidence = [];
        foreach ($reports as [$modeCode, $name, $reportRelative]) {
            $reportPath = "{$root}/{$reportRelative}";
            $reportBytes = self::boundedRegular($canonicalRoot, $reportPath, 1024 * 1024);
            try {
                $report = Json::decode($reportBytes);
            } catch (\JsonException $error) {
                throw Runtime::fail("invalid visual evidence {$reportRelative}: " . $error->getMessage());
            }
            self::validateVisualReport($report, $modeCode, $tokenSha256);
            [$reportSha256, $reportSize] = self::sha256Regular($canonicalRoot, $reportPath, 1024 * 1024);
            $captures = [];
            foreach ([2 => 'native', 3 => 'desktop'] as $surfaceCode => $surface) {
                $relative = "apps/{$surface}/artifacts/screenshots/product-{$surface}-{$name}.png";
                [$sha256, $size] = self::sha256Regular($canonicalRoot, "{$root}/{$relative}", 16 * 1024 * 1024);
                $reported = null;
                foreach (is_array($report->captures ?? null) ? $report->captures : [] as $item) {
                    if (($item->surfaceCode ?? null) === $surfaceCode) {
                        $reported = $item;
                        break;
                    }
                }
                if ($reported === null) {
                    throw Runtime::fail("visual report is missing surface code {$surfaceCode}");
                }
                if (($reported->sha256 ?? null) !== $sha256 || ($reported->bytes ?? null) !== $size) {
                    throw Runtime::fail("visual report does not match capture {$relative}");
                }
                $captures[] = ['path' => $relative, 'sha256' => $sha256, 'sizeBytes' => $size, 'surfaceCode' => $surfaceCode];
            }
            $evidence[] = [
                'captures' => $captures,
                'modeCode' => $modeCode,
                'report' => ['path' => $reportRelative, 'sha256' => $reportSha256, 'sizeBytes' => $reportSize],
                'tokenSha256' => $tokenSha256,
            ];
        }
        return $evidence;
    }

    private static function validateVisualReport(mixed $report, int $modeCode, string $tokenSha256): void
    {
        $captures = $report->captures ?? null;
        if (!$report instanceof \stdClass
            || ($report->schemaVersion ?? null) !== 1
            || ($report->modeCode ?? null) !== $modeCode
            || ($report->tokenSha256 ?? null) !== $tokenSha256
            || ($report->toleranceChannelDelta ?? null) !== 12
            || ($report->passed ?? null) !== true
            || !is_array($captures) || count($captures) !== 2) {
            throw Runtime::fail("visual evidence mode {$modeCode} did not pass its contract");
        }
        $roles = ['background', 'surface', 'foreground', 'primary', 'focus', 'danger'];
        foreach ($captures as $index => $capture) {
            $surfaceCode = $index + 2;
            $width = self::unsigned($capture->width ?? null) ?? 0;
            $height = self::unsigned($capture->height ?? null) ?? 0;
            $bytes = self::unsigned($capture->bytes ?? null);
            $digest = $capture->sha256 ?? null;
            $anchors = $capture->anchors ?? null;
            if (($capture->surfaceCode ?? null) !== $surfaceCode
                || ($capture->passed ?? null) !== true
                || $width === 0 || $height === 0
                || $width * $height > 4_000_000
                || $bytes === null || $bytes === 0 || $bytes > 16 * 1024 * 1024
                || !is_string($digest) || !self::validSha256($digest)
                || !is_array($anchors) || count($anchors) !== count($roles)) {
                throw Runtime::fail("visual capture contract failed for surface {$surfaceCode}");
            }
            foreach ($roles as $position => $role) {
                $anchor = $anchors[$position];
                if (($anchor->role ?? null) !== $role
                    || ($anchor->passed ?? null) !== true
                    || (self::unsigned($anchor->matchingPixels ?? null) ?? 0) < (self::unsigned($anchor->requiredPixels ?? null) ?? 1)) {
                    throw Runtime::fail("visual anchor {$role} failed for surface {$surfaceCode}");
                }
            }
        }
    }

    private static function unsigned(mixed $value): ?int
    {
        return is_int($value) && $value >= 0 ? $value : null;
    }

    public static function validSha256(string $value): bool
    {
        return preg_match('/^[0-9a-f]{64}$/D', $value) === 1;
    }

    private static function boundedRegular(string $root, string $path, int $limit): string
    {
        $stat = Files::lstat($path);
        if ($stat === null) {
            throw Runtime::fail("cannot inspect {$path}: No such file or directory (os error 2)");
        }
        if (Files::isSymlink($stat) || !Files::isRegular($stat) || $stat['size'] > $limit) {
            throw Runtime::fail("evidence file must be a bounded regular file: {$path}");
        }
        $resolved = Files::canonical($path) ?? throw Runtime::fail("cannot resolve {$path}: No such file or directory (os error 2)");
        if (!Files::within($resolved, $root)) {
            throw Runtime::fail("evidence file escapes the Product workspace: {$path}");
        }
        $contents = @file_get_contents($resolved);
        if ($contents === false) {
            throw Runtime::fail("cannot read {$path}: " . Runtime::osError($resolved));
        }
        return $contents;
    }

    /** @return array{0: string, 1: int} */
    private static function sha256Regular(string $root, string $path, int $limit): array
    {
        $bytes = self::boundedRegular($root, $path, $limit);
        return [hash('sha256', $bytes), strlen($bytes)];
    }

    public static function verifyProductRelease(string $projectRoot, string $manifest, Io $io): int
    {
        $root = Files::canonical($projectRoot)
            ?? throw Runtime::fail('cannot resolve Product workspace: No such file or directory (os error 2)');
        $stat = Files::lstat($manifest) ?? throw Runtime::fail("cannot inspect {$manifest}: No such file or directory (os error 2)");
        if (Files::isSymlink($stat) || !Files::isRegular($stat)) {
            throw Runtime::fail("Product release manifest must be a regular file: {$manifest}");
        }
        if ($stat['size'] > self::PRODUCT_MANIFEST_LIMIT) {
            throw Runtime::fail('Product release manifest exceeds the ' . self::PRODUCT_MANIFEST_LIMIT . ' byte limit');
        }
        $bytes = @file_get_contents($manifest);
        if ($bytes === false) {
            throw Runtime::fail("cannot read {$manifest}: " . Runtime::osError($manifest));
        }
        $manifestName = basename($manifest);
        self::verifyManifestSidecar(dirname($manifest) . "/{$manifestName}.sha256", $manifestName, $bytes);

        try {
            $release = Json::decode($bytes);
        } catch (\JsonException $error) {
            throw Runtime::fail('invalid Product release manifest: ' . $error->getMessage());
        }
        $release = Strict::object($release, [
            'schemaVersionCode' => 'u8', 'name' => 'string', 'version' => 'string',
            'artifacts' => ['list', ['surfaceCode' => 'u8', 'path' => 'string', 'sizeBytes' => 'u64', 'sha256' => 'string']],
            'visualEvidence' => ['default-list', [
                'modeCode' => 'u8', 'tokenSha256' => 'string',
                'report' => ['object', ['path' => 'string', 'sizeBytes' => 'u64', 'sha256' => 'string']],
                'captures' => ['list', ['surfaceCode' => 'u8', 'path' => 'string', 'sizeBytes' => 'u64', 'sha256' => 'string']],
            ]],
        ], 'invalid Product release manifest: ');
        if ($release['schemaVersionCode'] !== 1) {
            throw Runtime::fail("unsupported Product release schema version code {$release['schemaVersionCode']}");
        }
        if ($release['name'] === '' || strlen($release['name']) > 200) {
            throw Runtime::fail('Product release name must contain 1 to 200 bytes');
        }
        if ($release['version'] === '' || strlen($release['version']) > 200) {
            throw Runtime::fail('Product release version must contain 1 to 200 bytes');
        }
        $count = count($release['artifacts']);
        if ($count < 3 || $count > 64) {
            throw Runtime::fail('Product release must contain 3 to 64 artifacts');
        }
        $previous = null;
        $surfaces = [1 => false, 2 => false, 3 => false];
        foreach ($release['artifacts'] as $artifact) {
            if ($previous !== null && strcmp($artifact['path'], $previous) <= 0) {
                throw Runtime::fail('Product release artifact paths must be unique and sorted');
            }
            $previous = $artifact['path'];
            $surface = match ($artifact['surfaceCode']) {
                1 => 'server',
                2 => 'native',
                3 => 'desktop',
                default => throw Runtime::fail("unknown Product surface code {$artifact['surfaceCode']}"),
            };
            $surfaces[$artifact['surfaceCode']] = true;
            $prefix = "apps/{$surface}/dist/";
            if (!str_starts_with($artifact['path'], $prefix)) {
                throw Runtime::fail("artifact path does not match surface code {$artifact['surfaceCode']}: {$artifact['path']}");
            }
            if (!self::portableName(substr($artifact['path'], strlen($prefix)))) {
                throw Runtime::fail("artifact path is not portable: {$artifact['path']}");
            }
            if (!self::validSha256($artifact['sha256'])) {
                throw Runtime::fail("artifact SHA-256 is invalid: {$artifact['path']}");
            }
            $path = "{$root}/{$artifact['path']}";
            $before = Files::lstat($path) ?? throw Runtime::fail("cannot inspect {$path}: No such file or directory (os error 2)");
            if (Files::isSymlink($before) || !Files::isRegular($before)) {
                throw Runtime::fail("artifact must be a regular file: {$path}");
            }
            $resolved = Files::canonical($path) ?? throw Runtime::fail("cannot resolve {$path}: No such file or directory (os error 2)");
            if (!Files::within($resolved, $root)) {
                throw Runtime::fail("artifact escapes the Product workspace: {$path}");
            }
            [$digest, $size] = Files::sha256($resolved, null, "cannot open {$resolved} for hashing: %s", "artifact is too large to index: {$resolved}");
            $after = Files::lstat($resolved);
            if ($after === null || Files::isSymlink($after) || $after['size'] !== $before['size'] || $after['mtime'] !== $before['mtime']) {
                throw Runtime::fail("artifact changed while it was verified: {$artifact['path']}");
            }
            if ($size !== $artifact['sizeBytes']) {
                throw Runtime::fail("artifact size mismatch: {$artifact['path']}");
            }
            if ($digest !== $artifact['sha256']) {
                throw Runtime::fail("artifact SHA-256 mismatch: {$artifact['path']}");
            }
        }
        if (in_array(false, $surfaces, true)) {
            throw Runtime::fail('Product release must include Server, Native, and Desktop artifacts');
        }
        self::verifyVisualEvidence($root, $release['visualEvidence']);
        $io->out(sprintf(
            "Verified Product release %s %s (%d artifacts, %d visual modes)\n",
            $release['name'],
            $release['version'],
            $count,
            count($release['visualEvidence']),
        ));
        return 0;
    }

    /** @param list<array<string, mixed>> $evidence */
    private static function verifyVisualEvidence(string $root, array $evidence): void
    {
        if ($evidence === []) {
            return;
        }
        if (count($evidence) !== 2) {
            throw Runtime::fail('Product visual evidence must contain light and dark modes');
        }
        [$tokenSha256] = self::sha256Regular($root, "{$root}/packages/contracts/design-tokens.json", 64 * 1024);
        foreach ($evidence as $index => $item) {
            $mode = $index + 1;
            $modeName = $mode === 1 ? 'light' : 'dark';
            if ($item['modeCode'] !== $mode || $item['tokenSha256'] !== $tokenSha256) {
                throw Runtime::fail('Product visual evidence modes or design tokens do not match');
            }
            if ($item['report']['path'] !== "artifacts/product-visual-{$modeName}.json") {
                throw Runtime::fail('Product visual evidence report path is not canonical');
            }
            $reportPath = self::verifiedEvidencePath($root, $item['report']['path'], 'json');
            [$reportSha256, $reportSize] = self::sha256Regular($root, $reportPath, 1024 * 1024);
            if ($reportSha256 !== $item['report']['sha256'] || $reportSize !== $item['report']['sizeBytes']) {
                throw Runtime::fail('Product visual evidence report digest does not match');
            }
            try {
                $report = Json::decode(self::boundedRegular($root, $reportPath, 1024 * 1024));
            } catch (\JsonException $error) {
                throw Runtime::fail('invalid Product visual evidence report: ' . $error->getMessage());
            }
            self::validateVisualReport($report, $mode, $tokenSha256);
            if (count($item['captures']) !== 2) {
                throw Runtime::fail('Product visual evidence requires Native and Desktop captures');
            }
            foreach ($item['captures'] as $captureIndex => $capture) {
                $surfaceCode = $captureIndex + 2;
                $surfaceName = $surfaceCode === 2 ? 'native' : 'desktop';
                if ($capture['surfaceCode'] !== $surfaceCode) {
                    throw Runtime::fail('Product visual capture surface codes must be sorted');
                }
                if ($capture['path'] !== "apps/{$surfaceName}/artifacts/screenshots/product-{$surfaceName}-{$modeName}.png") {
                    throw Runtime::fail('Product visual capture path is not canonical');
                }
                $path = self::verifiedEvidencePath($root, $capture['path'], 'png');
                [$sha256, $size] = self::sha256Regular($root, $path, 16 * 1024 * 1024);
                if ($sha256 !== $capture['sha256'] || $size !== $capture['sizeBytes']) {
                    throw Runtime::fail("Product visual capture digest mismatch: {$capture['path']}");
                }
                $reported = $report->captures[$captureIndex] ?? null;
                if (($reported->surfaceCode ?? null) !== $capture['surfaceCode']
                    || ($reported->sha256 ?? null) !== $capture['sha256']
                    || ($reported->bytes ?? null) !== $capture['sizeBytes']) {
                    throw Runtime::fail("Product visual report does not bind {$capture['path']}");
                }
            }
        }
    }

    private static function verifiedEvidencePath(string $root, string $relative, string $extension): string
    {
        $segments = explode('/', $relative);
        if (str_starts_with($relative, '/')
            || pathinfo($relative, PATHINFO_EXTENSION) !== $extension
            || in_array('..', $segments, true)
            || !(str_starts_with($relative, 'artifacts/')
                || str_starts_with($relative, 'apps/native/artifacts/')
                || str_starts_with($relative, 'apps/desktop/artifacts/'))) {
            throw Runtime::fail("unsafe Product evidence path: {$relative}");
        }
        return "{$root}/{$relative}";
    }

    private static function verifyManifestSidecar(string $sidecar, string $manifestName, string $bytes): void
    {
        $stat = Files::lstat($sidecar) ?? throw Runtime::fail("cannot inspect {$sidecar}: No such file or directory (os error 2)");
        if (Files::isSymlink($stat) || !Files::isRegular($stat) || $stat['size'] > 512) {
            throw Runtime::fail("manifest checksum must be a small regular file: {$sidecar}");
        }
        $actual = @file_get_contents($sidecar);
        if ($actual === false) {
            throw Runtime::fail("cannot read {$sidecar}: " . Runtime::osError($sidecar));
        }
        if ($actual !== hash('sha256', $bytes) . "  {$manifestName}\n") {
            throw Runtime::fail('Product release manifest checksum mismatch');
        }
    }
}
