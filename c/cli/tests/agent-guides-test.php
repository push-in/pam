<?php

declare(strict_types=1);

// The AGENTS.md that `pam init` writes for each template, and the one of
// packages/skeleton, may only cite commands that exist: `pam help <command>`
// answers for each `pam <command>`, or `pam <path>` names a file of the project.
// Each `pam make:<generator> <args>` example also runs in a copy of the project.
// Run with the binary under test: ./c/build/bin/pam c/cli/tests/agent-guides-test.php
require dirname(__DIR__) . '/src/autoload.php';

use Pam\Cli\Init\Scaffold;
use Pam\Cli\Project;

$pam = PHP_BINARY;
$repository = dirname(__DIR__, 3);
$root = sys_get_temp_dir() . '/pam-agent-guides-test-' . getmypid();
$remove = static function (string $path) use (&$remove): void {
    if (is_dir($path) && !is_link($path)) {
        foreach (scandir($path) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                $remove($path . '/' . $name);
            }
        }
        rmdir($path);
    } elseif (file_exists($path) || is_link($path)) {
        unlink($path);
    }
};
$run = static function (array $command, string $cwd) use ($pam): int {
    $process = proc_open(
        [$pam, ...$command],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        $cwd,
        ['PAM_NO_LOCAL_PACKAGES' => '1', 'NO_COLOR' => '1'] + getenv(),
    );
    return is_resource($process) ? proc_close($process) : -1;
};

/** @return list<string> the first word after each `pam` in the code spans and code blocks of $markdown */
function cited_commands(string $markdown): array
{
    preg_match_all('/```[^\n]*\n(.*?)```|`([^`\n]+)`/s', $markdown, $code, PREG_SET_ORDER);
    $commands = [];
    foreach ($code as $match) {
        preg_match_all('/(?:^|[\s;&|(])pam\s+([^\s`]+)/', ($match[1] ?? '') . ($match[2] ?? ''), $words);
        foreach ($words[1] as $word) {
            // `pam <script.php>` and `pam composer …` are placeholders, not commands.
            if (!str_starts_with($word, '<') && !str_starts_with($word, '…') && !str_starts_with($word, '-')) {
                $commands[] = $word;
            }
        }
    }
    return array_values(array_unique($commands));
}

/** @return list<list<string>> each `pam make:<generator> <args>` of $markdown, as the argument list after `pam` */
function cited_generators(string $markdown): array
{
    preg_match_all('/```[^\n]*\n(.*?)```|`([^`\n]+)`/s', $markdown, $code, PREG_SET_ORDER);
    $invocations = [];
    foreach ($code as $match) {
        foreach (preg_split('/\n|&&|;|\|/', ($match[1] ?? '') . ($match[2] ?? '')) ?: [] as $line) {
            if (preg_match('/(?:^|\s)pam\s+(make:\S+(?:\s+\S+)*)/', trim($line), $words) === 1) {
                $invocations[] = preg_split('/\s+/', trim($words[1])) ?: [];
            }
        }
    }
    return array_values(array_unique($invocations, SORT_REGULAR));
}

/**
 * Runs each generator example of $markdown in a copy of $project, so an example the
 * generator refuses (a snake_case name where it wants PascalCase) fails the test.
 *
 * @return list<string> what is wrong with $markdown
 */
$generatorProblems = static function (string $markdown, string $project, string $scratch) use ($run, &$remove): array {
    $found = [];
    $invocations = cited_generators($markdown);
    if ($invocations === []) {
        return [];
    }
    $remove($scratch);
    $copy = static function (string $from, string $to) use (&$copy): void {
        mkdir($to, 0777, true);
        foreach (scandir($from) ?: [] as $name) {
            if ($name === '.' || $name === '..' || $name === 'vendor' || $name === 'node_modules') {
                continue;
            }
            is_dir("{$from}/{$name}") && !is_link("{$from}/{$name}") ? $copy("{$from}/{$name}", "{$to}/{$name}") : copy("{$from}/{$name}", "{$to}/{$name}");
        }
    };
    $copy($project, $scratch);
    // PAM Native generators come from pushinbr/pam-native, which `--no-install` leaves out.
    $native = Project::discover($scratch)?->kind === Project::NATIVE;
    foreach ($invocations as $arguments) {
        if ($native) {
            continue;
        }
        $status = $run($arguments, $scratch);
        if ($status !== 0) {
            $found[] = '`pam ' . implode(' ', $arguments) . "` fails in the project (exit {$status})";
        }
    }
    $remove($scratch);
    return $found;
};

$known = [];
/**
 * @param list<string> $files paths that exist in the project the guide is for
 * @return list<string> what is wrong with $markdown
 */
$problems = static function (string $markdown, array $files) use (&$known, $run, $root): array {
    $found = [];
    $commands = cited_commands($markdown);
    if ($commands === []) {
        $found[] = 'cites no pam command';
    }
    foreach ($commands as $command) {
        if (str_contains($command, '/') || str_ends_with($command, '.php') || in_array($command, ['artisan'], true)) {
            if (!in_array($command, $files, true)) {
                $found[] = "`pam {$command}` names a file the project does not have";
            }
            continue;
        }
        // `pam help` is the help itself; every other command has a help page.
        $known[$command] ??= $command === 'help' || $run(['help', $command], $root) === 0;
        if (!$known[$command]) {
            $found[] = "`pam {$command}` is not a command (`pam help {$command}` fails)";
        }
    }
    return $found;
};
/** @return list<string> every file under $directory, relative */
$filesOf = static function (string $directory): array {
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $path => $file) {
        $files[] = substr((string) $path, strlen($directory) + 1);
    }
    return $files;
};

$failures = 0;
$fail = static function (string $message) use (&$failures): void {
    fwrite(STDERR, "FAIL {$message}\n");
    $failures++;
};

$remove($root);
mkdir($root, 0777, true);

// The checker itself: an altered guide must fail.
$mutants = [
    'unknown command' => "Run `pam deploy-everything` first.\n",
    'missing script' => "Open a shell with `pam bin/missing tinker`.\n",
    'no command' => "Nothing to run here.\n",
];
foreach ($mutants as $label => $markdown) {
    if ($problems($markdown, ['bin/nimbus']) === []) {
        $fail("the checker accepts the {$label} mutant");
    }
}
if ($problems("Run `pam test` or:\n\n```bash\ncd app && pam dev index.php\n```\n", []) !== []) {
    $fail('the checker rejects a valid guide');
}
if (cited_generators("Use `pam make:controller Name`, `pam make:view a.b`:\n\n```bash\npam make:test OrdersTest && pam test\n```\n") !== [['make:controller', 'Name'], ['make:view', 'a.b'], ['make:test', 'OrdersTest']]) {
    $fail('the checker does not find the generator examples of a guide');
}

$guides = 0;
foreach (['raw', 'api', 'web', 'native', 'native-ui', 'desktop', 'product'] as $template) {
    $status = $run(['init', $template, '--template', $template, '--no-install', '--no-interaction', '--name', 'Demo App', '--application-id', 'com.example.demo'], $root);
    if ($status !== 0) {
        $fail("pam init --template {$template} exited with {$status}");
        continue;
    }
    $project = "{$root}/{$template}";
    $files = $filesOf($project);
    $projects = array_map('dirname', array_values(array_filter($files, static fn (string $file): bool => basename($file) === 'pam.json')));
    foreach ($projects as $directory) {
        $label = $directory === '.' ? $template : "{$template}/{$directory}";
        $base = $directory === '.' ? $project : "{$project}/{$directory}";
        foreach (['AGENTS.md', 'CLAUDE.md'] as $name) {
            if (!is_file("{$base}/{$name}")) {
                $fail("{$label} has no {$name}");
                continue 2;
            }
        }
        if (file_get_contents("{$base}/CLAUDE.md") !== "@AGENTS.md\n") {
            $fail("{$label}/CLAUDE.md does not import AGENTS.md");
        }
        $guide = (string) file_get_contents("{$base}/AGENTS.md");
        foreach ([...$problems($guide, $filesOf($base)), ...$generatorProblems($guide, $base, "{$root}/generators")] as $problem) {
            $fail("{$label}/AGENTS.md: {$problem}");
        }
        $guides++;
    }
}

// Laravel needs the network to scaffold: check its guide as `pam init` writes it,
// with the two files every Laravel project created by pam init has.
$laravelNote = (string) file_get_contents(dirname(__DIR__) . '/templates/agents/laravel-skeleton.md');
foreach ($problems(Scaffold::agentGuideText('laravel') . $laravelNote, ['artisan', 'pam.php']) as $problem) {
    $fail("laravel AGENTS.md: {$problem}");
}
// The Laravel skeleton ships its own AGENTS.md and CLAUDE.md: the PAM guide and
// the note come first, and the skeleton's text stays after them.
$laravel = "{$root}/laravel";
mkdir($laravel);
file_put_contents("{$laravel}/AGENTS.md", "SKELETON AGENTS\n");
file_put_contents("{$laravel}/CLAUDE.md", "SKELETON CLAUDE\n");
Scaffold::agentGuide($laravel, 'laravel');
foreach (['AGENTS.md' => "SKELETON AGENTS\n", 'CLAUDE.md' => "SKELETON CLAUDE\n"] as $name => $skeletonText) {
    $expected = Scaffold::agentGuideText('laravel') . "\n" . $laravelNote . "\n" . $skeletonText;
    if (file_get_contents("{$laravel}/{$name}") !== $expected) {
        $fail("laravel {$name}: the PAM guide is not followed by the skeleton's own text");
    }
}
$remove($laravel);
mkdir($laravel);
Scaffold::agentGuide($laravel, 'laravel');
if (file_get_contents("{$laravel}/AGENTS.md") !== Scaffold::agentGuideText('laravel') || file_get_contents("{$laravel}/CLAUDE.md") !== "@AGENTS.md\n") {
    $fail('laravel without its own guides: AGENTS.md and CLAUDE.md are not the PAM ones');
}
$guides++;

$skeleton = "{$repository}/packages/skeleton";
// `composer create-project` leaves no pam.json: `pam make:*`, `pam lint` and `pam format`
// still need to see a Nimbus API project there.
mkdir("{$root}/skeleton-kind");
copy("{$skeleton}/composer.json", "{$root}/skeleton-kind/composer.json");
if (Project::discover("{$root}/skeleton-kind")?->kind !== Project::API) {
    $fail('a project created from packages/skeleton is not discovered as a PAM API project');
}
// The same rule lives in Ops\Project (pam test) and in the native CLI (pam info, clean, commands).
if ((\Pam\Cli\Ops\Project::discover("{$root}/skeleton-kind")['kind'] ?? null) !== \Pam\Cli\Ops\Project::API) {
    $fail('Ops\\Project does not discover a project created from packages/skeleton as a PAM API project');
}
if ($run(['info'], "{$root}/skeleton-kind") !== 0) {
    $fail('`pam info` does not see a project created from packages/skeleton as a PAM project');
}
$remove("{$root}/skeleton-kind");
$skeletonGuide = (string) @file_get_contents("{$skeleton}/AGENTS.md");
foreach ([...$problems($skeletonGuide, $filesOf($skeleton)), ...$generatorProblems($skeletonGuide, $skeleton, "{$root}/generators")] as $problem) {
    $fail("packages/skeleton/AGENTS.md: {$problem}");
}
if (!str_contains($skeletonGuide, rtrim((string) file_get_contents(dirname(__DIR__) . '/templates/agents/_runtime.md')))) {
    $fail('packages/skeleton/AGENTS.md lacks the current c/cli/templates/agents/_runtime.md');
}
if (@file_get_contents("{$skeleton}/CLAUDE.md") !== "@AGENTS.md\n") {
    $fail('packages/skeleton/CLAUDE.md does not import AGENTS.md');
}
$guides++;

$remove($root);
if ($failures > 0) {
    exit(1);
}
echo "agent guides: {$guides} guides, " . count($known) . " commands checked\n";
