<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Ship\Bundle;
use Pam\Cli\Ship\Project;
use Pam\Cli\Ship\Runtime;

/** `pam build [directory] [--output DIR] [--entry FILE]`. */
final class Build implements Command
{
    public static function names(): array
    {
        return ['build'];
    }

    public function run(array $args, Io $io): int
    {
        $project = Project::current();
        if ($project !== null && $project->kind === Project::NATIVE) {
            throw Runtime::fail('PAM Native builds require `pam composer require pushinbr/pam-native`');
        }
        $target = '.';
        $output = 'dist';
        $entry = 'index.php';
        $positional = false;
        for ($index = 0; $index < count($args); $index++) {
            $argument = $args[$index];
            if ($argument === '--output') {
                $output = $args[++$index] ?? throw Runtime::fail('--output requires a directory');
            } elseif ($argument === '--entry') {
                $entry = $args[++$index] ?? throw Runtime::fail('--entry requires a PHP file');
            } elseif (str_starts_with($argument, '-')) {
                throw Runtime::fail("unknown build option: {$argument}");
            } elseif (!$positional) {
                $target = $argument;
                $positional = true;
            } else {
                throw Runtime::fail('build accepts at most one project directory');
            }
        }
        $resolved = realpath($target);
        if ($resolved === false) {
            throw Runtime::unavailable("cannot open {$target}: No such file or directory (os error 2)");
        }
        $output = str_starts_with($output, '/') ? $output : Runtime::join($resolved, $output);
        return Bundle::build($resolved, $output, $entry, $io);
    }
}
