<?php

declare(strict_types=1);

namespace Nimbus\Rector\Upgrade;

/**
 * Finds the code of an application that uses the parts of Nimbus moved to packages in 0.8.
 * Reads PHP files with the tokenizer: namespaces, `use` imports, qualified names, class
 * name strings, calls to `view()` and the moved methods. Comments are ignored.
 */
final class UsageScanner
{
    private const SKIPPED_DIRECTORIES = ['vendor', 'node_modules', '.git', 'var', 'storage', '.pam', 'cache'];

    /**
     * @param list<string> $paths Files or directories.
     * @return list<array{package: string, symbol: string, file: string, line: int}> First use of each symbol.
     */
    public function scan(array $paths): array
    {
        $usages = [];
        foreach ($this->files($paths) as $file) {
            foreach ($this->scanFile($file) as $usage) {
                $key = $usage['package'] . '|' . $usage['symbol'];
                $usages[$key] ??= $usage;
            }
        }
        return array_values($usages);
    }

    /**
     * @param list<string> $paths
     * @return list<string>
     */
    private function files(array $paths): array
    {
        $files = [];
        foreach ($paths as $path) {
            if (is_file($path)) {
                $files[] = $path;
                continue;
            }
            if (!is_dir($path)) {
                continue;
            }
            $directories = new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
                static fn (\SplFileInfo $file): bool => !$file->isDir() || !in_array($file->getFilename(), self::SKIPPED_DIRECTORIES, true),
            );
            foreach (new \RecursiveIteratorIterator($directories) as $file) {
                if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }
        }
        sort($files);
        return array_values(array_unique($files));
    }

    /** @return list<array{package: string, symbol: string, file: string, line: int}> */
    public function scanFile(string $file): array
    {
        $source = file_get_contents($file);
        if (!is_string($source)) {
            return [];
        }
        $tokens = array_values(array_filter(
            \PhpToken::tokenize($source),
            static fn (\PhpToken $token): bool => !$token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]),
        ));
        $namespace = '';
        /** @var array<string, string> $imports lower-cased alias => class */
        $imports = [];
        $usages = [];
        $add = static function (?string $package, string $symbol, int $line) use (&$usages, $file): void {
            if ($package !== null) {
                $usages[] = ['package' => $package, 'symbol' => $symbol, 'file' => $file, 'line' => $line];
            }
        };
        $count = count($tokens);
        $braces = 0;
        $classBraces = null;
        for ($index = 0; $index < $count; ++$index) {
            $token = $tokens[$index];
            $previous = $tokens[$index - 1] ?? null;
            $next = $tokens[$index + 1] ?? null;
            if ($token->text === '{' || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                ++$braces;
                continue;
            }
            if ($token->text === '}') {
                --$braces;
                if ($classBraces !== null && $braces < $classBraces) {
                    $classBraces = null;
                }
                continue;
            }
            if ($token->is(T_NAMESPACE) && $next !== null && $next->is([T_STRING, T_NAME_QUALIFIED])) {
                $namespace = $next->text;
                $imports = [];
                ++$index;
                continue;
            }
            if ($token->is([T_CLASS, T_TRAIT, T_ENUM, T_INTERFACE]) && !($previous !== null && $previous->is([T_DOUBLE_COLON]))) {
                $classBraces = $braces + 1;
                continue;
            }
            if ($token->is(T_USE) && $classBraces === null && !($next !== null && $next->text === '(')) {
                $index = $this->import($tokens, $index, $imports, $add);
                continue;
            }
            if ($token->is(T_CONSTANT_ENCAPSED_STRING)) {
                $value = str_replace(['\\\\', "\\'"], ['\\', "'"], substr($token->text, 1, -1));
                if (preg_match('/^\\\\?Nimbus\\\\[A-Za-z0-9_\\\\]+$/', $value) === 1) {
                    $add(ExtractedPackages::forClass($value), ltrim($value, '\\'), $token->line);
                }
                continue;
            }
            if (!$token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                continue;
            }
            $afterObject = $previous !== null && $previous->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]);
            if ($afterObject) {
                if ($next !== null && $next->text === '(') {
                    $receiver = $tokens[$index - 2] ?? null;
                    $method = strtolower($token->text);
                    // `->docs()` is a common name: only `$app->docs()` counts.
                    if ($method !== 'docs' || ($receiver !== null && $receiver->text === '$app')) {
                        $add(ExtractedPackages::forMethod($token->text), '->' . $token->text . '()', $token->line);
                    }
                }
                continue;
            }
            if ($previous !== null && $previous->is([T_DOUBLE_COLON, T_FUNCTION, T_CONST, T_GOTO, T_CASE])) {
                continue;
            }
            if ($next !== null && $next->text === '(' && !($previous !== null && $previous->is([T_NEW, T_INSTANCEOF]))) {
                $function = $token->is(T_STRING) ? ($imports['function ' . strtolower($token->text)] ?? $token->text) : $token->text;
                $add(ExtractedPackages::forFunction($function), ltrim($function, '\\') . '()', $token->line);
                continue;
            }
            $class = $this->resolve($token->text, $namespace, $imports);
            $add(ExtractedPackages::forClass($class), $class, $token->line);
        }
        return $usages;
    }

    /** @param array<string, string> $imports */
    private function resolve(string $name, string $namespace, array $imports): string
    {
        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }
        $parts = explode('\\', $name, 2);
        $alias = strtolower($parts[0]);
        if (isset($imports[$alias])) {
            return $imports[$alias] . (isset($parts[1]) ? '\\' . $parts[1] : '');
        }
        return ($namespace === '' ? '' : $namespace . '\\') . $name;
    }

    /**
     * Reads a top-level `use` statement, records it and returns the index of its `;`.
     *
     * @param list<\PhpToken> $tokens
     * @param array<string, string> $imports
     * @param \Closure(?string, string, int): void $add
     */
    private function import(array $tokens, int $index, array &$imports, \Closure $add): int
    {
        $kind = 'class';
        $statement = '';
        $line = $tokens[$index]->line;
        $count = count($tokens);
        for ($cursor = $index + 1; $cursor < $count && $tokens[$cursor]->text !== ';'; ++$cursor) {
            if ($tokens[$cursor]->is(T_FUNCTION)) {
                $kind = 'function';
            } elseif ($tokens[$cursor]->is(T_CONST)) {
                $kind = 'const';
            } else {
                $statement .= $tokens[$cursor]->is(T_AS) ? ' as ' : $tokens[$cursor]->text;
            }
        }
        $entries = [];
        if (preg_match('/^(.*)\\\\\{(.*)\}$/s', $statement, $group) === 1) {
            foreach (explode(',', $group[2]) as $member) {
                if (trim($member) !== '') {
                    $entries[] = trim($group[1], '\\ ') . '\\' . trim($member);
                }
            }
        } else {
            $entries = explode(',', $statement);
        }
        foreach ($entries as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            $alias = null;
            if (preg_match('/^(.+?)\s+as\s+(\w+)$/i', $entry, $match) === 1) {
                [$entry, $alias] = [$match[1], $match[2]];
            }
            $entry = ltrim(trim($entry), '\\');
            $position = strrpos($entry, '\\');
            $alias ??= $position === false ? $entry : substr($entry, $position + 1);
            if ($kind === 'class') {
                $imports[strtolower($alias)] = $entry;
                $add(ExtractedPackages::forClass($entry), $entry, $line);
            } elseif ($kind === 'function') {
                $imports['function ' . strtolower($alias)] = $entry;
                $add(ExtractedPackages::forFunction($entry), $entry . '()', $line);
            }
        }
        return $cursor;
    }
}
