<?php

declare(strict_types=1);

/*
 * Dependency boundaries of the Nimbus packages (packages/nimbus and packages/nimbus-*).
 *
 * - The core (pushinbr/nimbus) must not reference a class, interface, trait, enum or
 *   function that another Nimbus package declares: the core offers extension points,
 *   packages plug into them.
 * - A package may reference another package's symbols only when its composer.json
 *   lists that package in require or suggest (suggest: the code checks that it is
 *   installed, and the package also lists it in require-dev for its tests).
 * - A package that references the core requires pushinbr/nimbus.
 *
 * Reads src/ and bin/ of every package with the PHP tokenizer (comments are ignored).
 *
 * Usage: php scripts/nimbus-boundary-check.php [packages directory]
 */

$packagesDirectory = $argv[1] ?? dirname(__DIR__) . '/packages';

/** @var array<string, array{dir: string, require: list<string>, suggest: list<string>, files: list<string>}> $packages */
$packages = [];
foreach (glob($packagesDirectory . '/nimbus*/composer.json') ?: [] as $manifestPath) {
    $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($manifest) || !is_string($manifest['name'] ?? null)) {
        continue;
    }
    if (($manifest['type'] ?? 'library') !== 'library') {
        continue; // metapackages, the skeleton and Rector rules declare no runtime symbols
    }
    $directory = dirname($manifestPath);
    $files = [];
    foreach (['src', 'bin'] as $sub) {
        if (!is_dir($directory . '/' . $sub)) {
            continue;
        }
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory . '/' . $sub, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo || !$file->isFile()) {
                continue;
            }
            $path = $file->getPathname();
            if ($file->getExtension() === 'php' || ($sub === 'bin' && str_starts_with((string) file_get_contents($path, length: 64), '#!/usr/bin/env php'))) {
                $files[] = $path;
            }
        }
    }
    sort($files);
    $packages[$manifest['name']] = [
        'dir' => $directory,
        'require' => array_keys(is_array($manifest['require'] ?? null) ? $manifest['require'] : []),
        'suggest' => array_keys(is_array($manifest['suggest'] ?? null) ? $manifest['suggest'] : []),
        'files' => $files,
    ];
}
if (!isset($packages['pushinbr/nimbus'])) {
    fwrite(STDERR, "packages/nimbus/composer.json was not found under {$packagesDirectory}.\n");
    exit(2);
}

/**
 * @return array{declared: list<string>, functions: list<string>, references: list<array{string, int, string}>}
 *         declared classes and functions (lower-cased FQN) and references (FQN, line, kind).
 */
function scan(string $path): array
{
    $tokens = token_get_all((string) file_get_contents($path));
    $namespace = '';
    $classImports = [];
    $functionImports = [];
    $declared = [];
    $functions = [];
    $references = [];
    $count = count($tokens);
    $significant = static function (int $from, int $step) use ($tokens, $count): ?array {
        for ($index = $from; $index >= 0 && $index < $count; $index += $step) {
            $token = $tokens[$index];
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            return ['index' => $index, 'token' => $token];
        }
        return null;
    };
    $resolveClass = static function (string $name) use (&$namespace, &$classImports): string {
        if ($name[0] === '\\') {
            return ltrim($name, '\\');
        }
        $parts = explode('\\', $name, 2);
        $alias = strtolower($parts[0]);
        if (isset($classImports[$alias])) {
            return $classImports[$alias] . (isset($parts[1]) ? '\\' . $parts[1] : '');
        }
        return ($namespace === '' ? '' : $namespace . '\\') . $name;
    };
    $depth = 0;
    $classDepth = null;
    for ($index = 0; $index < $count; ++$index) {
        $token = $tokens[$index];
        if (!is_array($token)) {
            if ($token === '{') {
                ++$depth;
            } elseif ($token === '}') {
                --$depth;
                if ($classDepth !== null && $depth < $classDepth) {
                    $classDepth = null;
                }
            }
            continue;
        }
        [$id, $text, $line] = $token;
        if ($id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
            ++$depth;
            continue;
        }
        if ($id === T_NAMESPACE) {
            $next = $significant($index + 1, 1);
            if ($next !== null && is_array($next['token']) && in_array($next['token'][0], [T_STRING, T_NAME_QUALIFIED], true)) {
                $namespace = $next['token'][1];
                $classImports = [];
                $functionImports = [];
                $index = $next['index'];
            }
            continue;
        }
        if ($id === T_USE && $classDepth === null) {
            // Top-level import: `use A\B [as C], D;`, `use function A\b;`, `use A\{B, C};`
            $kind = 'class';
            $statement = '';
            for ($cursor = $index + 1; $cursor < $count && $tokens[$cursor] !== ';'; ++$cursor) {
                $piece = $tokens[$cursor];
                if (is_array($piece) && $piece[0] === T_FUNCTION) {
                    $kind = 'function';
                    continue;
                }
                if (is_array($piece) && $piece[0] === T_CONST) {
                    $kind = 'const';
                    continue;
                }
                if (is_array($piece) && in_array($piece[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $statement .= is_array($piece) ? $piece[1] : $piece;
            }
            if (str_contains($statement, '(') || str_contains($statement, '$')) {
                continue; // closure `use ($x)`
            }
            $index = $cursor;
            $statement = preg_replace('/\s+/', ' ', trim($statement)) ?? '';
            $entries = [];
            if (preg_match('/^(.*)\\\\\{(.*)\}$/s', $statement, $group) === 1) {
                foreach (explode(',', $group[2]) as $member) {
                    if (trim($member) !== '') {
                        $entries[] = trim($group[1], '\\ ') . '\\' . trim($member);
                    }
                }
            } else {
                $entries = array_map('trim', explode(',', $statement));
            }
            foreach ($entries as $entry) {
                if ($entry === '') {
                    continue;
                }
                $alias = null;
                if (preg_match('/^(.+?)\s+as\s+(\w+)$/i', $entry, $match) === 1) {
                    [$entry, $alias] = [$match[1], $match[2]];
                }
                $entry = ltrim(trim($entry), '\\');
                $alias ??= substr($entry, (int) strrpos('\\' . $entry, '\\'));
                if ($kind === 'class') {
                    $classImports[strtolower($alias)] = $entry;
                    $references[] = [$entry, $line, 'class'];
                } elseif ($kind === 'function') {
                    $functionImports[strtolower($alias)] = $entry;
                    $references[] = [$entry, $line, 'function'];
                }
            }
            continue;
        }
        if (in_array($id, [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
            $previous = $significant($index - 1, -1);
            if ($previous !== null && is_array($previous['token']) && in_array($previous['token'][0], [T_DOUBLE_COLON, T_NEW], true)) {
                continue; // Foo::class, new class
            }
            $next = $significant($index + 1, 1);
            if ($next !== null && is_array($next['token']) && $next['token'][0] === T_STRING) {
                $declared[] = strtolower(($namespace === '' ? '' : $namespace . '\\') . $next['token'][1]);
                $classDepth = $depth + 1;
                $index = $next['index'];
            }
            continue;
        }
        if ($id === T_FUNCTION) {
            $next = $significant($index + 1, 1);
            if ($next !== null && $next['token'] === '&') {
                $next = $significant($next['index'] + 1, 1);
            }
            if ($next !== null && is_array($next['token']) && $next['token'][0] === T_STRING && $classDepth === null) {
                $functions[] = strtolower(($namespace === '' ? '' : $namespace . '\\') . $next['token'][1]);
                $index = $next['index'];
            }
            continue;
        }
        if ($id === T_CONSTANT_ENCAPSED_STRING) {
            $value = str_replace('\\\\', '\\', substr($text, 1, -1));
            if (preg_match('/^\\\\?Nimbus\\\\[A-Za-z0-9_\\\\]+$/', $value) === 1) {
                $references[] = [ltrim($value, '\\'), $line, 'string'];
            }
            continue;
        }
        if (!in_array($id, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
            continue;
        }
        $previous = $significant($index - 1, -1);
        $previousToken = $previous['token'] ?? null;
        if (is_array($previousToken) && in_array($previousToken[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_CONST, T_FUNCTION, T_GOTO, T_CASE], true)) {
            continue;
        }
        if ($previousToken === '#') {
            continue;
        }
        $next = $significant($index + 1, 1);
        $nextToken = $next['token'] ?? null;
        if ($id === T_STRING && in_array(strtolower($text), ['true', 'false', 'null', 'self', 'static', 'parent', 'array', 'callable', 'int', 'float', 'bool', 'string', 'iterable', 'object', 'mixed', 'void', 'never', 'list'], true)) {
            continue;
        }
        if ($nextToken === '(' && !(is_array($previousToken) && in_array($previousToken[0], [T_NEW, T_INSTANCEOF], true))) {
            // Function call: imported function, namespaced function or global fallback.
            $lower = strtolower($text);
            if ($id === T_NAME_FULLY_QUALIFIED) {
                $references[] = [ltrim($text, '\\'), $line, 'function'];
            } elseif (isset($functionImports[$lower])) {
                $references[] = [$functionImports[$lower], $line, 'function'];
            } else {
                $references[] = [($namespace === '' ? '' : $namespace . '\\') . $text, $line, 'function'];
                $references[] = [$text, $line, 'function'];
            }
            continue;
        }
        if ($nextToken === ':' && $id === T_STRING) {
            continue; // named argument or label
        }
        $references[] = [$resolveClass($text), $line, 'class'];
    }
    return ['declared' => $declared, 'functions' => $functions, 'references' => $references];
}

// Owner of every symbol.
$owners = [];
$scans = [];
foreach ($packages as $name => $package) {
    foreach ($package['files'] as $file) {
        $scan = scan($file);
        $scans[$name][$file] = $scan;
        foreach ([...$scan['declared'], ...$scan['functions']] as $symbol) {
            $owners[$symbol] ??= $name;
        }
    }
}

$errors = [];
foreach ($scans as $name => $files) {
    $allowed = array_merge($packages[$name]['require'], $packages[$name]['suggest']);
    foreach ($files as $file => $scan) {
        foreach ($scan['references'] as [$symbol, $line, $kind]) {
            $owner = $owners[strtolower($symbol)] ?? null;
            if ($owner === null || $owner === $name) {
                continue;
            }
            $relative = substr($file, strlen(dirname($packagesDirectory)) + 1);
            if ($name === 'pushinbr/nimbus') {
                $errors[] = "{$relative}:{$line} references {$symbol} of {$owner}: the core cannot depend on a package; add an extension point to the core instead.";
            } elseif (!in_array($owner, $allowed, true)) {
                $errors[] = "{$relative}:{$line} references {$symbol} of {$owner}, which {$name} neither requires nor suggests.";
            }
        }
    }
}

$errors = array_values(array_unique($errors));
if ($errors !== []) {
    fwrite(STDERR, "Nimbus package boundaries violated:\n- " . implode("\n- ", $errors) . "\n");
    exit(1);
}
$symbols = count($owners);
fwrite(STDOUT, 'Nimbus package boundaries hold: ' . count($packages) . " packages, {$symbols} symbols.\n");
