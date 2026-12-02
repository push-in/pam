<?php

declare(strict_types=1);

namespace Pam\Cli\Ship;

/** The subset of the Rust `semver` crate the ship commands use. */
final class Semver
{
    private const PATTERN = '/^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)'
        . '(?:-((?:0|[1-9][0-9]*|[0-9]*[A-Za-z-][0-9A-Za-z-]*)(?:\.(?:0|[1-9][0-9]*|[0-9]*[A-Za-z-][0-9A-Za-z-]*))*))?'
        . '(?:\+([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?$/';

    /**
     * @return array{0: int, 1: int, 2: int, 3: list<string>, 4: string}|null
     *         major, minor, patch, pre-release identifiers, build metadata
     */
    public static function parse(string $value): ?array
    {
        if (preg_match(self::PATTERN, $value, $match) !== 1) {
            return null;
        }
        foreach ([1, 2, 3] as $index) {
            if (strlen($match[$index]) > 19 || (string) (int) $match[$index] !== $match[$index]) {
                return null;
            }
        }
        $pre = ($match[4] ?? '') === '' ? [] : explode('.', $match[4]);
        return [(int) $match[1], (int) $match[2], (int) $match[3], $pre, $match[5] ?? ''];
    }

    /** `vMAJOR.MINOR.PATCH[-PRE]` in canonical form, without build metadata. */
    public static function validRelease(string $value): bool
    {
        if (!str_starts_with($value, 'v')) {
            return false;
        }
        $version = self::parse(substr($value, 1));
        return $version !== null && $version[4] === '';
    }

    /** Orders two parsed versions as the semver crate does (build metadata last). */
    public static function compare(array $left, array $right): int
    {
        for ($index = 0; $index < 3; $index++) {
            if ($left[$index] !== $right[$index]) {
                return $left[$index] <=> $right[$index];
            }
        }
        $result = self::comparePre($left[3], $right[3]);
        if ($result !== 0) {
            return $result;
        }
        return strcmp($left[4], $right[4]) <=> 0;
    }

    /** @param list<string> $left @param list<string> $right */
    private static function comparePre(array $left, array $right): int
    {
        if ($left === [] || $right === []) {
            // A release sorts after any of its pre-releases.
            return ($left === []) <=> ($right === []);
        }
        $count = min(count($left), count($right));
        for ($index = 0; $index < $count; $index++) {
            $a = $left[$index];
            $b = $right[$index];
            $aNumeric = ctype_digit($a);
            $bNumeric = ctype_digit($b);
            if ($aNumeric && $bNumeric) {
                $result = strlen($a) <=> strlen($b) ?: strcmp($a, $b) <=> 0;
            } elseif ($aNumeric !== $bNumeric) {
                $result = $aNumeric ? -1 : 1;
            } else {
                $result = strcmp($a, $b) <=> 0;
            }
            if ($result !== 0) {
                return $result;
            }
        }
        return count($left) <=> count($right);
    }
}
