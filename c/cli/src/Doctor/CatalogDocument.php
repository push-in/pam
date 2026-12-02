<?php

declare(strict_types=1);

namespace Pam\Cli\Doctor;

use Pam\Cli\Catalog;
use Pam\Cli\Fail;
use Pam\Cli\Json;
use Pam\Cli\Paths;

/** Versioned CLI catalog documents: generation, validation and compatibility (port of src/catalog.rs). */
final class CatalogDocument
{
    private const MAX_BYTES = 256 * 1024;
    private const MAX_COMMANDS = 128;
    private const FIELDS = ['name', 'summary', 'groupCode', 'groupLabel', 'supportsJson'];

    /** `pam catalog --json` (without the trailing newline). */
    public static function json(): string
    {
        $commands = [];
        foreach (Catalog::COMMANDS as $name => [$summary, $group]) {
            $commands[] = [
                'groupCode' => Catalog::groupCode($group),
                'groupLabel' => $group,
                'name' => $name,
                'summary' => $summary,
                'supportsJson' => Catalog::supportsJson($name),
            ];
        }
        return Json::pretty(['commands' => $commands, 'schemaVersion' => 1]);
    }

    /** The generated docs/cli-reference.md. */
    public static function reference(): string
    {
        $output = "# PAM CLI reference\n\nThis file is generated from the CLI command catalog. Do not edit it manually.\n\n";
        $current = '';
        foreach (Catalog::COMMANDS as $name => [$summary, $group]) {
            if ($group !== $current) {
                $current = $group;
                $output .= "## {$group}\n\n";
            }
            $output .= "- `pam {$name}` — {$summary}.\n";
        }
        return $output;
    }

    /**
     * Reads and validates a catalog document.
     *
     * @return list<array{name: string, summary: string, groupCode: int, groupLabel: string, supportsJson: bool}>
     */
    public static function read(string $path): array
    {
        $stat = @lstat($path);
        if ($stat === false) {
            throw new Fail("cannot inspect CLI catalog {$path}: " . Fs::statError($path));
        }
        if (is_link($path) || !is_file($path)) {
            throw new Fail("CLI catalog must be a regular non-symlink file: {$path}");
        }
        if ($stat['size'] === 0 || $stat['size'] > self::MAX_BYTES) {
            throw new Fail(sprintf('CLI catalog must contain 1 to %d bytes', self::MAX_BYTES));
        }
        $source = @file_get_contents($path);
        if ($source === false) {
            throw new Fail("cannot read CLI catalog {$path}: " . Paths::lastError());
        }
        try {
            $document = json_decode($source, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException $error) {
            throw new Fail("invalid CLI catalog JSON: {$error->getMessage()}");
        }
        $commands = self::shape($document);
        if (count($commands) > self::MAX_COMMANDS || $commands === []) {
            throw new Fail(sprintf('CLI catalog must contain 1 to %d commands', self::MAX_COMMANDS));
        }
        $names = [];
        foreach ($commands as $command) {
            $name = $command['name'];
            if (!self::validName($name)) {
                throw new Fail(sprintf('invalid CLI command name %s', \Pam\Cli\Text::debug($name)));
            }
            if (isset($names[$name])) {
                throw new Fail(sprintf('duplicate CLI command name %s', \Pam\Cli\Text::debug($name)));
            }
            $names[$name] = true;
            $length = mb_strlen($command['summary'], 'UTF-8');
            if ($length === 0 || $length > 160) {
                throw new Fail(sprintf('CLI command %s summary must contain 1 to 160 characters', \Pam\Cli\Text::debug($name)));
            }
            $label = Catalog::GROUPS[$command['groupCode']] ?? null;
            if ($label === null) {
                throw new Fail(sprintf('CLI command %s groupCode must be an integer from 1 to 9', \Pam\Cli\Text::debug($name)));
            }
            if ($command['groupLabel'] !== $label) {
                throw new Fail(sprintf('CLI command %s groupLabel does not match groupCode %d', \Pam\Cli\Text::debug($name), $command['groupCode']));
            }
        }
        return $commands;
    }

    /**
     * Compares two catalogs; changes are [changeCode, command] (1 removed, 2 group changed, 3 JSON support removed).
     *
     * @return array{baseline: int, candidate: int, changes: list<array{changeCode: int, command: string}>}
     */
    public static function compare(string $baselinePath, string $candidatePath): array
    {
        $baseline = self::read($baselinePath);
        $candidate = self::read($candidatePath);
        $byName = [];
        foreach ($candidate as $command) {
            $byName[$command['name']] = $command;
        }
        $changes = [];
        foreach ($baseline as $command) {
            $other = $byName[$command['name']] ?? null;
            if ($other === null) {
                $changes[] = ['changeCode' => 1, 'command' => $command['name']];
                continue;
            }
            if ($other['groupCode'] !== $command['groupCode']) {
                $changes[] = ['changeCode' => 2, 'command' => $command['name']];
            }
            if ($command['supportsJson'] && !$other['supportsJson']) {
                $changes[] = ['changeCode' => 3, 'command' => $command['name']];
            }
        }
        return ['baseline' => count($baseline), 'candidate' => count($candidate), 'changes' => $changes];
    }

    /** serde `deny_unknown_fields` decoding of the document. */
    private static function shape(mixed $document): array
    {
        if (!$document instanceof \stdClass) {
            throw new Fail('invalid CLI catalog JSON: expected struct CatalogDocument');
        }
        $fields = get_object_vars($document);
        foreach (array_keys($fields) as $key) {
            if ($key !== 'schemaVersion' && $key !== 'commands') {
                throw new Fail("invalid CLI catalog JSON: unknown field `{$key}`, expected `schemaVersion` or `commands`");
            }
        }
        if (!array_key_exists('schemaVersion', $fields)) {
            throw new Fail('invalid CLI catalog JSON: missing field `schemaVersion`');
        }
        if (!array_key_exists('commands', $fields)) {
            throw new Fail('invalid CLI catalog JSON: missing field `commands`');
        }
        $version = $fields['schemaVersion'];
        if (!is_int($version) || $version < 0 || $version > 255) {
            throw new Fail('invalid CLI catalog JSON: invalid value for `schemaVersion`, expected u8');
        }
        if (!is_array($fields['commands'])) {
            throw new Fail('invalid CLI catalog JSON: invalid type for `commands`, expected a sequence');
        }
        $commands = [];
        foreach ($fields['commands'] as $command) {
            if (!$command instanceof \stdClass) {
                throw new Fail('invalid CLI catalog JSON: expected struct CatalogCommand');
            }
            $values = get_object_vars($command);
            foreach (array_keys($values) as $key) {
                if (!in_array($key, self::FIELDS, true)) {
                    throw new Fail(sprintf(
                        'invalid CLI catalog JSON: unknown field `%s`, expected one of `name`, `summary`, `groupCode`, `groupLabel`, `supportsJson`',
                        $key,
                    ));
                }
            }
            foreach (self::FIELDS as $key) {
                if (!array_key_exists($key, $values)) {
                    throw new Fail("invalid CLI catalog JSON: missing field `{$key}`");
                }
            }
            if (!is_string($values['name']) || !is_string($values['summary']) || !is_string($values['groupLabel'])) {
                throw new Fail('invalid CLI catalog JSON: invalid type, expected a string');
            }
            if (!is_int($values['groupCode']) || $values['groupCode'] < 0 || $values['groupCode'] > 255) {
                throw new Fail('invalid CLI catalog JSON: invalid value for `groupCode`, expected u8');
            }
            if (!is_bool($values['supportsJson'])) {
                throw new Fail('invalid CLI catalog JSON: invalid type for `supportsJson`, expected a boolean');
            }
            $commands[] = $values;
        }
        if ($version !== 1) {
            throw new Fail('CLI catalog schemaVersion must be 1');
        }
        return $commands;
    }

    private static function validName(string $name): bool
    {
        if ($name === '' || strlen($name) > 96) {
            return false;
        }
        foreach (explode(':', $name) as $segment) {
            if (preg_match('/^[a-z][a-z0-9-]*$/', $segment) !== 1) {
                return false;
            }
        }
        return true;
    }
}
