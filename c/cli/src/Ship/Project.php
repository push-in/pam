<?php

declare(strict_types=1);

namespace Pam\Cli\Ship;

/**
 * Project discovery and package-registered commands (port of the parts of
 * src/project.rs and src/main.rs `run_registered_command` the ship commands
 * need).
 */
final class Project
{
    public const API = 1;
    public const NATIVE = 2;
    public const LARAVEL = 3;
    public const DESKTOP = 4;
    public const RAW = 5;
    public const PRODUCT = 6;

    /** Built-in command names (src/catalog.rs COMMANDS). */
    private const BUILT_INS = [
        'new', 'init', 'info', 'doctor', 'support', 'clean', 'dev', 'run', 'logs', 'daemon', 'scale', 'save',
        'resurrect', 'startup', 'monit', 'monit:history', 'dashboard', 'dashboard:start', 'dashboard:status',
        'dashboard:stop', 'apply', 'plan', 'config:check', 'deploy', 'deploy:history', 'deploy:remote', 'rollback',
        'traffic:start', 'traffic:set', 'traffic:promote', 'traffic:abort', 'traffic:status', 'traffic:evaluate',
        'traffic:stop', 'commands', 'packages', 'add', 'remove', 'outdated', 'composer', 'extensions', 'format',
        'lint', 'test', 'views:check', 'benchmark', 'profile', 'build', 'package', 'release', 'release:verify',
        'distribution:verify', 'distribution:sign', 'distribution:desktop-report', 'start', 'up', 'ps', 'status',
        'describe', 'reload', 'restart', 'stop', 'delete', 'exec', 'inspect', 'routes', 'diagnostics', 'timeline',
        'top', 'cache:purge', 'catalog', 'completion', 'editor:install', 'self-update', 'docs:generate',
    ];

    /** Built-ins a package may replace (src/catalog.rs package_can_override). */
    private const OVERRIDABLE = [
        'artisan', 'benchmark', 'build', 'console', 'desktop', 'diagnostics', 'devices', 'devtools', 'dev', 'doctor',
        'format', 'lint', 'logs', 'make:command', 'make:component', 'make:controller', 'make:migration',
        'make:model', 'make:native-view', 'make:request', 'make:resource', 'make:screen', 'make:test', 'make:view',
        'package', 'profile', 'release', 'run', 'sign', 'test',
    ];

    public function __construct(public readonly string $root, public readonly int $kind)
    {
    }

    public function label(): string
    {
        return self::kindLabel($this->kind);
    }

    public static function kindLabel(int $kind): string
    {
        return match ($kind) {
            self::API => 'API',
            self::NATIVE => 'PAM Native',
            self::LARAVEL => 'Laravel',
            self::DESKTOP => 'PAM Desktop',
            self::RAW => 'PAM Runtime',
            default => 'PAM Product',
        };
    }

    /** The project of the current directory (Rust `current_project`). */
    public static function current(): ?self
    {
        $directory = getcwd();
        return $directory === false ? null : self::discover($directory);
    }

    public static function discover(string $start): ?self
    {
        if (is_file($start)) {
            $start = dirname($start);
        }
        $directory = $start;
        while (true) {
            $kind = self::manifestKind($directory);
            if ($kind !== null) {
                return new self($directory, $kind);
            }
            if (is_file(Runtime::join($directory, 'pam-native.json'))) {
                return new self($directory, self::NATIVE);
            }
            if (is_file(Runtime::join($directory, 'artisan'))) {
                return new self($directory, self::LARAVEL);
            }
            $kind = self::composerKind($directory);
            if ($kind !== null) {
                return new self($directory, $kind);
            }
            $parent = self::parent($directory);
            if ($parent === null) {
                return null;
            }
            $directory = $parent;
        }
    }

    /** Rust `Path::parent` for ancestor walks (`a/b` -> `a`, `a` -> ``, `/` -> null). */
    private static function parent(string $path): ?string
    {
        if ($path === '' || $path === '/') {
            return null;
        }
        $trimmed = rtrim($path, '/');
        $slash = strrpos($trimmed, '/');
        if ($slash === false) {
            return '';
        }
        return $slash === 0 ? '/' : substr($trimmed, 0, $slash);
    }

    private static function manifestKind(string $directory): ?int
    {
        $source = @file_get_contents(Runtime::join($directory, 'pam.json'));
        if ($source === false) {
            return null;
        }
        try {
            $manifest = Json::decode($source);
        } catch (\JsonException) {
            return null;
        }
        if (!$manifest instanceof \stdClass || !isset($manifest->type) || !is_int($manifest->type)) {
            return null;
        }
        return $manifest->type >= 1 && $manifest->type <= 6 ? $manifest->type : null;
    }

    private static function composerKind(string $directory): ?int
    {
        $source = @file_get_contents(Runtime::join($directory, 'composer.json'));
        if ($source === false) {
            return null;
        }
        try {
            $manifest = Json::decode($source);
        } catch (\JsonException) {
            return null;
        }
        if (!$manifest instanceof \stdClass || !isset($manifest->require) || !$manifest->require instanceof \stdClass) {
            return null;
        }
        $names = array_map('strval', array_keys(get_object_vars($manifest->require)));
        $any = static fn (callable $test): bool => array_filter($names, $test) !== [];
        if ($any(static fn (string $name): bool => str_contains($name, 'pam-native'))) {
            return self::NATIVE;
        }
        if (in_array('laravel/framework', $names, true)) {
            return self::LARAVEL;
        }
        if ($any(static fn (string $name): bool => $name === 'pushinbr/pam-desktop' || str_contains($name, 'pam/desktop'))) {
            return self::DESKTOP;
        }
        if ($any(static fn (string $name): bool => str_starts_with($name, 'pam/'))) {
            return self::API;
        }
        return null;
    }

    /** The registered command with this name, or null. */
    public function command(string $name): ?RegisteredCommand
    {
        foreach ($this->registeredCommands() as $command) {
            if ($command->name === $name) {
                return $command;
            }
        }
        return null;
    }

    /** @return list<RegisteredCommand> sorted by name */
    public function registeredCommands(): array
    {
        $commands = [];
        $manifest = Runtime::join($this->root, 'pam.json');
        if (is_file($manifest)) {
            $source = @file_get_contents($manifest);
            if ($source === false) {
                throw Runtime::fail("cannot read {$manifest}: " . Runtime::osError($manifest));
            }
            $document = self::decodeOrFail($source, $manifest);
            if ($document instanceof \stdClass && property_exists($document, 'commands')) {
                self::collect($document->commands, $this->root, $this->root, $commands);
            }
        }
        $vendor = $this->vendorDirectory();
        $installed = $vendor . '/composer/installed.json';
        if (is_file($installed)) {
            $source = @file_get_contents($installed);
            if ($source === false) {
                throw Runtime::fail("cannot read {$installed}: " . Runtime::osError($installed));
            }
            $data = self::decodeOrFail($source, $installed);
            $packages = $data instanceof \stdClass && isset($data->packages) && is_array($data->packages)
                ? $data->packages
                : (is_array($data) ? $data : null);
            foreach ($packages ?? [] as $package) {
                if (!$package instanceof \stdClass) {
                    continue;
                }
                $extra = $package->extra->pam->commands ?? null;
                if ($extra === null) {
                    continue;
                }
                $installPath = $package->{'install-path'} ?? $package->install_path ?? '.';
                if (!is_string($installPath)) {
                    $installPath = '.';
                }
                if (!file_exists($vendor . '/composer/' . $installPath)) {
                    continue;
                }
                $packageRoot = $this->packageRoot($vendor, $installPath);
                self::collect($extra, $packageRoot, $packageRoot, $commands);
            }
        }
        usort($commands, static fn (RegisteredCommand $a, RegisteredCommand $b): int => strcmp($a->name, $b->name));
        foreach ($commands as $command) {
            if (in_array($command->name, self::BUILT_INS, true) && !in_array($command->name, self::OVERRIDABLE, true)) {
                throw Runtime::fail("PAM command registration {$command->name} shadows a built-in command");
            }
        }
        for ($index = 1; $index < count($commands); $index++) {
            if ($commands[$index - 1]->name === $commands[$index]->name) {
                throw Runtime::fail("duplicate PAM command registration: {$commands[$index]->name}");
            }
        }
        return $commands;
    }

    private static function decodeOrFail(string $source, string $path): mixed
    {
        try {
            return Json::decode($source);
        } catch (\JsonException $error) {
            throw Runtime::fail("invalid {$path}: " . $error->getMessage());
        }
    }

    /** composer::discover constrained to this root (else `<root>/vendor`). */
    private function vendorDirectory(): string
    {
        $composer = Composer::discover($this->root);
        if ($composer !== null && $composer['root'] === $this->root) {
            return $composer['vendor'];
        }
        return Runtime::join($this->root, 'vendor');
    }

    private function packageRoot(string $vendor, string $installPath): string
    {
        if ($installPath !== '' && $installPath[0] === '/') {
            throw Runtime::fail(sprintf('package install path %s must be relative to the vendor directory', self::debug($installPath)));
        }
        $packageRoot = Files::canonical($vendor . '/composer/' . $installPath);
        if ($packageRoot === null) {
            throw Runtime::fail(sprintf('cannot resolve package %s: No such file or directory (os error 2)', self::debug($installPath)));
        }
        $projectRoot = Files::canonical($this->root);
        if ($projectRoot === null) {
            throw Runtime::fail("cannot resolve {$this->root}: No such file or directory (os error 2)");
        }
        $home = getenv('HOME');
        $home = is_string($home) ? Files::canonical($home) : null;
        if ($packageRoot === '/' || $home === $packageRoot || Files::within($projectRoot, $packageRoot)) {
            throw Runtime::fail(sprintf(
                'package %s resolves to %s, which is too broad to bound its commands',
                self::debug($installPath),
                $packageRoot,
            ));
        }
        return $packageRoot;
    }

    /** @param list<RegisteredCommand> $output */
    private static function collect(mixed $value, string $base, string $projectRoot, array &$output): void
    {
        if (!$value instanceof \stdClass) {
            throw Runtime::fail('PAM commands must be an object keyed by command name');
        }
        $root = Files::canonical($projectRoot);
        if ($root === null) {
            throw Runtime::fail("cannot resolve {$projectRoot}: No such file or directory (os error 2)");
        }
        $entries = get_object_vars($value);
        ksort($entries, SORT_STRING);
        foreach ($entries as $name => $definition) {
            $name = (string) $name;
            if (preg_match('/^[a-z0-9:_-]{1,96}$/', $name) !== 1) {
                throw Runtime::fail('invalid PAM command name ' . self::debug($name));
            }
            $arguments = [];
            $environment = [];
            $description = 'Application command';
            if (is_string($definition)) {
                $kind = 'script';
                $target = $definition;
            } elseif ($definition instanceof \stdClass) {
                $script = isset($definition->script) && is_string($definition->script) ? $definition->script : null;
                $executable = isset($definition->bin) && is_string($definition->bin) ? $definition->bin : null;
                if ($script !== null && $executable !== null) {
                    throw Runtime::fail("PAM command {$name} must declare exactly one of script or bin");
                }
                if ($script === null && $executable === null) {
                    throw Runtime::fail("PAM command {$name} requires script or bin");
                }
                $kind = $script !== null ? 'script' : 'bin';
                $target = $script ?? $executable;
                if (isset($definition->description) && is_string($definition->description)) {
                    $description = $definition->description;
                }
                $arguments = self::arguments($name, $definition->arguments ?? null, property_exists($definition, 'arguments'));
                $environment = self::environment($name, $definition->environment ?? null, property_exists($definition, 'environment'));
            } else {
                throw Runtime::fail("PAM command {$name} must be a string or object");
            }
            $resolved = Files::canonical(Runtime::join($base, $target));
            if ($resolved === null) {
                throw Runtime::fail("cannot resolve target for PAM command {$name}: No such file or directory (os error 2)");
            }
            if (!Files::within($resolved, $root) || !is_file($resolved)) {
                throw Runtime::fail("PAM command {$name} target escapes the project");
            }
            $output[] = new RegisteredCommand($name, $description, $kind === 'script', $resolved, $arguments, $environment);
        }
    }

    /** @return list<string> */
    private static function arguments(string $name, mixed $value, bool $present): array
    {
        if (!$present) {
            return [];
        }
        if (!is_array($value) || count($value) > 32) {
            throw Runtime::fail("PAM command {$name} arguments must be an array of at most 32 strings");
        }
        foreach ($value as $argument) {
            if (!is_string($argument) || strlen($argument) > 4096 || strpbrk($argument, "\0\n\r") !== false) {
                throw Runtime::fail("PAM command {$name} contains an invalid argument");
            }
        }
        return array_values($value);
    }

    /** @return array<string, string> */
    private static function environment(string $name, mixed $value, bool $present): array
    {
        if (!$present) {
            return [];
        }
        if (!$value instanceof \stdClass || count(get_object_vars($value)) > 32) {
            throw Runtime::fail("PAM command {$name} environment must be an object of at most 32 strings");
        }
        $environment = [];
        foreach (get_object_vars($value) as $key => $item) {
            $key = (string) $key;
            if (preg_match('/^[A-Z0-9_]{1,128}$/', $key) !== 1
                || !is_string($item) || strlen($item) > 4096 || strpbrk($item, "\0\n\r") !== false) {
                throw Runtime::fail("PAM command {$name} contains an invalid environment entry");
            }
            $environment[$key] = $item;
        }
        ksort($environment, SORT_STRING);
        return $environment;
    }

    /** Rust `{:?}` of a string. */
    public static function debug(string $value): string
    {
        return '"' . addcslashes($value, "\"\\\n\r\t\0") . '"';
    }

    /**
     * Runs a registered command (Rust `run_registered_command`).
     *
     * @param list<string> $arguments
     */
    public function run(RegisteredCommand $command, array $arguments): int
    {
        $arguments = [...$command->arguments, ...$arguments];
        $pam = Runtime::executable();
        $pam = Files::canonical($pam) ?? $pam;
        if ($command->script) {
            // Rust runs the script inside the same process; here it runs in a
            // fresh `pam` process with the same environment.
            return Runtime::passthru(
                [$pam, $command->target, ...$arguments],
                null,
                ['PAM_BINARY' => $pam, ...$command->environment],
            );
        }
        $environment = [
            'PAM_BINARY' => $pam,
            'PAM_PACKAGE_COMMAND' => '1',
            // Package executables (Gradle, curl, git, platform SDKs) resolve
            // against the host toolchain, never PAM's private libraries/ini.
            'LD_LIBRARY_PATH' => false,
            'DYLD_LIBRARY_PATH' => false,
            'PHPRC' => false,
            'PHP_INI_SCAN_DIR' => '',
        ];
        if (getenv('PAM_NATIVE_HOME') === false) {
            $sdk = $this->root . '/vendor/pushinbr/pam-native';
            $pamHome = getenv('PAM_HOME');
            if ($this->kind === self::NATIVE && is_file($sdk . '/android/settings.gradle.kts')) {
                $environment['PAM_NATIVE_HOME'] = $sdk;
            } elseif (is_string($pamHome) && is_dir($pamHome . '/native')) {
                $environment['PAM_NATIVE_HOME'] = $pamHome . '/native';
            }
        }
        foreach ($command->environment as $key => $value) {
            $environment[$key] = $value;
        }
        $process = Runtime::open([$command->target, ...$arguments], [STDIN, STDOUT, STDERR], $pipes, $this->root, $environment);
        if (!is_resource($process)) {
            throw Runtime::fail("cannot execute package command {$command->name}: " . Runtime::osError($command->target));
        }
        $status = proc_close($process);
        Runtime::resync();
        return $status < 0 ? 70 : $status;
    }
}
