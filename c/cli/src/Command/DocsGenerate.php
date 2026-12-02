<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Doctor\CatalogDocument;
use Pam\Cli\Fail;
use Pam\Cli\Io;
use Pam\Cli\Paths;

/** `pam docs:generate [PATH] [--check]`: the CLI reference from the catalog. */
final class DocsGenerate implements Command
{
    private const DEFAULT_PATH = 'docs/cli-reference.md';

    public static function names(): array
    {
        return ['docs:generate'];
    }

    public function run(array $args, Io $io): int
    {
        $check = false;
        $path = self::DEFAULT_PATH;
        foreach ($args as $argument) {
            if ($argument === '--check') {
                $check = true;
            } elseif ($path === self::DEFAULT_PATH) {
                $path = $argument;
            } else {
                throw new Fail('docs:generate accepts one output path');
            }
        }
        $expected = CatalogDocument::reference();
        if ($check) {
            return Paths::read($path) === $expected ? 0 : 1;
        }
        $parent = dirname($path);
        if ($parent !== '.' && $parent !== '') {
            Paths::mkdir($parent);
        }
        Paths::write($path, $expected);
        $io->line("Generated {$path}");
        return 0;
    }
}
