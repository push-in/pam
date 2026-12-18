<?php
// Regex contract of the PHP runtimes that link the pinned PCRE2, run by
// runtime-builder/android/build.sh on every ABI it can execute and by
// runtime-builder/ios/build.sh on the macOS runtime:
// smoke pcre.php <pinned PCRE2 version>. Prints one line per check and exits
// 1 when one fails.
declare(strict_types=1);

$failed = false;
function check(string $name, mixed $actual, mixed $expected): void
{
    global $failed;
    $ok = $actual === $expected;
    $failed = $failed || !$ok;
    echo $ok ? 'ok   ' : 'FAIL ', $name, $ok ? '' : ': got ' . json_encode($actual) . ', expected ' . json_encode($expected), "\n";
}

$pin = $argv[2] ?? '';
// The pinned PCRE2 (c/tools/build-static-php.sh), not the pcre2lib of
// php-src, and no JIT (W^X on Android and iOS; the hosts turn it off anyway).
check('PCRE_VERSION is the pin', explode(' ', PCRE_VERSION)[0], $pin);
check('PCRE_VERSION_MAJOR.MINOR', PCRE_VERSION_MAJOR . '.' . PCRE_VERSION_MINOR, $pin);
check('no JIT', PCRE_JIT_SUPPORT, false);

check('named groups', [preg_match('/(?<year>\d{4})-(?<month>\d\d)/', 'on 2026-12-17', $m), $m['year'] ?? null, $m['month'] ?? null], [1, '2026', '12']);
check('unicode properties', preg_match('/^\p{Lu}\p{Ll}+ \X$/u', 'Ágata ñ'), 1);
check('replace callback', preg_replace_callback('/\d+/', fn (array $m): string => (string) ((int) $m[0] * 2), 'a1 b20 c300'), 'a2 b40 c600');
check('split', preg_split('/[\s,]+/', 'a, b  c,d', -1, PREG_SPLIT_NO_EMPTY), ['a', 'b', 'c', 'd']);
check('match all offsets', [preg_match_all('/o/', 'foo boo', $m, PREG_OFFSET_CAPTURE), array_column($m[0], 1)], [4, [1, 2, 5, 6]]);
check('quote', preg_quote('a.b*c?d/e', '/'), 'a\.b\*c\?d\/e');
check('invalid UTF-8', [preg_match('/./u', "\xff"), preg_last_error()], [false, PREG_BAD_UTF8_ERROR]);
ini_set('pcre.backtrack_limit', '1000');
check('backtrack limit', [preg_match('/(a+)+$/', str_repeat('a', 30) . 'b'), preg_last_error()], [false, PREG_BACKTRACK_LIMIT_ERROR]);
ini_restore('pcre.backtrack_limit');
check('compile error', [@preg_match('/(/', 'x'), preg_last_error()], [false, PREG_INTERNAL_ERROR]);

// tests/e2e/cases/pcre-jit-skipzero: a {0} group before many atomic groups.
foreach ([119, 1000] as $groups) {
    check("{0} group before {$groups} atomic groups", [preg_match('/^(?>(?:)){0}(?>(?:)){' . $groups . '}/', 'a', $m), $m], [1, ['']]);
}

// GHSA-x6q9-rrjj-fq64 (PCRE2 10.35 to 10.49, fixed in 10.50): an assertion
// quantified {65535,} or {65535,}+ was compiled as an unlimited group repeat
// with its opening opcode rewritten into another one (a capturing group in
// the worst case), and pcre2_match() then wrote out of bounds. With PCRE2's
// default 2-byte links the 65535 copies usually exceed the 64 KiB a compiled
// pattern may take, and preg_* reports a compilation error; either way the
// runtime must answer, not crash, and a match must be the plain one.
foreach (['(?=a){65535,}a', '(?=a){65535,}+a', '(?!b){65535,}a', '(?<=x){65535,}a', '(?<!b){65535,}+a'] as $pattern) {
    $m = null;
    $result = @preg_match("/{$pattern}/", 'xa', $m);
    $outcome = match (true) {
        $result === 1 && $m === ['a'] => 'matches once',
        $result === false && preg_last_error() === PREG_INTERNAL_ERROR => 'rejected at compile time',
        default => json_encode([$result, $m, preg_last_error()]),
    };
    check("repeated assertion {$pattern} ({$outcome})", in_array($outcome, ['matches once', 'rejected at compile time'], true), true);
}

exit($failed ? 1 : 0);
