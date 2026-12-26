<?php

declare(strict_types=1);

namespace Pam\Cli;

/**
 * A discovered PAM project (port of src/project.rs discovery, manifest
 * validation and command registration).
 */
final class Project
{
    public const API = 1;
    public const NATIVE = 2;
    public const LARAVEL = 3;
    public const DESKTOP = 4;
    public const RAW = 5;
    public const PRODUCT = 6;

    /**
     * Packages that serve another framework's application from PAM workers.
     * A project that requires one is a PAM Runtime project without pam.json.
     * Keep in sync with Ops\Project and cli_native.c.
     */
    public const RUNTIME_BRIDGES = ['pushinbr/pam-codeigniter', 'pushinbr/pam-leaf', 'pushinbr/pam-symfony-runtime'];

    /** The documented limit of a registered command's description (extending-cli). */
    private const DESCRIPTION_MAX_CHARACTERS = 240;

    private const LABELS = [
        self::API => 'API',
        self::NATIVE => 'PAM Native',
        self::LARAVEL => 'Laravel',
        self::DESKTOP => 'PAM Desktop',
        self::RAW => 'PAM Runtime',
        self::PRODUCT => 'PAM Product',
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
        return self::LABELS[$kind];
    }

    /** The project that contains the current directory, if any. */
    public static function current(): ?self
    {
        $cwd = getcwd();
        return $cwd === false ? null : self::discover($cwd);
    }

    public static function discover(string $start): ?self
    {
        if (is_file($start)) {
            $start = dirname($start);
        }
        foreach (Paths::trustedAncestors($start) as $directory) {
            $kind = self::manifestKind($directory);
            if ($kind !== null) {
                return new self($directory, $kind);
            }
            if (is_file(Paths::join($directory, 'pam-native.json'))) {
                return new self($directory, self::NATIVE);
            }
            if (is_file(Paths::join($directory, 'artisan'))) {
                return new self($directory, self::LARAVEL);
            }
            $kind = self::composerKind($directory);
            if ($kind !== null) {
                return new self($directory, $kind);
            }
        }
        return null;
    }

    /** A PAM project, or a Rust workspace (cleaned as a raw project). */
    public static function discoverCleanable(string $path): ?self
    {
        $project = self::discover($path);
        if ($project !== null) {
            return $project;
        }
        $root = realpath($path);
        return $root !== false && is_dir($root) && is_file(Paths::join($root, 'Cargo.toml'))
            ? new self($root, self::RAW)
            : null;
    }

    /** Writes a minimal pam.json; false when one already exists. */
    public function ensureManifest(): bool
    {
        $path = Paths::join($this->root, 'pam.json');
        if (is_file($path)) {
            return false;
        }
        $name = basename($this->root);
        if ($name === '' || $name === '/' || !mb_check_encoding($name, 'UTF-8')) {
            $name = 'pam-project';
        }
        $source = Json::pretty([
            '$schema' => 'https://pamphp.com/schemas/pam.schema.json',
            'name' => $name,
            'schema' => 1,
            'type' => $this->kind,
            'version' => '0.1.0',
        ]) . "\n";
        if (@file_put_contents($path, $source) === false) {
            throw new Fail("cannot write {$path}: " . Paths::lastError());
        }
        return true;
    }

    /** Validates pam.json, composer.json and the registered commands. */
    public function validate(): void
    {
        $manifestPath = Paths::join($this->root, 'pam.json');
        if (is_file($manifestPath)) {
            $manifest = self::readJson($manifestPath);
            $schema = $manifest['schema'] ?? null;
            if (!is_int($schema) || $schema < 0) {
                throw new Fail('pam.json schema must be the integer 1');
            }
            if ($schema !== 1) {
                throw new Fail("unsupported pam.json schema {$schema}; expected 1");
            }
            $kind = $manifest['type'] ?? null;
            if (!is_int($kind) || $kind < 0) {
                throw new Fail('pam.json type must be an integer from 1 through 6');
            }
            if ($kind !== $this->kind) {
                throw new Fail(sprintf(
                    'pam.json type %d does not match the discovered %s project type %d',
                    $kind,
                    $this->label(),
                    $this->kind,
                ));
            }
            if ($this->kind === self::PRODUCT) {
                $surfaces = $manifest['workspace']['surfaceCodes'] ?? null;
                if (!is_array($surfaces)) {
                    throw new Fail('product workspace surfaceCodes must be the integer array [1, 2, 3]');
                }
                if ($surfaces !== [1, 2, 3]) {
                    throw new Fail('product workspace surfaceCodes must be the integer array [1, 2, 3]');
                }
                if (($manifest['workspace']['contractPath'] ?? null) !== 'packages/contracts') {
                    throw new Fail('product workspace contractPath must be packages/contracts');
                }
                $contracts = Paths::join($this->root, 'packages/contracts');
                if (!file_exists($contracts) && !is_link($contracts)) {
                    throw new Fail("cannot inspect product workspace contracts {$contracts}: No such file or directory (os error 2)");
                }
                if (is_link($contracts) || !is_dir($contracts)) {
                    throw new Fail('product workspace contracts must be a real project-local directory');
                }
            }
            $name = $manifest['name'] ?? null;
            if (!is_string($name) || trim($name) === '') {
                throw new Fail('pam.json name must be a non-empty string');
            }
            if (mb_strlen($name, 'UTF-8') > 80 || strpbrk($name, "\n\r\0") !== false) {
                throw new Fail('pam.json name must be safe and at most 80 characters');
            }
            if (array_key_exists('version', $manifest)) {
                $version = $manifest['version'];
                if (!is_string($version) || !self::validVersion($version)) {
                    throw new Fail('pam.json version must use MAJOR.MINOR.PATCH SemVer');
                }
                if (strlen($version) > 64) {
                    throw new Fail('pam.json version must be at most 64 bytes');
                }
            }
        }
        $composerPath = Paths::join($this->root, 'composer.json');
        if (is_file($composerPath)) {
            self::readJson($composerPath);
        }
        $this->registeredCommands();
    }

    /**
     * Commands registered by pam.json and by installed Composer packages
     * (`extra.pam.commands`), sorted by name.
     *
     * @return list<RegisteredCommand>
     */
    public function registeredCommands(): array
    {
        $commands = [];
        $manifest = Paths::join($this->root, 'pam.json');
        if (is_file($manifest) && self::trustedRegistrations($manifest)) {
            $data = self::readJson($manifest);
            if (is_array($data) && array_key_exists('commands', $data)) {
                self::collectCommands($data['commands'], $this->root, $this->root, $commands, 'pam.json');
            }
        }
        $composer = Composer::discover($this->root);
        $vendor = $composer !== null && $composer['root'] === $this->root
            ? $composer['vendor']
            : Paths::join($this->root, 'vendor');
        $installed = Paths::join($vendor, 'composer/installed.json');
        if (is_file($installed) && self::trustedRegistrations($installed)) {
            $data = self::readJson($installed);
            $packages = is_array($data) && isset($data['packages']) && is_array($data['packages'])
                ? $data['packages']
                : (is_array($data) && array_is_list($data) ? $data : null);
            foreach ($packages ?? [] as $package) {
                $declared = is_array($package) ? ($package['extra']['pam']['commands'] ?? null) : null;
                if ($declared === null) {
                    continue;
                }
                $installPath = $package['install-path'] ?? $package['install_path'] ?? '.';
                $installPath = is_string($installPath) ? $installPath : '.';
                if (!file_exists(Paths::join($vendor, 'composer/' . $installPath))) {
                    continue;
                }
                $packageRoot = self::packageCommandRoot($vendor, $installPath, $this->root);
                $packageName = is_string($package['name'] ?? null) ? $package['name'] : $installPath;
                self::collectCommands($declared, $packageRoot, $packageRoot, $commands, 'package ' . Text::debug($packageName));
            }
        }
        usort($commands, static fn (RegisteredCommand $a, RegisteredCommand $b): int => strcmp($a->name, $b->name));
        foreach ($commands as $command) {
            if (Catalog::isBuiltIn($command->name) && !Catalog::packageCanOverride($command->name)) {
                throw new Fail("PAM command registration {$command->name} shadows a built-in command");
            }
        }
        for ($i = 1, $count = count($commands); $i < $count; $i++) {
            if ($commands[$i - 1]->name === $commands[$i]->name) {
                throw new Fail("duplicate PAM command registration: {$commands[$i]->name}");
            }
        }
        return $commands;
    }

    /**
     * Whether the commands $file registers may run: not when another user
     * could have written it (Paths::untrustedBecause()), say a pam.json left
     * world-writable. stderr says why (Paths::warnOnce()).
     */
    private static function trustedRegistrations(string $file): bool
    {
        $reason = Paths::untrustedBecause($file);
        if ($reason === null) {
            return true;
        }
        Paths::warnOnce("pam: ignoring the commands {$file} registers: it {$reason} (fix the owner or permissions, or add it to PAM_TRUSTED_DIRS)\n");
        return false;
    }

    public function findCommand(string $name): ?RegisteredCommand
    {
        foreach ($this->registeredCommands() as $command) {
            if ($command->name === $name) {
                return $command;
            }
        }
        return null;
    }

    public static function validVersion(string $value): bool
    {
        $parts = explode('-', $value, 2);
        $core = explode('.', $parts[0]);
        if (count($core) !== 3) {
            return false;
        }
        foreach ($core as $part) {
            if ($part === '' || !ctype_digit($part)) {
                return false;
            }
        }
        return !isset($parts[1]) || preg_match('/^[A-Za-z0-9.\-]+$/', $parts[1]) === 1;
    }

    /** Reads and decodes a JSON file, failing with the Rust message shapes. */
    public static function readJson(string $path): mixed
    {
        $source = @file_get_contents($path);
        if ($source === false) {
            throw new Fail("cannot read {$path}: " . Paths::lastError());
        }
        try {
            return json_decode($source, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException $error) {
            throw new Fail("invalid {$path}: {$error->getMessage()}");
        }
    }

    private static function manifestKind(string $directory): ?int
    {
        $source = @file_get_contents(Paths::join($directory, 'pam.json'));
        if ($source === false) {
            return null;
        }
        $manifest = json_decode($source, true);
        $kind = is_array($manifest) ? ($manifest['type'] ?? null) : null;
        return is_int($kind) && isset(self::LABELS[$kind]) ? $kind : null;
    }

    private static function composerKind(string $directory): ?int
    {
        $source = @file_get_contents(Paths::join($directory, 'composer.json'));
        if ($source === false) {
            return null;
        }
        $manifest = json_decode($source, true);
        $require = is_array($manifest) ? ($manifest['require'] ?? null) : null;
        if (!is_array($require) || array_is_list($require) && $require !== []) {
            return null;
        }
        $names = array_map('strval', array_keys($require));
        $any = static fn (callable $test): bool => array_filter($names, $test) !== [];
        return match (true) {
            $any(static fn (string $name): bool => str_contains($name, 'pam-native')) => self::NATIVE,
            array_key_exists('laravel/framework', $require) => self::LARAVEL,
            $any(static fn (string $name): bool => $name === 'pushinbr/pam-desktop' || str_contains($name, 'pam/desktop')) => self::DESKTOP,
            // A Nimbus application without pam.json (`composer create-project pushinbr/nimbus-skeleton`).
            $any(static fn (string $name): bool => str_starts_with($name, 'pam/') || $name === 'pushinbr/nimbus') => self::API,
            $any(static fn (string $name): bool => in_array($name, self::RUNTIME_BRIDGES, true)) => self::RAW,
            default => null,
        };
    }

    private static function packageCommandRoot(string $vendor, string $installPath, string $projectRoot): string
    {
        if (str_starts_with($installPath, '/')) {
            throw new Fail(sprintf('package install path %s must be relative to the vendor directory', Text::debug($installPath)));
        }
        $packageRoot = realpath(Paths::join($vendor, 'composer/' . $installPath));
        if ($packageRoot === false) {
            throw new Fail(sprintf('cannot resolve package %s: No such file or directory (os error 2)', Text::debug($installPath)));
        }
        $project = realpath($projectRoot);
        if ($project === false) {
            throw new Fail("cannot resolve {$projectRoot}: No such file or directory (os error 2)");
        }
        $home = getenv('HOME');
        $home = is_string($home) && $home !== '' ? realpath($home) : false;
        if ($packageRoot === '/' || $home === $packageRoot || Paths::startsWith($project, $packageRoot)) {
            throw new Fail(sprintf(
                'package %s resolves to %s, which is too broad to bound its commands',
                Text::debug($installPath),
                $packageRoot,
            ));
        }
        return $packageRoot;
    }

    /**
     * @param list<RegisteredCommand> $output
     * @param string $source Where the commands come from, for errors (`pam.json`, `package "acme/x"`).
     */
    private static function collectCommands(mixed $value, string $base, string $projectRoot, array &$output, string $source): void
    {
        if (!is_array($value) || (array_is_list($value) && $value !== [])) {
            throw new Fail('PAM commands must be an object keyed by command name');
        }
        $root = realpath($projectRoot);
        if ($root === false) {
            throw new Fail("cannot resolve {$projectRoot}: No such file or directory (os error 2)");
        }
        foreach ($value as $name => $definition) {
            $name = (string) $name;
            if (!self::validCommandName($name)) {
                throw new Fail(sprintf('invalid PAM command name %s', Text::debug($name)));
            }
            $arguments = [];
            $environment = [];
            $description = 'Application command';
            if (is_string($definition)) {
                $kind = 'script';
                $target = $definition;
            } else {
                if (!is_array($definition) || (array_is_list($definition) && $definition !== [])) {
                    throw new Fail("PAM command {$name} must be a string or object");
                }
                $script = is_string($definition['script'] ?? null) ? $definition['script'] : null;
                $bin = is_string($definition['bin'] ?? null) ? $definition['bin'] : null;
                if ($script === null && $bin === null) {
                    throw new Fail("PAM command {$name} requires script or bin");
                }
                if ($script !== null && $bin !== null) {
                    throw new Fail("PAM command {$name} must declare exactly one of script or bin");
                }
                [$kind, $target] = $script !== null ? ['script', $script] : ['bin', $bin];
                if (is_string($definition['description'] ?? null)) {
                    $description = self::commandDescription($name, $definition['description'], $source);
                }
                $arguments = self::commandArguments($name, $definition['arguments'] ?? null, array_key_exists('arguments', $definition));
                $environment = self::commandEnvironment($name, $definition['environment'] ?? null, array_key_exists('environment', $definition));
            }
            $resolved = realpath(str_starts_with($target, '/') ? $target : Paths::join($base, $target));
            if ($resolved === false) {
                throw new Fail("cannot resolve target for PAM command {$name}: No such file or directory (os error 2)");
            }
            if (!Paths::startsWith($resolved, $root) || !is_file($resolved)) {
                throw new Fail("PAM command {$name} target escapes the project");
            }
            $output[] = new RegisteredCommand($name, $description, $resolved, $kind === 'script', $arguments, $environment);
        }
    }

    /** @return list<string> */
    private static function commandArguments(string $name, mixed $value, bool $present): array
    {
        if (!$present) {
            return [];
        }
        if (!is_array($value) || !array_is_list($value) || count($value) > 32) {
            throw new Fail("PAM command {$name} arguments must be an array of at most 32 strings");
        }
        foreach ($value as $argument) {
            if (!is_string($argument) || strlen($argument) > 4096 || strpbrk($argument, "\0\n\r") !== false) {
                throw new Fail("PAM command {$name} contains an invalid argument");
            }
        }
        return $value;
    }

    /** @return array<string, string> */
    private static function commandEnvironment(string $name, mixed $value, bool $present): array
    {
        if (!$present) {
            return [];
        }
        if (!is_array($value) || (array_is_list($value) && $value !== []) || count($value) > 32) {
            throw new Fail("PAM command {$name} environment must be an object of at most 32 strings");
        }
        $environment = [];
        foreach ($value as $key => $entry) {
            $key = (string) $key;
            $validKey = $key !== '' && strlen($key) <= 128 && preg_match('/^[A-Z0-9_]+$/', $key) === 1;
            $validValue = is_string($entry) && strlen($entry) <= 4096 && strpbrk($entry, "\0\n\r") === false;
            if (!$validKey || !$validValue) {
                throw new Fail("PAM command {$name} contains an invalid environment entry");
            }
            $environment[$key] = $entry;
        }
        ksort($environment, SORT_STRING);
        return $environment;
    }

    /**
     * A description is printed to the developer's terminal by `pam commands`: at most 240
     * characters of valid UTF-8, with no control character (C0, DEL, C1), so a package cannot
     * clear the screen, retitle the window or forge output (CWE-150).
     */
    private static function commandDescription(string $name, string $description, string $source): string
    {
        if (preg_match('//u', $description) !== 1) {
            throw new Fail("PAM command {$name} of {$source} has a description that is not valid UTF-8");
        }
        if (preg_match('/[\x{0}-\x{1F}\x{7F}-\x{9F}]/u', $description) === 1) {
            throw new Fail("PAM command {$name} of {$source} has a description with control characters");
        }
        if (preg_match_all('/./su', $description) > self::DESCRIPTION_MAX_CHARACTERS) {
            throw new Fail(sprintf('PAM command %s of %s has a description longer than %d characters', $name, $source, self::DESCRIPTION_MAX_CHARACTERS));
        }
        return $description;
    }

    private static function validCommandName(string $name): bool
    {
        return $name !== '' && strlen($name) <= 96 && preg_match('/^[a-z0-9:_-]+$/', $name) === 1;
    }
}
