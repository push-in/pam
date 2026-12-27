<?php

declare(strict_types=1);

namespace Pam\Cli\Ops;

use Pam\Cli\Paths;

/**
 * Project and Composer discovery used by dev/test/composer
 * (project::discover and composer::discover in the Rust CLI).
 */
final class Project
{
    public const API = 1;
    public const NATIVE = 2;
    public const LARAVEL = 3;
    public const DESKTOP = 4;
    public const RAW = 5;
    public const PRODUCT = 6;

    /** @return array{root: string, kind: int}|null */
    public static function discover(string $start): ?array
    {
        if (is_file($start)) {
            $start = dirname($start);
        }
        foreach (Paths::untilUntrusted(self::ancestors($start)) as $directory) {
            $kind = self::manifestKind($directory);
            if ($kind !== null) {
                return ['root' => $directory, 'kind' => $kind];
            }
            if (is_file("{$directory}/pam-native.json")) {
                return ['root' => $directory, 'kind' => self::NATIVE];
            }
            if (is_file("{$directory}/artisan")) {
                return ['root' => $directory, 'kind' => self::LARAVEL];
            }
            $kind = self::composerKind($directory);
            if ($kind !== null) {
                return ['root' => $directory, 'kind' => $kind];
            }
        }
        return null;
    }

    /** project::discover(current_dir()). */
    public static function current(): ?array
    {
        $directory = getcwd();
        return $directory === false ? null : self::discover($directory);
    }

    /**
     * composer::discover(): the nearest composer.json whose vendor autoload
     * exists, else the nearest composer.json.
     *
     * @return array{root: string, manifest: string, vendor: string, autoload: string}|null
     */
    public static function composer(string $entry): ?array
    {
        $start = is_dir($entry) ? $entry : dirname($entry);
        $nearest = null;
        foreach (Paths::untilUntrusted(self::ancestors($start)) as $directory) {
            $manifest = self::join($directory, 'composer.json');
            if (!is_file($manifest)) {
                continue;
            }
            $contents = @file_get_contents($manifest);
            if ($contents === false) {
                throw new \RuntimeException("cannot read {$manifest}: " . Args::osError($manifest));
            }
            try {
                $composer = Json::decode($contents);
            } catch (\JsonException $error) {
                throw new \RuntimeException("invalid {$manifest}: {$error->getMessage()}");
            }
            $vendor = is_array($composer) && is_string($composer['config']['vendor-dir'] ?? null) ? $composer['config']['vendor-dir'] : 'vendor';
            $vendor = str_starts_with($vendor, '/') ? $vendor : self::join($directory, $vendor);
            $project = ['root' => $directory, 'manifest' => $manifest, 'vendor' => $vendor, 'autoload' => self::join($vendor, 'autoload.php')];
            if (is_file($project['autoload'])) {
                return $project;
            }
            $nearest ??= $project;
        }
        return $nearest;
    }

    /** Path::ancestors(): the path itself, then each parent up to the root. @return list<string> */
    public static function ancestors(string $path): array
    {
        $path = rtrim($path, '/');
        $path = $path === '' ? '/' : $path;
        $result = [$path];
        while ($path !== '/' && $path !== '.' && $path !== '') {
            $parent = dirname($path);
            if ($parent === $path || ($parent === '.' && !str_starts_with($path, '.'))) {
                break;
            }
            $path = $parent;
            $result[] = $path;
        }
        return $result;
    }

    public static function join(string $directory, string $name): string
    {
        return $directory === '/' ? "/{$name}" : "{$directory}/{$name}";
    }

    private static function manifestKind(string $directory): ?int
    {
        $source = @file_get_contents(self::join($directory, 'pam.json'));
        if ($source === false) {
            return null;
        }
        try {
            $manifest = Json::decode($source);
        } catch (\JsonException) {
            return null;
        }
        $kind = is_array($manifest) ? ($manifest['type'] ?? null) : null;
        return is_int($kind) && $kind >= 1 && $kind <= 6 ? $kind : null;
    }

    private static function composerKind(string $directory): ?int
    {
        $source = @file_get_contents(self::join($directory, 'composer.json'));
        if ($source === false) {
            return null;
        }
        try {
            $manifest = Json::decode($source);
        } catch (\JsonException) {
            return null;
        }
        $require = is_array($manifest) ? ($manifest['require'] ?? null) : null;
        if (!is_array($require) || (array_is_list($require) && $require !== [])) {
            return null;
        }
        $names = array_map('strval', array_keys($require));
        foreach ($names as $name) {
            if (str_contains($name, 'pam-native')) {
                return self::NATIVE;
            }
        }
        if (in_array('laravel/framework', $names, true)) {
            return self::LARAVEL;
        }
        foreach ($names as $name) {
            if ($name === 'pushinbr/pam-desktop' || str_contains($name, 'pam/desktop')) {
                return self::DESKTOP;
            }
        }
        foreach ($names as $name) {
            // A Nimbus application without pam.json (`composer create-project pushinbr/nimbus-skeleton`).
            if (str_starts_with($name, 'pam/') || $name === 'pushinbr/nimbus') {
                return self::API;
            }
        }
        foreach ($names as $name) {
            // Another framework's application served from PAM workers (pam-leaf and the like).
            if (in_array($name, \Pam\Cli\Project::RUNTIME_BRIDGES, true)) {
                return self::RAW;
            }
        }
        return null;
    }
}
