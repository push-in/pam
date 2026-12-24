<?php

declare(strict_types=1);

namespace Pam\Cli;

/** Composer project discovery (port of src/composer.rs `discover`). */
final class Composer
{
    /**
     * Nearest composer.json above $entry whose autoloader exists, else the
     * nearest composer.json.
     *
     * @return array{root: string, manifest: string, vendor: string, autoload: string}|null
     */
    public static function discover(string $entry): ?array
    {
        $start = is_dir($entry) ? $entry : dirname($entry);
        $nearest = null;
        foreach (Paths::trustedAncestors($start) as $directory) {
            $manifest = Paths::join($directory, 'composer.json');
            if (!is_file($manifest)) {
                continue;
            }
            $composer = Project::readJson($manifest);
            $vendor = is_array($composer) && is_string($composer['config']['vendor-dir'] ?? null)
                ? $composer['config']['vendor-dir']
                : 'vendor';
            $vendor = str_starts_with($vendor, '/') ? $vendor : Paths::join($directory, $vendor);
            $project = [
                'root' => $directory,
                'manifest' => $manifest,
                'vendor' => $vendor,
                'autoload' => Paths::join($vendor, 'autoload.php'),
            ];
            if (is_file($project['autoload'])) {
                return $project;
            }
            $nearest ??= $project;
        }
        return $nearest;
    }
}
