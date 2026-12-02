<?php

declare(strict_types=1);

namespace Pam\Cli\Ship;

/** Rust `composer::discover`: the nearest installed Composer project. */
final class Composer
{
    /** @return array{root: string, manifest: string, vendor: string, autoload: string}|null */
    public static function discover(string $entry): ?array
    {
        if (is_dir($entry)) {
            $directory = $entry;
        } else {
            $directory = dirname($entry);
        }
        $nearest = null;
        while (true) {
            $manifest = Runtime::join($directory, 'composer.json');
            if (is_file($manifest)) {
                $source = @file_get_contents($manifest);
                if ($source === false) {
                    throw Runtime::fail("cannot read {$manifest}: " . Runtime::osError($manifest));
                }
                try {
                    $composer = Json::decode($source);
                } catch (\JsonException $error) {
                    throw Runtime::fail("invalid {$manifest}: " . $error->getMessage());
                }
                $configured = $composer->config->{'vendor-dir'} ?? 'vendor';
                if (!is_string($configured)) {
                    $configured = 'vendor';
                }
                $vendor = Runtime::join($directory, $configured);
                $project = [
                    'root' => $directory,
                    'manifest' => $manifest,
                    'vendor' => $vendor,
                    'autoload' => $vendor . '/autoload.php',
                ];
                if (is_file($project['autoload'])) {
                    return $project;
                }
                $nearest ??= $project;
            }
            if ($directory === '/' || $directory === '' || $directory === '.') {
                return $nearest;
            }
            $parent = dirname($directory);
            if ($parent === $directory) {
                return $nearest;
            }
            $directory = $parent;
        }
    }
}
