<?php

declare(strict_types=1);

namespace Pam\Cli\Doctor;

use Pam\Cli\Fail;
use Pam\Cli\Paths;

/** Validation of `pam doctor --json` reports, schema 1 (port of src/doctor_contract.rs). */
final class Contract
{
    private const MAX_REPORT_BYTES = 1024 * 1024;

    public static function validateFile(string $path): void
    {
        $stat = @lstat($path);
        if ($stat === false) {
            throw new Fail("cannot inspect Doctor report {$path}: " . Fs::statError($path));
        }
        if (is_link($path) || !is_file($path)) {
            throw new Fail("Doctor report must be a regular, non-symlink file: {$path}");
        }
        if ($stat['size'] > self::MAX_REPORT_BYTES) {
            throw new Fail(sprintf('Doctor report exceeds the %d-byte validation limit: %s', self::MAX_REPORT_BYTES, $path));
        }
        $source = @file_get_contents($path);
        if ($source === false) {
            throw new Fail("cannot read Doctor report {$path}: " . Paths::lastError());
        }
        try {
            $report = json_decode($source, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException $error) {
            throw new Fail("invalid Doctor report JSON: {$error->getMessage()}");
        }
        self::validate($report);
    }

    public static function validate(mixed $report): void
    {
        $root = self::object($report, 'report');
        $keys = ['diagnostics', 'errors', 'exitCode', 'healthy', 'nextActions', 'project', 'projectType', 'resultCode', 'root', 'schema', 'schemaVersion', 'target'];
        // Since 2.2.32; a report of an earlier pam has no composer field.
        if (array_key_exists('composer', $root)) {
            self::validateComposer($root['composer']);
            $keys[] = 'composer';
        }
        self::exactKeys($root, $keys, 'report');
        self::exactInteger($root, 'schema', 1, 'schema');
        self::exactInteger($root, 'schemaVersion', 1, 'schemaVersion');
        $healthy = self::boolean($root['healthy'] ?? null, 'healthy');
        $result = self::integer($root['resultCode'] ?? null, 'resultCode');
        $exit = self::integer($root['exitCode'] ?? null, 'exitCode');
        if ($exit > 255) {
            throw new Fail('exitCode must be between 0 and 255');
        }
        if (($healthy && ($result !== 1 || $exit !== 0)) || (!$healthy && ($result !== 2 || $exit === 0))) {
            throw new Fail('healthy, resultCode, and exitCode are inconsistent');
        }
        self::nonemptyString($root['target'] ?? null, 'target');
        self::string($root['diagnostics'] ?? null, 'diagnostics');
        self::string($root['errors'] ?? null, 'errors');

        $projectType = self::optionalCode($root, 'projectType', 1, 6);
        $projectRoot = self::optionalString($root, 'root');
        if (!array_key_exists('project', $root)) {
            throw new Fail('report is missing project');
        }
        if (!($root['project'] === null && $projectType === null && $projectRoot === null)) {
            if ($projectType === null || $projectRoot === null) {
                throw new Fail('projectType and root must be present when project is present');
            }
            self::validateProject($root['project'], $projectType, $projectRoot);
        }
        self::validateActions($root['nextActions'] ?? null);
    }

    private static function validateComposer(mixed $value): void
    {
        if ($value === null) {
            return;
        }
        $composer = self::object($value, 'composer');
        self::exactKeys($composer, ['path', 'source', 'status', 'version'], 'composer');
        $source = self::string($composer['source'], 'composer.source');
        $status = self::string($composer['status'], 'composer.status');
        if (!in_array($source, ['PAM_COMPOSER', 'cache', 'PATH', 'none'], true)) {
            throw new Fail('composer.source must be PAM_COMPOSER, cache, PATH or none');
        }
        if (!in_array($status, ['ok', 'warn', 'missing'], true)) {
            throw new Fail('composer.status must be ok, warn or missing');
        }
        foreach (['path', 'version'] as $key) {
            if ($composer[$key] !== null) {
                self::string($composer[$key], "composer.{$key}");
            }
        }
        if (($source === 'none') !== ($status === 'missing') || ($source === 'none') !== ($composer['path'] === null)) {
            throw new Fail('composer.source, composer.status and composer.path are inconsistent');
        }
    }

    private static function validateProject(mixed $value, int $expectedType, string $expectedRoot): void
    {
        $project = self::object($value, 'project');
        self::exactKeys($project, ['developmentArtifacts', 'nextCommands', 'paths', 'root', 'typeCode', 'typeLabel'], 'project');
        if (self::integer($project['typeCode'] ?? null, 'project.typeCode') !== $expectedType) {
            throw new Fail('project.typeCode does not match projectType');
        }
        if (self::nonemptyString($project['root'] ?? null, 'project.root') !== $expectedRoot) {
            throw new Fail('project.root does not match root');
        }
        self::nonemptyString($project['typeLabel'] ?? null, 'project.typeLabel');
        $paths = self::object($project['paths'] ?? null, 'project.paths');
        self::exactKeys($paths, ['composerManifest', 'manifest', 'nativeManifest'], 'project.paths');
        foreach (['composerManifest', 'manifest', 'nativeManifest'] as $key) {
            self::nonemptyString($paths[$key] ?? null, "project.paths.{$key}");
        }
        self::validateArtifacts($project['developmentArtifacts'] ?? null);
        $commands = self::array($project['nextCommands'] ?? null, 'project.nextCommands');
        if ($commands === [] || count($commands) > 16) {
            throw new Fail('project.nextCommands must contain 1 to 16 commands');
        }
        foreach ($commands as $index => $command) {
            self::nonemptyString($command, "project.nextCommands[{$index}]");
        }
    }

    private static function validateArtifacts(mixed $value): void
    {
        $artifacts = self::object($value, 'project.developmentArtifacts');
        self::exactKeys($artifacts, ['bytes', 'complete', 'entries', 'files'], 'project.developmentArtifacts');
        $totalBytes = self::integer($artifacts['bytes'] ?? null, 'project.developmentArtifacts.bytes');
        $totalFiles = self::integer($artifacts['files'] ?? null, 'project.developmentArtifacts.files');
        self::boolean($artifacts['complete'] ?? null, 'project.developmentArtifacts.complete');
        $entries = self::array($artifacts['entries'] ?? null, 'project.developmentArtifacts.entries');
        if (count($entries) > 64) {
            throw new Fail('project.developmentArtifacts.entries exceeds 64 items');
        }
        $bytes = 0;
        $files = 0;
        foreach ($entries as $index => $value) {
            $name = "project.developmentArtifacts.entries[{$index}]";
            $entry = self::object($value, $name);
            self::exactKeys($entry, ['bytes', 'complete', 'exists', 'files', 'kindCode', 'path'], $name);
            self::nonemptyString($entry['path'] ?? null, "{$name}.path");
            $kind = self::integer($entry['kindCode'] ?? null, "{$name}.kindCode");
            if ($kind !== 1 && $kind !== 2) {
                throw new Fail("{$name}.kindCode must be 1 or 2");
            }
            self::boolean($entry['exists'] ?? null, "{$name}.exists");
            self::boolean($entry['complete'] ?? null, "{$name}.complete");
            $bytes = self::saturatingAdd($bytes, self::integer($entry['bytes'] ?? null, "{$name}.bytes"));
            $files = self::saturatingAdd($files, self::integer($entry['files'] ?? null, "{$name}.files"));
        }
        if ($bytes !== $totalBytes || $files !== $totalFiles) {
            throw new Fail('artifact entry totals do not match the report totals');
        }
    }

    private static function validateActions(mixed $value): void
    {
        $actions = self::array($value, 'nextActions');
        if ($actions === [] || count($actions) > 8) {
            throw new Fail('nextActions must contain 1 to 8 actions');
        }
        foreach ($actions as $index => $value) {
            $name = "nextActions[{$index}]";
            $action = self::object($value, $name);
            self::exactKeys($action, ['actionCode', 'arguments', 'command', 'summary', 'verificationCommand'], $name);
            $code = self::integer($action['actionCode'] ?? null, "{$name}.actionCode");
            if ($code < 1 || $code > 3) {
                throw new Fail("{$name}.actionCode must be between 1 and 3");
            }
            foreach (['summary', 'command', 'verificationCommand'] as $key) {
                self::nonemptyString($action[$key] ?? null, "{$name}.{$key}");
            }
            $arguments = self::array($action['arguments'] ?? null, "{$name}.arguments");
            if ($arguments === [] || count($arguments) > 32) {
                throw new Fail("{$name}.arguments must contain 1 to 32 strings");
            }
            foreach ($arguments as $argumentIndex => $argument) {
                self::string($argument, "{$name}.arguments[{$argumentIndex}]");
            }
        }
    }

    /** @param array<string, mixed> $object */
    private static function exactKeys(array $object, array $expected, string $name): void
    {
        $actual = array_map('strval', array_keys($object));
        sort($actual, SORT_STRING);
        sort($expected, SORT_STRING);
        if ($actual !== $expected) {
            throw new Fail("{$name} fields do not match schema version 1");
        }
    }

    /** @return array<string, mixed> */
    private static function object(mixed $value, string $name): array
    {
        if (!$value instanceof \stdClass) {
            throw new Fail("{$name} must be an object");
        }
        return get_object_vars($value);
    }

    /** @return list<mixed> */
    private static function array(mixed $value, string $name): array
    {
        if (!is_array($value)) {
            throw new Fail("{$name} must be an array");
        }
        return $value;
    }

    private static function integer(mixed $value, string $name): int
    {
        if (!is_int($value) || $value < 0) {
            throw new Fail("{$name} must be a non-negative integer");
        }
        return $value;
    }

    private static function exactInteger(array $object, string $key, int $expected, string $name): void
    {
        if (self::integer($object[$key] ?? null, $name) !== $expected) {
            throw new Fail("{$name} must be {$expected}");
        }
    }

    private static function boolean(mixed $value, string $name): bool
    {
        if (!is_bool($value)) {
            throw new Fail("{$name} must be a boolean");
        }
        return $value;
    }

    private static function string(mixed $value, string $name): string
    {
        if (!is_string($value)) {
            throw new Fail("{$name} must be a string");
        }
        return $value;
    }

    private static function nonemptyString(mixed $value, string $name): string
    {
        if (self::string($value, $name) === '') {
            throw new Fail("{$name} must not be empty");
        }
        return $value;
    }

    private static function optionalString(array $object, string $key): ?string
    {
        if (!array_key_exists($key, $object)) {
            throw new Fail("report is missing {$key}");
        }
        return $object[$key] === null ? null : self::string($object[$key], $key);
    }

    private static function optionalCode(array $object, string $key, int $minimum, int $maximum): ?int
    {
        if (!array_key_exists($key, $object)) {
            throw new Fail("report is missing {$key}");
        }
        if ($object[$key] === null) {
            return null;
        }
        $code = self::integer($object[$key], $key);
        if ($code < $minimum || $code > $maximum) {
            throw new Fail("{$key} must be between {$minimum} and {$maximum}");
        }
        return $code;
    }

    private static function saturatingAdd(int $left, int $right): int
    {
        return $left > PHP_INT_MAX - $right ? PHP_INT_MAX : $left + $right;
    }
}
