<?php

declare(strict_types=1);

namespace Pam\Cli\Ops\Manager;

/**
 * A small TOML 1.0 reader for pam.toml (no Composer dependencies).
 *
 * parse() returns a table node. Nodes keep source spans so the typed decoder
 * can report errors the way the Rust `toml` crate does:
 *   table: ['kind' => 'table', 'entries' => [key => entry], 'span' => [start, end]]
 *   entry: ['key' => [start, end], 'node' => node]
 *   value: ['kind' => 'string'|'integer'|'float'|'boolean'|'datetime'|'array', 'value' => mixed, 'span' => [start, end]]
 *   array of tables: ['kind' => 'array', 'value' => list<table node>, 'span' => ...]
 * Offsets are byte offsets into the source.
 */
final class Toml
{
    private int $at = 0;
    private int $length;

    private function __construct(private readonly string $source)
    {
        $this->length = strlen($source);
    }

    /** @throws TomlError */
    public static function parse(string $source): array
    {
        return (new self($source))->document();
    }

    /** "TOML parse error at line L, column C" with the source line and carets (toml crate style). */
    public static function render(string $source, array $span, string $message): string
    {
        [$start, $end] = $span;
        $start = max(0, min($start, strlen($source)));
        $lineStart = strrpos(substr($source, 0, $start), "\n");
        $lineStart = $lineStart === false ? 0 : $lineStart + 1;
        $lineEnd = strpos($source, "\n", $start);
        $lineEnd = $lineEnd === false ? strlen($source) : $lineEnd;
        $line = substr_count($source, "\n", 0, $start) + 1;
        $text = rtrim(substr($source, $lineStart, $lineEnd - $lineStart), "\r");
        $column = mb_strlen(substr($source, $lineStart, $start - $lineStart), 'UTF-8') + 1;
        $width = max(1, mb_strlen(substr($source, $start, max(0, min($end, $lineEnd) - $start)), 'UTF-8'));
        $gutter = str_repeat(' ', strlen((string) $line) + 1);
        return "TOML parse error at line {$line}, column {$column}\n{$gutter}|\n{$line} | {$text}\n{$gutter}| "
            . str_repeat(' ', $column - 1) . str_repeat('^', $width) . "\n{$message}\n";
    }

    private function fail(string $message, ?int $at = null, int $width = 1): never
    {
        $at ??= $this->at;
        throw new TomlError(self::render($this->source, [$at, $at + $width], $message));
    }

    private function document(): array
    {
        $root = ['kind' => 'table', 'entries' => [], 'span' => [0, 0], 'defined' => true, 'inline' => false];
        $path = [];
        $this->skipBlank();
        while ($this->at < $this->length) {
            if ($this->source[$this->at] === '[') {
                $start = $this->at;
                $array = ($this->source[$this->at + 1] ?? '') === '[';
                $this->at += $array ? 2 : 1;
                $this->spaces();
                $keys = $this->keyPath();
                $this->spaces();
                if (($this->source[$this->at] ?? '') !== ']' || ($array && ($this->source[$this->at + 1] ?? '') !== ']')) {
                    $this->fail($array ? 'unclosed array of tables, expected `]]`' : 'unclosed table, expected `]`');
                }
                $this->at += $array ? 2 : 1;
                $span = [$start, $this->at];
                $this->endOfLine();
                $path = array_column($keys, 0);
                $this->openTable($root, $keys, $span, $array);
            } else {
                $this->keyValue($root, $path);
                $this->endOfLine();
            }
            $this->skipBlank();
        }
        return self::strip($root);
    }

    /** Removes the parser bookkeeping fields. */
    private static function strip(array $node): array
    {
        if ($node['kind'] === 'table') {
            unset($node['defined'], $node['inline'], $node['implicit']);
            foreach ($node['entries'] as $key => $entry) {
                $node['entries'][$key]['node'] = self::strip($entry['node']);
            }
        } elseif ($node['kind'] === 'array') {
            $node['value'] = array_map(self::strip(...), $node['value']);
            unset($node['tables']);
        }
        return $node;
    }

    private function openTable(array &$root, array $keys, array $span, bool $array): void
    {
        $table = &$root;
        $last = count($keys) - 1;
        foreach ($keys as $index => [$key, $keySpan]) {
            $entries = &$table['entries'];
            if ($index === $last) {
                if ($array) {
                    if (!isset($entries[$key])) {
                        $entries[$key] = ['key' => $keySpan, 'node' => ['kind' => 'array', 'value' => [], 'span' => $span, 'tables' => true]];
                    } elseif (($entries[$key]['node']['tables'] ?? false) !== true) {
                        $this->fail("duplicate key", $keySpan[0], $keySpan[1] - $keySpan[0]);
                    }
                    $entries[$key]['node']['value'][] = ['kind' => 'table', 'entries' => [], 'span' => $span, 'defined' => true, 'inline' => false];
                    $this->current = &$entries[$key]['node']['value'][array_key_last($entries[$key]['node']['value'])];
                    return;
                }
                if (isset($entries[$key])) {
                    $node = &$entries[$key]['node'];
                    if ($node['kind'] !== 'table' || $node['defined'] || $node['inline']) {
                        $this->fail("duplicate key", $keySpan[0], $keySpan[1] - $keySpan[0]);
                    }
                    $node['defined'] = true;
                    $node['span'] = $span;
                } else {
                    $entries[$key] = ['key' => $keySpan, 'node' => ['kind' => 'table', 'entries' => [], 'span' => $span, 'defined' => true, 'inline' => false]];
                }
                $this->current = &$entries[$key]['node'];
                return;
            }
            if (!isset($entries[$key])) {
                $entries[$key] = ['key' => $keySpan, 'node' => ['kind' => 'table', 'entries' => [], 'span' => $keySpan, 'defined' => false, 'inline' => false]];
            }
            $node = &$entries[$key]['node'];
            if ($node['kind'] === 'array' && ($node['tables'] ?? false)) {
                $table = &$node['value'][array_key_last($node['value'])];
            } elseif ($node['kind'] === 'table' && !$node['inline']) {
                $table = &$node;
            } else {
                $this->fail("duplicate key", $keySpan[0], $keySpan[1] - $keySpan[0]);
            }
            unset($node);
        }
    }

    /** Reference to the table that receives key/values (the last [header]). */
    private mixed $current = null;

    private function keyValue(array &$root, array $path): void
    {
        if ($this->current === null) {
            $this->current = &$root;
        }
        $keys = $this->keyPath();
        $this->spaces();
        if (($this->source[$this->at] ?? '') !== '=') {
            $this->fail('expected `.`, `=`');
        }
        $this->at++;
        $this->spaces();
        $value = $this->value();
        $this->insert($this->current, $keys, $value);
    }

    private function insert(array &$table, array $keys, array $value): void
    {
        $last = count($keys) - 1;
        foreach ($keys as $index => [$key, $keySpan]) {
            $entries = &$table['entries'];
            if ($index === $last) {
                if (isset($entries[$key])) {
                    $this->fail("duplicate key", $keySpan[0], $keySpan[1] - $keySpan[0]);
                }
                $entries[$key] = ['key' => $keySpan, 'node' => $value];
                return;
            }
            if (!isset($entries[$key])) {
                $entries[$key] = ['key' => $keySpan, 'node' => ['kind' => 'table', 'entries' => [], 'span' => $keySpan, 'defined' => true, 'inline' => false, 'implicit' => true]];
            } elseif ($entries[$key]['node']['kind'] !== 'table' || $entries[$key]['node']['inline']) {
                $this->fail("duplicate key", $keySpan[0], $keySpan[1] - $keySpan[0]);
            }
            $table = &$entries[$key]['node'];
            unset($entries);
        }
    }

    /** @return list<array{0: string, 1: array{0: int, 1: int}}> */
    private function keyPath(): array
    {
        $keys = [];
        while (true) {
            $start = $this->at;
            $char = $this->source[$this->at] ?? '';
            if ($char === '"') {
                $key = $this->basicString();
            } elseif ($char === "'") {
                $key = $this->literalString();
            } elseif (preg_match('/\G[A-Za-z0-9_-]+/', $this->source, $match, 0, $this->at)) {
                $key = $match[0];
                $this->at += strlen($key);
            } else {
                $this->fail('invalid key');
            }
            $keys[] = [$key, [$start, $this->at]];
            $this->spaces();
            if (($this->source[$this->at] ?? '') !== '.') {
                return $keys;
            }
            $this->at++;
            $this->spaces();
        }
    }

    private function value(): array
    {
        $start = $this->at;
        $char = $this->source[$this->at] ?? '';
        if ($char === '"') {
            $value = str_starts_with(substr($this->source, $this->at, 3), '"""') ? $this->multilineBasic() : $this->basicString();
            return ['kind' => 'string', 'value' => $value, 'span' => [$start, $this->at]];
        }
        if ($char === "'") {
            $value = str_starts_with(substr($this->source, $this->at, 3), "'''") ? $this->multilineLiteral() : $this->literalString();
            return ['kind' => 'string', 'value' => $value, 'span' => [$start, $this->at]];
        }
        if ($char === '[') {
            $this->at++;
            $items = [];
            while (true) {
                $this->skipBlank();
                if (($this->source[$this->at] ?? '') === ']') {
                    $this->at++;
                    break;
                }
                $items[] = $this->value();
                $this->skipBlank();
                $next = $this->source[$this->at] ?? '';
                if ($next === ',') {
                    $this->at++;
                } elseif ($next === ']') {
                    $this->at++;
                    break;
                } else {
                    $this->fail('unclosed array, expected `]`');
                }
            }
            return ['kind' => 'array', 'value' => $items, 'span' => [$start, $this->at]];
        }
        if ($char === '{') {
            $this->at++;
            $table = ['kind' => 'table', 'entries' => [], 'span' => [$start, $start], 'defined' => true, 'inline' => true];
            $this->spaces();
            if (($this->source[$this->at] ?? '') === '}') {
                $this->at++;
            } else {
                while (true) {
                    $this->spaces();
                    $keys = $this->keyPath();
                    $this->spaces();
                    if (($this->source[$this->at] ?? '') !== '=') {
                        $this->fail('expected `.`, `=`');
                    }
                    $this->at++;
                    $this->spaces();
                    $this->insert($table, $keys, $this->value());
                    $this->spaces();
                    $next = $this->source[$this->at] ?? '';
                    $this->at++;
                    if ($next === '}') {
                        break;
                    }
                    if ($next !== ',') {
                        $this->fail('unclosed inline table, expected `}`', $this->at - 1);
                    }
                }
            }
            $table['span'] = [$start, $this->at];
            return $table;
        }
        if (preg_match('/\G(true|false)(?![A-Za-z0-9_-])/', $this->source, $match, 0, $this->at)) {
            $this->at += strlen($match[0]);
            return ['kind' => 'boolean', 'value' => $match[0] === 'true', 'span' => [$start, $this->at]];
        }
        if (preg_match('/\G\d{4}-\d{2}-\d{2}([Tt ]\d{2}:\d{2}:\d{2}(\.\d+)?)?([Zz]|[+-]\d{2}:\d{2})?|\G\d{2}:\d{2}:\d{2}(\.\d+)?/', $this->source, $match, 0, $this->at)) {
            $this->at += strlen($match[0]);
            return ['kind' => 'datetime', 'value' => $match[0], 'span' => [$start, $this->at]];
        }
        if (preg_match('/\G[+-]?(inf|nan)\b/', $this->source, $match, 0, $this->at)) {
            $this->at += strlen($match[0]);
            return ['kind' => 'float', 'value' => str_contains($match[0], 'nan') ? NAN : ($match[0][0] === '-' ? -INF : INF), 'span' => [$start, $this->at]];
        }
        if (preg_match('/\G0x[0-9A-Fa-f](_?[0-9A-Fa-f])*|\G0o[0-7](_?[0-7])*|\G0b[01](_?[01])*/', $this->source, $match, 0, $this->at)) {
            $this->at += strlen($match[0]);
            $digits = str_replace('_', '', substr($match[0], 2));
            $base = ['x' => 16, 'o' => 8, 'b' => 2][$match[0][1]];
            return ['kind' => 'integer', 'value' => (int) base_convert($digits, $base, 10), 'span' => [$start, $this->at]];
        }
        if (preg_match('/\G[+-]?(0|[1-9](_?\d)*)((\.\d(_?\d)*)?([eE][+-]?\d(_?\d)*)?)/', $this->source, $match, 0, $this->at) && $match[0] !== '') {
            $this->at += strlen($match[0]);
            $text = str_replace('_', '', $match[0]);
            if ($match[3] !== '') {
                return ['kind' => 'float', 'value' => (float) $text, 'span' => [$start, $this->at]];
            }
            $integer = filter_var($text, FILTER_VALIDATE_INT);
            if ($integer === false) {
                $this->fail('number too large to fit in target type', $start, $this->at - $start);
            }
            return ['kind' => 'integer', 'value' => $integer, 'span' => [$start, $this->at]];
        }
        $this->fail('string values must be quoted, expected literal string');
    }

    private function basicString(): string
    {
        $this->at++;
        $out = '';
        while (true) {
            if ($this->at >= $this->length || $this->source[$this->at] === "\n") {
                $this->fail('invalid basic string, expected `"`');
            }
            $char = $this->source[$this->at++];
            if ($char === '"') {
                return $out;
            }
            $out .= $char === '\\' ? $this->escape() : $char;
        }
    }

    private function multilineBasic(): string
    {
        $this->at += 3;
        if (($this->source[$this->at] ?? '') === "\n") {
            $this->at++;
        } elseif (substr($this->source, $this->at, 2) === "\r\n") {
            $this->at += 2;
        }
        $out = '';
        while (true) {
            if ($this->at >= $this->length) {
                $this->fail('invalid multiline basic string, expected `"""`');
            }
            if (substr($this->source, $this->at, 3) === '"""') {
                $quotes = strspn($this->source, '"', $this->at);
                $out .= str_repeat('"', min($quotes - 3, 2));
                $this->at += min($quotes, 5);
                return $out;
            }
            $char = $this->source[$this->at++];
            if ($char === '\\') {
                if (preg_match('/\G[ \t]*\r?\n/', $this->source, $m, 0, $this->at)) {
                    $this->at += strlen($m[0]);
                    while (preg_match('/\G[ \t\r\n]+/', $this->source, $m, 0, $this->at)) {
                        $this->at += strlen($m[0]);
                    }
                    continue;
                }
                $out .= $this->escape();
                continue;
            }
            $out .= $char;
        }
    }

    private function escape(): string
    {
        $char = $this->source[$this->at++] ?? '';
        $simple = ['b' => "\x08", 't' => "\t", 'n' => "\n", 'f' => "\f", 'r' => "\r", 'e' => "\x1b", '"' => '"', '\\' => '\\'];
        if (isset($simple[$char])) {
            return $simple[$char];
        }
        $digits = $char === 'u' ? 4 : ($char === 'U' ? 8 : ($char === 'x' ? 2 : 0));
        if ($digits > 0 && preg_match('/\G[0-9A-Fa-f]{' . $digits . '}/', $this->source, $m, 0, $this->at)) {
            $this->at += $digits;
            $code = hexdec($m[0]);
            if ($code > 0x10FFFF || ($code >= 0xD800 && $code <= 0xDFFF)) {
                $this->fail('invalid unicode escape', $this->at - $digits - 2);
            }
            return mb_chr((int) $code, 'UTF-8');
        }
        $this->fail('invalid escape sequence, expected `b`, `f`, `n`, `r`, `\\`, `"`, `u`, `U`', $this->at - 1);
    }

    private function literalString(): string
    {
        $this->at++;
        $end = strpos($this->source, "'", $this->at);
        $newline = strpos($this->source, "\n", $this->at);
        if ($end === false || ($newline !== false && $newline < $end)) {
            $this->fail("invalid literal string, expected `'`");
        }
        $value = substr($this->source, $this->at, $end - $this->at);
        $this->at = $end + 1;
        return $value;
    }

    private function multilineLiteral(): string
    {
        $this->at += 3;
        if (($this->source[$this->at] ?? '') === "\n") {
            $this->at++;
        } elseif (substr($this->source, $this->at, 2) === "\r\n") {
            $this->at += 2;
        }
        $end = strpos($this->source, "'''", $this->at);
        if ($end === false) {
            $this->fail("invalid multiline literal string, expected `'''`");
        }
        $end += min(strspn($this->source, "'", $end) - 3, 2);
        $value = substr($this->source, $this->at, $end - $this->at);
        $this->at = $end + 3;
        return $value;
    }

    private function spaces(): void
    {
        while ($this->at < $this->length && ($this->source[$this->at] === ' ' || $this->source[$this->at] === "\t")) {
            $this->at++;
        }
    }

    /** Whitespace, newlines and comments. */
    private function skipBlank(): void
    {
        while ($this->at < $this->length) {
            $char = $this->source[$this->at];
            if ($char === ' ' || $char === "\t" || $char === "\n" || $char === "\r") {
                $this->at++;
            } elseif ($char === '#') {
                $end = strpos($this->source, "\n", $this->at);
                $this->at = $end === false ? $this->length : $end;
            } else {
                return;
            }
        }
    }

    private function endOfLine(): void
    {
        $this->spaces();
        if ($this->at < $this->length && $this->source[$this->at] === '#') {
            $end = strpos($this->source, "\n", $this->at);
            $this->at = $end === false ? $this->length : $end;
        }
        if ($this->at < $this->length && $this->source[$this->at] === "\r") {
            $this->at++;
        }
        if ($this->at < $this->length && $this->source[$this->at] !== "\n") {
            $this->fail('expected newline, `#`');
        }
    }
}
