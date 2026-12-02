<?php

declare(strict_types=1);

namespace Nimbus\Rector\Upgrade;

/**
 * `vendor/bin/nimbus-packages`: lists the packages extracted from `pushinbr/nimbus` 0.8
 * that the application's code uses, the ones composer.json lacks, and with `--write`
 * adds them to `require`.
 */
final class PackagesCommand
{
    public const DEFAULT_PATHS = ['app', 'bootstrap', 'config', 'database', 'routes', 'routes.php', 'src', 'tests', 'index.php'];

    /** @var \Closure(string): void */
    private \Closure $output;

    /** @var \Closure(string): void */
    private \Closure $error;

    /**
     * @param (\Closure(string): void)|null $output
     * @param (\Closure(string): void)|null $error
     */
    public function __construct(?\Closure $output = null, ?\Closure $error = null)
    {
        $this->output = $output ?? static function (string $text): void {
            fwrite(STDOUT, $text);
        };
        $this->error = $error ?? static function (string $text): void {
            fwrite(STDERR, $text);
        };
    }

    /**
     * @param list<string> $arguments Command-line arguments without the program name.
     * @return int 0: nothing missing (or written), 1: packages missing, 2: usage or I/O error.
     */
    public function run(array $arguments, string $workingDirectory): int
    {
        $write = false;
        $composer = null;
        $paths = [];
        foreach ($arguments as $argument) {
            if ($argument === '--help' || $argument === '-h') {
                ($this->output)(self::help());
                return 0;
            }
            if ($argument === '--write') {
                $write = true;
            } elseif (str_starts_with($argument, '--composer=')) {
                $composer = substr($argument, strlen('--composer='));
            } elseif (str_starts_with($argument, '-')) {
                ($this->error)("Unknown option {$argument}.\n\n" . self::help());
                return 2;
            } else {
                $paths[] = $argument;
            }
        }
        $absolute = static fn (string $path): string => str_starts_with($path, '/') ? $path : rtrim($workingDirectory, '/') . '/' . $path;
        $composer = $absolute($composer ?? 'composer.json');
        if ($paths === []) {
            foreach (self::DEFAULT_PATHS as $default) {
                if (file_exists($absolute($default))) {
                    $paths[] = $default;
                }
            }
        }
        if ($paths === []) {
            ($this->error)("No application code found; pass the paths to scan.\n");
            return 2;
        }

        $usages = (new UsageScanner())->scan(array_map($absolute, $paths));
        if ($usages === []) {
            ($this->output)("The code does not use any package extracted from pushinbr/nimbus in 0.8.\n");
            return 0;
        }

        $manifest = null;
        if (is_file($composer)) {
            $contents = file_get_contents($composer);
            $manifest = is_string($contents) ? json_decode($contents, true) : null;
            if (!is_array($manifest)) {
                ($this->error)("{$composer} is not valid JSON.\n");
                return 2;
            }
        } elseif ($write) {
            ($this->error)("{$composer} does not exist.\n");
            return 2;
        }
        $installed = [];
        foreach (['require', 'require-dev'] as $section) {
            $packages = is_array($manifest[$section] ?? null) ? $manifest[$section] : [];
            foreach (array_keys($packages) as $package) {
                $installed[] = (string) $package;
            }
        }
        $full = in_array(ExtractedPackages::FULL, $installed, true);

        /** @var array<string, list<array{package: string, symbol: string, file: string, line: int}>> $byPackage */
        $byPackage = [];
        foreach ($usages as $usage) {
            $byPackage[$usage['package']][] = $usage;
        }
        ksort($byPackage);
        $missing = [];
        $width = max(array_map('strlen', array_keys($byPackage)));
        $root = rtrim($workingDirectory, '/') . '/';
        $lines = "Packages extracted from pushinbr/nimbus in 0.8 that the code uses:\n";
        foreach ($byPackage as $package => $packageUsages) {
            $present = $full || in_array($package, $installed, true);
            if (!$present) {
                $missing[] = $package;
            }
            $first = $packageUsages[0];
            $file = str_starts_with($first['file'], $root) ? substr($first['file'], strlen($root)) : $first['file'];
            $more = count($packageUsages) > 1 ? sprintf(' and %d more', count($packageUsages) - 1) : '';
            $lines .= sprintf(
                "  %-{$width}s  %-8s  %s (%s:%d)%s\n",
                $package,
                $present ? 'ok' : 'missing',
                $first['symbol'],
                $file,
                $first['line'],
                $more,
            );
        }
        ($this->output)($lines);
        if ($missing === []) {
            ($this->output)($full ? "\npushinbr/nimbus-full is required: every package is installed.\n" : "\nNothing is missing.\n");
            return 0;
        }
        if (!$write) {
            ($this->output)("\nMissing: pam composer require " . implode(' ', $missing) . "\n");
            return 1;
        }

        // Decoded as objects, so empty `{}` sections stay objects when written back.
        $document = json_decode((string) file_get_contents($composer));
        if (!$document instanceof \stdClass) {
            ($this->error)("{$composer} is not a JSON object.\n");
            return 2;
        }
        $require = isset($document->require) && $document->require instanceof \stdClass ? get_object_vars($document->require) : [];
        foreach ($missing as $package) {
            $require[$package] = ExtractedPackages::CONSTRAINT;
        }
        $document->require = (object) self::sorted($require);
        $encoded = json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($encoded) || file_put_contents($composer, $encoded . "\n") === false) {
            ($this->error)("Could not write {$composer}.\n");
            return 2;
        }
        ($this->output)(sprintf(
            "\nAdded to %s: %s (%s). Run: pam composer update %s\n",
            basename($composer),
            implode(', ', $missing),
            ExtractedPackages::CONSTRAINT,
            implode(' ', $missing),
        ));
        return 0;
    }

    /**
     * `php` first, then platform packages (`ext-*`, `lib-*`), then the rest sorted.
     *
     * @param array<mixed> $require
     * @return array<mixed>
     */
    private static function sorted(array $require): array
    {
        uksort($require, static function (int|string $left, int|string $right): int {
            $rank = static fn (string $name): int => $name === 'php' ? 0 : (preg_match('/^(ext|lib)-/', $name) === 1 ? 1 : 2);
            return [$rank((string) $left), (string) $left] <=> [$rank((string) $right), (string) $right];
        });
        return $require;
    }

    public static function help(): string
    {
        return <<<'HELP'
            Usage: vendor/bin/nimbus-packages [--write] [--composer=composer.json] [path...]

            Lists the packages that Nimbus 0.8 moved out of pushinbr/nimbus and that the
            application's code uses (Nimbus\View, Nimbus\Redis, view(), $app->openApi(), ...),
            and the ones composer.json does not require yet.

              path...            files or directories to scan (default: app bootstrap config
                                 database routes routes.php src tests index.php)
              --composer=FILE    the manifest to check (default: composer.json)
              --write            add the missing packages to "require" with ^0.8

            Exit code: 0 nothing missing (or written), 1 packages missing, 2 error.

            HELP;
    }
}
