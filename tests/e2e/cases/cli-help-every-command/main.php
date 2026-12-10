<?php

declare(strict_types=1);

// Every command that `pam --help` lists has focused help: `pam help <command>`
// and `pam <command> --help` exit 0 for each name of each line ("heap |
// fibers | connections", "dashboard:start|status|stop" and "make:*"
// included), outside any project. `pam composer --help` is Composer's own
// help. A command added to the list without a page or a catalog summary, or
// one that runs instead of explaining itself, fails here.
function run(array $arguments): array
{
    $process = proc_open([PHP_BINARY, ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['NO_COLOR' => '1'] + getenv());
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $output];
}

[, $usage] = run(['--help']);
$names = [];
$section = null;
foreach (explode("\n", $usage) as $line) {
    if (preg_match('/^[A-Z]+$/', $line) === 1) {
        $section = $line;
        continue;
    }
    if (!in_array($section, ['RUNTIME', 'OBSERVE', 'PROJECT', 'SHIP'], true) || !str_starts_with($line, '  ')) {
        continue;
    }
    $column = preg_split('/\s{2,}/', trim($line))[0];
    $family = null;
    foreach (preg_split('/\s*\|\s*/', $column) as $alternative) {
        $word = explode(' ', $alternative)[0];
        if ($word === '' || $word[0] === '<' || $word[0] === '[') {
            continue;
        }
        // "dashboard:start|status|stop": status and stop belong to dashboard:
        if ($family !== null && !str_contains($word, ':')) {
            $word = $family . $word;
        }
        $family = str_contains($word, ':') && !str_ends_with($word, '*') ? substr($word, 0, strpos($word, ':') + 1) : $family;
        $names[$word] = true;
    }
}

$missing = [];
$flag = [];
foreach (array_keys($names) as $name) {
    [$status, $output] = run(['help', $name]);
    if ($status !== 0) {
        $missing[] = "{$name}: " . strtok($output, "\n");
    }
    if ($name === 'composer' || $name === 'make:*') {
        continue;
    }
    [$status, $output] = run([$name, '--help']);
    if ($status !== 0 || !str_starts_with($output, 'PAM / ')) {
        $flag[] = "{$name} --help: " . strtok($output, "\n");
    }
}
echo count($names) >= 40 ? "commands listed: at least 40\n" : 'commands listed: only ' . count($names) . "\n";
echo $missing === [] ? "every listed command has focused help\n" : "without focused help:\n  " . implode("\n  ", $missing) . "\n";
echo $flag === [] ? "every listed command explains itself with --help\n" : "--help not answered:\n  " . implode("\n  ", $flag) . "\n";
