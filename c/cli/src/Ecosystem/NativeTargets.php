<?php

declare(strict_types=1);

namespace Pam\Cli\Ecosystem;

use Pam\Cli\Fail;
use Pam\Cli\Io;
use Pam\Cli\Paths;

/**
 * `pam add target <name>` / `pam remove target <name>`: the `targets` list of
 * a PAM Native app (pam-native.json). Only that entry is rewritten, so the
 * rest of the manifest keeps its order and formatting (port of
 * src/native_targets.rs).
 */
final class NativeTargets
{
    private const TARGETS = ['android', 'ios', 'android-tv', 'tizen', 'webos'];
    private const DEFAULT_TARGETS = ['android', 'ios'];

    public static function parse(string $name): string
    {
        $name = strtolower(trim($name));
        return match ($name) {
            'android' => 'android',
            'ios' => 'ios',
            'android-tv', 'androidtv', 'tv' => 'android-tv',
            'tizen', 'samsung' => 'tizen',
            'webos', 'lg' => 'webos',
            default => throw new Fail("unknown target `{$name}`; use one of: " . implode(', ', self::TARGETS)),
        };
    }

    public static function change(string $root, string $name, bool $add, Io $io): int
    {
        $target = self::parse($name);
        $path = Paths::join($root, 'pam-native.json');
        $source = Paths::read($path);
        [$updated, $changed] = self::apply($source, $target, $add);
        if (!$changed) {
            $io->line(sprintf('%s is %s a target of this app', $target, $add ? 'already' : 'not'));
            return 0;
        }
        Paths::write($path, $updated);
        $io->line(sprintf('%s target %s in pam-native.json', $add ? 'Added' : 'Removed', $target));
        if ($add && $target === 'android-tv') {
            $io->line('`pam mobile run` now installs the TV launcher entry; see docs/tv.md in PAM Native');
        }
        if ($add && ($target === 'tizen' || $target === 'webos')) {
            $io->line("`pam mobile {$target}:build` compiles the app to static HTML/JS (after `pam composer require --dev pushinbr/pam-native-web`); see docs/tv.md in PAM Native");
        }
        return 0;
    }

    /** @return array{0: string, 1: bool} the new manifest text and whether the list changed */
    public static function apply(string $source, string $target, bool $add): array
    {
        try {
            $manifest = json_decode($source, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new Fail("pam-native.json is not valid JSON: {$error->getMessage()}");
        }
        if (!$manifest instanceof \stdClass) {
            throw new Fail('pam-native.json must be a JSON object');
        }
        $hasTargets = property_exists($manifest, 'targets');
        if (!$hasTargets) {
            $targets = self::DEFAULT_TARGETS;
        } elseif (is_array($manifest->targets)) {
            $targets = [];
            foreach ($manifest->targets as $value) {
                if (!is_string($value)) {
                    throw new Fail('pam-native.json `targets` must list strings');
                }
                $targets[] = $value;
            }
        } else {
            throw new Fail('pam-native.json `targets` must be a list');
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
                throw new Fail('an app needs at least one target');
            }
        }
        $list = '[' . implode(', ', array_map(
            static fn (string $value): string => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $targets,
        )) . ']';
        $updated = $hasTargets ? self::replaceTargets($source, $list) : self::insertTargets($source, $list);
        $check = json_decode($updated, true);
        if (!is_array($check)) {
            throw new Fail('cannot update pam-native.json `targets`: ' . json_last_error_msg());
        }
        if (($check['targets'] ?? null) !== $targets) {
            throw new Fail('cannot update pam-native.json `targets`; edit it by hand');
        }
        return [$updated, true];
    }

    private static function replaceTargets(string $source, string $list): string
    {
        $key = strpos($source, '"targets"');
        if ($key === false) {
            throw new Fail('cannot find `targets` in pam-native.json');
        }
        $open = strpos($source, '[', $key);
        $close = $open === false ? false : strpos($source, ']', $open);
        if ($open === false || $close === false) {
            throw new Fail('`targets` must be a list');
        }
        return substr($source, 0, $open) . $list . substr($source, $close + 1);
    }

    private static function insertTargets(string $source, string $list): string
    {
        $open = strpos($source, '{');
        if ($open === false) {
            throw new Fail('pam-native.json must be a JSON object');
        }
        $rest = substr($source, $open + 1);
        if (preg_match('/\S/u', $rest, $match, PREG_OFFSET_CAPTURE) !== 1) {
            throw new Fail('pam-native.json is empty');
        }
        $first = $match[0][1];
        if ($rest[$first] === '}') {
            return substr($source, 0, $open) . '{"targets": ' . $list . substr($rest, $first);
        }
        $leading = substr($rest, 0, $first);
        $newline = strrpos($leading, "\n");
        $indent = $newline === false ? $leading : substr($leading, $newline + 1);
        $separator = $newline !== false ? "\n" . $indent : ' ';
        return substr($source, 0, $open) . '{' . $separator . '"targets": ' . $list . ',' . $separator . substr($rest, $first);
    }
}
