<?php

declare(strict_types=1);

namespace Pam\Cli\Ship;

use Pam\Cli\Io;

/**
 * `pam add target <name>` / `pam remove target <name>` (port of
 * src/native_targets.rs): edits only the `targets` list of pam-native.json,
 * keeping the rest of the manifest's order and formatting. The `add`/`remove`
 * dispatcher calls add()/remove() for the `target` capability.
 */
final class NativeTargets
{
    private const TARGETS = ['android', 'ios', 'android-tv', 'tizen', 'webos'];

    /** Manifests without `targets` build for phones and tablets. */
    private const DEFAULT_TARGETS = ['android', 'ios'];

    public static function parse(string $name): string
    {
        $normalized = strtolower(trim($name));
        return match ($normalized) {
            'android' => 'android',
            'ios' => 'ios',
            'android-tv', 'androidtv', 'tv' => 'android-tv',
            'tizen', 'samsung' => 'tizen',
            'webos', 'lg' => 'webos',
            default => throw Runtime::fail("unknown target `{$normalized}`; use one of: " . implode(', ', self::TARGETS)),
        };
    }

    public static function add(string $root, string $name, Io $io): int
    {
        return self::change($root, $name, true, $io);
    }

    public static function remove(string $root, string $name, Io $io): int
    {
        return self::change($root, $name, false, $io);
    }

    private static function change(string $root, string $name, bool $add, Io $io): int
    {
        $target = self::parse($name);
        $path = $root . '/pam-native.json';
        $source = @file_get_contents($path);
        if ($source === false) {
            throw Runtime::fail("cannot read {$path}: " . Runtime::osError($path));
        }
        [$updated, $changed] = self::apply($source, $target, $add);
        if (!$changed) {
            $io->out("{$target} is " . ($add ? 'already' : 'not') . " a target of this app\n");
            return 0;
        }
        if (@file_put_contents($path, $updated) === false) {
            throw Runtime::fail("cannot write {$path}: " . Runtime::osError($path));
        }
        $io->out(($add ? 'Added' : 'Removed') . " target {$target} in pam-native.json\n");
        if ($add && $target === 'android-tv') {
            $io->out("`pam mobile run` now installs the TV launcher entry; see docs/tv.md in PAM Native\n");
        }
        if ($add && ($target === 'tizen' || $target === 'webos')) {
            $io->out("`pam mobile {$target}:build` compiles the app to static HTML/JS (after `pam composer require --dev pushinbr/pam-native-web`); see docs/tv.md in PAM Native\n");
        }
        return 0;
    }

    /** @return array{0: string, 1: bool} the new manifest text and whether it changed */
    public static function apply(string $source, string $target, bool $add): array
    {
        try {
            $manifest = Json::decode($source);
        } catch (\JsonException $error) {
            throw Runtime::fail('pam-native.json is not valid JSON: ' . $error->getMessage());
        }
        if (!$manifest instanceof \stdClass) {
            throw Runtime::fail('pam-native.json must be a JSON object');
        }
        if (!property_exists($manifest, 'targets')) {
            $targets = self::DEFAULT_TARGETS;
        } elseif (is_array($manifest->targets)) {
            $targets = [];
            foreach ($manifest->targets as $value) {
                if (!is_string($value)) {
                    throw Runtime::fail('pam-native.json `targets` must list strings');
                }
                $targets[] = $value;
            }
        } else {
            throw Runtime::fail('pam-native.json `targets` must be a list');
        }
        $present = in_array($target, $targets, true);
        if ($add === $present) {
            return [$source, false];
        }
        if ($add) {
            $targets[] = $target;
        } else {
            $targets = array_values(array_filter($targets, static fn (string $value): bool => $value !== $target));
            if ($targets === []) {
                throw Runtime::fail('an app needs at least one target');
            }
        }
        $list = '[' . implode(', ', array_map(Json::string(...), $targets)) . ']';
        $updated = property_exists($manifest, 'targets')
            ? self::replaceTargets($source, $list)
            : self::insertTargets($source, $list);
        // The edit is textual: make sure it still parses to the expected list.
        try {
            $check = Json::decode($updated);
        } catch (\JsonException $error) {
            throw Runtime::fail('cannot update pam-native.json `targets`: ' . $error->getMessage());
        }
        if (!$check instanceof \stdClass || ($check->targets ?? null) !== $targets) {
            throw Runtime::fail('cannot update pam-native.json `targets`; edit it by hand');
        }
        return [$updated, true];
    }

    private static function replaceTargets(string $source, string $list): string
    {
        $key = strpos($source, '"targets"');
        if ($key === false) {
            throw Runtime::fail('cannot find `targets` in pam-native.json');
        }
        $open = strpos($source, '[', $key);
        $close = $open === false ? false : strpos($source, ']', $open);
        if ($open === false || $close === false) {
            throw Runtime::fail('`targets` must be a list');
        }
        return substr($source, 0, $open) . $list . substr($source, $close + 1);
    }

    private static function insertTargets(string $source, string $list): string
    {
        $open = strpos($source, '{');
        if ($open === false) {
            throw Runtime::fail('pam-native.json must be a JSON object');
        }
        $rest = substr($source, $open + 1);
        if (preg_match('/\S/u', $rest, $match, PREG_OFFSET_CAPTURE) !== 1) {
            throw Runtime::fail('pam-native.json is empty');
        }
        $first = $match[0][1];
        if ($rest[$first] === '}') {
            return substr($source, 0, $open) . "{\"targets\": {$list}" . substr($rest, $first);
        }
        $leading = substr($rest, 0, $first);
        $newline = strrpos($leading, "\n");
        $indent = $newline === false ? $leading : substr($leading, $newline + 1);
        $separator = str_contains($leading, "\n") ? "\n{$indent}" : ' ';
        return substr($source, 0, $open) . "{{$separator}\"targets\": {$list},{$separator}" . substr($rest, $first);
    }
}
