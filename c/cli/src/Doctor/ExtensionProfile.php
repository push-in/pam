<?php

declare(strict_types=1);

namespace Pam\Cli\Doctor;

use Pam\Cli\Fail;
use Pam\Cli\Paths;
use Pam\Cli\Process;

/**
 * Explainable PHP extension profile derived from composer.json and
 * composer.lock (port of src/extension_profile.rs).
 */
final class ExtensionProfile
{
    /**
     * `pam -r` preloads the Composer autoloader of the project around its
     * working directory. The probes run PHP without the project's extensions
     * on purpose, so inside a project Composer's platform check would abort them.
     */
    private const NEUTRAL_DIRECTORY = '/';

    public const STATE_READY = 1;
    public const STATE_MISSING_REQUIRED_EXTENSION = 2;
    public const STATE_NO_DYNAMIC_EXTENSIONS_REQUIRED = 3;

    private const SOURCE_ROOT_PRODUCTION = 1;
    private const SOURCE_ROOT_DEVELOPMENT = 2;
    private const SOURCE_LOCKED_PRODUCTION = 3;
    private const SOURCE_LOCKED_DEVELOPMENT = 4;

    private const MAX_DOCUMENT_BYTES = 4 * 1024 * 1024;
    private const MAX_REQUIREMENTS = 4096;
    private const MODULE_INVENTORY_SCRIPT = '$m=get_loaded_extensions();sort($m,SORT_STRING);echo json_encode($m,JSON_THROW_ON_ERROR);';
    private const CONTENT_HASH_SCRIPT = '$c=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR);$k=[\'name\',\'version\',\'require\',\'require-dev\',\'conflict\',\'replace\',\'provide\',\'minimum-stability\',\'prefer-stable\',\'repositories\',\'extra\'];$r=array_intersect_key($c,array_flip($k));if(isset($c[\'config\'][\'platform\'])){$r[\'config\'][\'platform\']=$c[\'config\'][\'platform\'];}ksort($r);echo hash(\'md5\',json_encode($r,JSON_THROW_ON_ERROR,512));';

    /**
     * The report in serde struct order (schemaVersion ... arguments).
     *
     * @return array<string, mixed>
     */
    public static function derive(string $target, bool $includeDev): array
    {
        $root = self::discoverRoot($target);
        $lockContentHash = self::verifyLockFreshness($root);
        $compatible = self::loadedExtensions(false);
        $baseline = self::withoutStaticExtensions(self::loadedExtensions(true));
        return self::buildReport($root, $includeDev, $compatible, $baseline, $lockContentHash);
    }

    private static function discoverRoot(string $target): string
    {
        $resolved = realpath($target);
        if ($resolved === false) {
            throw new Fail("cannot resolve {$target}: No such file or directory (os error 2)");
        }
        $start = is_dir($resolved) ? $resolved : dirname($resolved);
        foreach (Paths::ancestors($start) as $directory) {
            if (is_file(Paths::join($directory, 'composer.json'))) {
                return $directory;
            }
        }
        throw new Fail("no composer.json found from {$start}");
    }

    /** @return list<string> */
    private static function loadedExtensions(bool $isolated): array
    {
        $environment = Process::environment();
        unset($environment['PAM_INI_ENTRIES']);
        if ($isolated) {
            // An empty PHP_INI_SCAN_DIR (no conf.d scan) cannot cross proc_open,
            // which drops empty values; a missing directory scans nothing too.
            $environment['PHP_INI_SCAN_DIR'] = '/nonexistent/pam-no-ini-scan';
        }
        $output = Process::capture([Paths::binary(), '-r', self::MODULE_INVENTORY_SCRIPT], self::NEUTRAL_DIRECTORY, $environment);
        if ($output['code'] !== 0) {
            throw new Fail(sprintf(
                'PHP extension inventory failed with status exit status: %d: %s',
                $output['code'],
                trim($output['stderr']),
            ));
        }
        if (strlen($output['stdout']) > 64 * 1024) {
            throw new Fail('PHP extension inventory exceeded 64 KiB');
        }
        $modules = json_decode($output['stdout'], true);
        if (!is_array($modules) || !array_is_list($modules) || array_filter($modules, 'is_string') !== $modules) {
            throw new Fail('invalid PHP extension inventory: ' . json_last_error_msg());
        }
        if (count($modules) > 1024 || array_filter($modules, static fn (string $module): bool => strlen($module) > 128) !== []) {
            throw new Fail('PHP extension inventory exceeds safety bounds');
        }
        return $modules;
    }

    /**
     * Whether this pam links every PHP extension in, so `--php-extension`
     * has nothing to leave out (PAM-W001): the static Linux x86_64 build lists
     * them (pam_cli_static_extensions()), and the macOS build ships no shared
     * module. False when the extension directory is unknown.
     */
    public static function everyExtensionBuiltIn(): bool
    {
        if (function_exists('pam_cli_static_extensions') && pam_cli_static_extensions() !== []) {
            return true;
        }
        $directory = getenv('PAM_EXTENSION_DIR');
        if (!is_string($directory) || $directory === '' || !is_dir($directory)) {
            return false;
        }
        return glob($directory . '/*.so') === [];
    }

    /**
     * A static `pam` links in the extensions the shared bundle loads from
     * conf.d, so its isolated inventory lists them too; they stay a dynamic
     * selection, as in the shared bundle.
     *
     * @param list<string> $modules
     * @return list<string>
     */
    private static function withoutStaticExtensions(array $modules): array
    {
        $static = function_exists('pam_cli_static_extensions') ? pam_cli_static_extensions() : [];
        if ($static === []) {
            return $modules;
        }
        $static = array_flip($static);
        return array_values(array_filter(
            $modules,
            static fn (string $module): bool => !isset($static[str_replace(' ', '-', strtolower($module))]),
        ));
    }

    private static function verifyLockFreshness(string $root): string
    {
        $manifestPath = Paths::join($root, 'composer.json');
        $lockPath = Paths::join($root, 'composer.lock');
        $manifestBefore = self::readDocument($manifestPath);
        $lockBytes = self::readLock($lockPath);
        $lock = self::decode($lockBytes, $lockPath);
        $recorded = self::field($lock, 'content-hash');
        if (!is_string($recorded)) {
            throw new Fail('composer.lock has no content-hash; run `pam composer update --lock`');
        }
        if (preg_match('/^[0-9a-f]{32}$/D', $recorded) !== 1) {
            throw new Fail('composer.lock content-hash must be 32 lowercase hexadecimal characters');
        }
        $environment = Process::environment();
        unset($environment['PAM_INI_ENTRIES']);
        $output = Process::capture([Paths::binary(), '-r', self::CONTENT_HASH_SCRIPT, $manifestPath], self::NEUTRAL_DIRECTORY, $environment);
        if ($output['code'] !== 0 || strlen($output['stdout']) > 64) {
            throw new Fail('Composer content-hash verification failed: ' . trim($output['stderr']));
        }
        $calculated = $output['stdout'];
        if (!mb_check_encoding($calculated, 'UTF-8')) {
            throw new Fail('calculated Composer content-hash is not UTF-8');
        }
        if (preg_match('/^[0-9a-f]{32}$/D', $calculated) !== 1) {
            throw new Fail('calculated Composer content-hash is invalid');
        }
        if (self::readDocument($manifestPath) !== $manifestBefore) {
            throw new Fail('composer.json changed while its content-hash was verified; retry');
        }
        if ($calculated !== $recorded) {
            throw new Fail("composer.lock is stale for composer.json; run `pam composer update --lock` (expected content-hash {$calculated})");
        }
        return $calculated;
    }

    /**
     * @param list<string> $compatibleModules
     * @param list<string> $baselineModules
     * @return array<string, mixed>
     */
    private static function buildReport(string $root, bool $includeDev, array $compatibleModules, array $baselineModules, string $lockContentHash): array
    {
        $manifestPath = Paths::join($root, 'composer.json');
        $lockPath = Paths::join($root, 'composer.lock');
        $manifestBytes = self::readDocument($manifestPath);
        $lockBytes = self::readLock($lockPath);
        $manifest = self::decode($manifestBytes, $manifestPath);
        $lock = self::decode($lockBytes, $lockPath);
        $requirements = [];
        $provided = [];
        self::collectPackage($manifest, 'root', self::SOURCE_ROOT_PRODUCTION, 'require', $requirements);
        self::collectProvisions($manifest, $provided);
        if ($includeDev) {
            self::collectPackage($manifest, 'root', self::SOURCE_ROOT_DEVELOPMENT, 'require-dev', $requirements);
        }
        self::collectLockedPackages($lock, 'packages', self::SOURCE_LOCKED_PRODUCTION, $requirements, $provided);
        if ($includeDev) {
            self::collectLockedPackages($lock, 'packages-dev', self::SOURCE_LOCKED_DEVELOPMENT, $requirements, $provided);
        }
        if (count($requirements) > self::MAX_REQUIREMENTS) {
            throw new Fail(sprintf('Composer extension requirements exceed %d entries', self::MAX_REQUIREMENTS));
        }
        ksort($requirements, SORT_STRING);
        foreach ($requirements as &$sources) {
            usort($sources, static function (array $a, array $b): int {
                return $a['sourceCode'] <=> $b['sourceCode']
                    ?: strcmp($a['package'], $b['package'])
                    ?: strcmp($a['constraint'], $b['constraint']);
            });
        }
        unset($sources);
        ksort($provided, SORT_STRING);

        $compatible = self::moduleMap($compatibleModules);
        $baseline = self::moduleMap($baselineModules);
        $builtin = [];
        $selected = [];
        $missing = [];
        foreach (array_keys($requirements) as $extension) {
            $extension = (string) $extension;
            if (isset($provided[$extension])) {
                continue;
            }
            if (isset($baseline[$extension])) {
                $builtin[] = $extension;
            } elseif (isset($compatible[$extension])) {
                $loader = $compatible[$extension];
                if ($loader === '' || strlen($loader) > 64 || preg_match('/^[A-Za-z0-9_-]+$/D', $loader) !== 1) {
                    throw new Fail("Composer extension {$extension} resolves to an unsafe PAM loader name");
                }
                $selected[] = $loader;
            } else {
                $missing[] = $extension;
            }
        }
        $selected = array_values(array_unique($selected));
        sort($selected, SORT_STRING);
        if (count($selected) > 64) {
            throw new Fail("derived profile exceeds PAM's 64-extension safety limit");
        }
        $arguments = [];
        foreach ($selected as $extension) {
            $arguments[] = '--php-extension';
            $arguments[] = $extension;
        }
        $ready = $missing === [];
        $state = !$ready
            ? self::STATE_MISSING_REQUIRED_EXTENSION
            : ($selected === [] ? self::STATE_NO_DYNAMIC_EXTENSIONS_REQUIRED : self::STATE_READY);
        $list = [];
        foreach ($requirements as $extension => $sources) {
            $list[] = ['extension' => (string) $extension, 'sources' => $sources];
        }
        return [
            'schemaVersion' => 1,
            'stateCode' => $state,
            'ready' => $ready,
            'includeDev' => $includeDev,
            'projectRoot' => $root,
            'manifestSha256' => hash('sha256', $manifestBytes),
            'lockSha256' => hash('sha256', $lockBytes),
            'lockContentHash' => $lockContentHash,
            'requirements' => $list,
            'providedExtensions' => array_map('strval', array_keys($provided)),
            'builtinExtensions' => $builtin,
            'selectedExtensions' => $selected,
            'missingExtensions' => $missing,
            'arguments' => $arguments,
        ];
    }

    private static function readLock(string $path): string
    {
        try {
            return self::readDocument($path);
        } catch (Fail $error) {
            throw new Fail("{$error->getMessage()}; run `pam composer update --lock` before deriving a profile");
        }
    }

    private static function readDocument(string $path): string
    {
        $stat = @lstat($path);
        if ($stat === false) {
            throw new Fail("cannot inspect {$path}: " . Fs::statError($path));
        }
        if (is_link($path) || !is_file($path)) {
            throw new Fail("{$path} must be a regular non-symlink file");
        }
        if ($stat['size'] > self::MAX_DOCUMENT_BYTES) {
            throw new Fail("{$path} exceeds 4 MiB");
        }
        $contents = @file_get_contents($path);
        if ($contents === false) {
            throw new Fail("cannot read {$path}: " . Paths::lastError());
        }
        return $contents;
    }

    /** Decodes keeping objects distinguishable from arrays (stdClass). */
    private static function decode(string $bytes, string $path): mixed
    {
        try {
            return self::assoc(json_decode($bytes, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING));
        } catch (\JsonException $error) {
            throw new Fail("invalid {$path}: {$error->getMessage()}");
        }
    }

    /** Objects become ['__object' => true] + fields so `as_object` checks stay exact. */
    private static function assoc(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $fields = [];
            foreach (get_object_vars($value) as $key => $field) {
                $fields[(string) $key] = self::assoc($field);
            }
            ksort($fields, SORT_STRING);
            return new \ArrayObject($fields);
        }
        return is_array($value) ? array_map(self::assoc(...), $value) : $value;
    }

    private static function field(mixed $value, string $key): mixed
    {
        return $value instanceof \ArrayObject && $value->offsetExists($key) ? $value[$key] : null;
    }

    private static function has(mixed $value, string $key): bool
    {
        return $value instanceof \ArrayObject && $value->offsetExists($key);
    }

    private static function collectLockedPackages(mixed $lock, string $key, int $source, array &$requirements, array &$provided): void
    {
        $packages = self::field($lock, $key);
        if (!is_array($packages)) {
            throw new Fail("composer.lock {$key} must be an array");
        }
        if (count($packages) > self::MAX_REQUIREMENTS) {
            throw new Fail(sprintf('composer.lock %s exceeds %d packages', $key, self::MAX_REQUIREMENTS));
        }
        foreach ($packages as $package) {
            $name = self::field($package, 'name');
            if (!is_string($name)) {
                throw new Fail("composer.lock {$key} package has no valid name");
            }
            if (strlen($name) > 255) {
                throw new Fail('Composer package name exceeds 255 bytes');
            }
            self::collectPackage($package, $name, $source, 'require', $requirements);
            self::collectProvisions($package, $provided);
        }
    }

    private static function collectPackage(mixed $package, string $packageName, int $source, string $key, array &$requirements): void
    {
        if (!self::has($package, $key)) {
            return;
        }
        $require = self::field($package, $key);
        if (!$require instanceof \ArrayObject) {
            throw new Fail("{$packageName} {$key} must be an object");
        }
        foreach ($require as $name => $constraint) {
            $name = (string) $name;
            $extension = self::composerExtension($name);
            if ($extension === null) {
                continue;
            }
            if (!is_string($constraint)) {
                throw new Fail("{$packageName} requirement {$name} must be a string");
            }
            if (strlen($constraint) > 255) {
                throw new Fail("{$packageName} requirement {$name} exceeds 255 bytes");
            }
            $requirements[$extension][] = ['sourceCode' => $source, 'package' => $packageName, 'constraint' => $constraint];
        }
    }

    private static function collectProvisions(mixed $package, array &$provided): void
    {
        foreach (['provide', 'replace'] as $key) {
            if (!self::has($package, $key)) {
                continue;
            }
            $values = self::field($package, $key);
            if (!$values instanceof \ArrayObject) {
                throw new Fail("Composer {$key} must be an object");
            }
            foreach (array_keys($values->getArrayCopy()) as $name) {
                $extension = self::composerExtension((string) $name);
                if ($extension !== null) {
                    $provided[$extension] = true;
                }
            }
        }
    }

    private static function composerExtension(string $name): ?string
    {
        if (!str_starts_with($name, 'ext-')) {
            return null;
        }
        $extension = substr($name, 4);
        if ($extension === '' || strlen($extension) > 64 || preg_match('/^[a-z0-9_.\-]+$/D', $extension) !== 1) {
            throw new Fail("invalid Composer extension requirement: {$name}");
        }
        return $extension;
    }

    /** @param list<string> $modules @return array<string, string> canonical name => loader */
    private static function moduleMap(array $modules): array
    {
        $map = [];
        foreach ($modules as $module) {
            if (strcasecmp($module, 'Zend OPcache') === 0) {
                $map['zend-opcache'] = 'opcache';
            } else {
                $canonical = str_replace(' ', '-', strtolower($module));
                $map[$canonical] = $canonical;
            }
        }
        return $map;
    }
}
