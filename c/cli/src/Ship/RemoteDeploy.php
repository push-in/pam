<?php

declare(strict_types=1);

namespace Pam\Cli\Ship;

use Pam\Cli\Io;
use Pam\Cli\Project;
use Pam\Cli\Text;

/**
 * `pam deploy:remote HOST` (port of src/remote_deploy.rs): ships the project
 * with the system `ssh` and `rsync`, installs production dependencies, runs
 * `bin/migrate` and activates the release through the readiness-gated
 * `pam deploy` of a per-application `pamd`.
 *
 * Server layout (ROOT is deploy.path, relative to the remote home):
 *   ROOT/releases/<UTC timestamp>/, ROOT/shared/.env, ROOT/shared/storage/,
 *   ROOT/state/ (PAM_MANAGER_STATE_DIR), ROOT/current -> releases/<id>.
 * `--init` also installs ~/.config/systemd/user/pam-<name>.service.
 */
final class RemoteDeploy
{
    private const DEFAULT_KEEP = 5;

    public function __construct(
        public readonly string $host,
        public readonly string $path,
        public readonly string $name,
        public readonly ?int $workers,
        public readonly ?string $healthCheckUrl,
        public readonly int $keep,
        public readonly string $pam,
        public readonly bool $init,
        public readonly bool $dryRun,
    ) {
    }

    /** @param list<string> $arguments */
    public static function run(array $arguments, Io $io): int
    {
        $current = getcwd();
        if ($current === false) {
            throw Runtime::fail('cannot resolve the current directory');
        }
        $root = Project::discover($current)?->root ?? $current;
        $manifest = null;
        $source = @file_get_contents($root . '/pam.json');
        if ($source !== false) {
            try {
                $manifest = Json::decode($source);
            } catch (\JsonException) {
                $manifest = null;
            }
        }
        $fallbackName = $manifest instanceof \stdClass && isset($manifest->name) && is_string($manifest->name)
            ? $manifest->name
            : (basename($root) !== '' ? basename($root) : 'pam-app');
        $config = $manifest instanceof \stdClass ? ($manifest->deploy ?? null) : null;
        $deploy = self::parse($arguments, $config, $fallbackName);
        if (!is_file($root . '/composer.json')) {
            throw Runtime::fail("{$root} has no composer.json; deploy:remote ships Composer applications");
        }
        $release = self::releaseId(time());

        $steps = [];
        if ($deploy->init) {
            if ($deploy->dryRun) {
                // Resolved on the server by the real run.
                $absolute = static fn (string $value, string $placeholder): string
                    => str_starts_with($value, '/') ? $value : "{$placeholder}/{$value}";
                $remoteRoot = $absolute($deploy->path, '/home/REMOTE_USER');
                $pam = $absolute($deploy->pam, '/usr/local/bin');
            } else {
                [$remoteRoot, $pam] = self::probe($deploy);
            }
            $unit = self::systemdUnit($deploy->name, $remoteRoot, $pam);
            [$environment, $forced] = self::productionEnvironment($root);
            $steps[] = self::ssh($deploy->host, self::initScript($deploy, $unit, $environment, $forced));
        }
        $steps[] = self::ssh($deploy->host, self::prepareScript($deploy, $release));
        $steps[] = self::rsync($deploy, $root, $release);
        $steps[] = self::ssh($deploy->host, self::releaseScript($deploy, $release));

        foreach ($steps as $step) {
            if ($deploy->dryRun) {
                $io->out(self::display($step) . "\n");
                continue;
            }
            $program = self::which($step[0]) ?? throw Runtime::fail("cannot run {$step[0]}: No such file or directory (os error 2)");
            fflush(STDOUT);
            $process = @proc_open([$program, ...array_slice($step, 1)], [STDIN, STDOUT, STDERR], $pipes, $root);
            if (!is_resource($process)) {
                throw Runtime::fail("cannot run {$step[0]}: " . Runtime::osError($program));
            }
            $status = proc_close($process);
            Runtime::resync();
            if ($status !== 0) {
                throw Runtime::fail("{$step[0]} failed with exit status: {$status}; the active release was not changed");
            }
        }
        if (!$deploy->dryRun) {
            $io->out("Deployed {$deploy->name} release {$release} to {$deploy->host}:{$deploy->path}\n");
        }
        return 0;
    }

    /** Options win over the `deploy` object of pam.json. @param list<string> $arguments */
    public static function parse(array $arguments, mixed $config, string $fallbackName): self
    {
        $config = $config instanceof \stdClass ? $config : null;
        $text = static fn (string $key): ?string => isset($config->{$key}) && is_string($config->{$key}) ? $config->{$key} : null;
        $unsigned = static fn (string $key): ?int => isset($config->{$key}) && is_int($config->{$key}) && $config->{$key} >= 0
            ? $config->{$key}
            : null;
        $host = null;
        $path = $text('path');
        $name = $text('name');
        $workers = $unsigned('workers');
        if ($workers !== null && $workers > 65535) {
            throw Runtime::fail('deploy.workers is too large');
        }
        $healthCheckUrl = $text('healthCheckUrl');
        $keep = $unsigned('keep') ?? self::DEFAULT_KEEP;
        $pam = $text('pam') ?? 'pam';
        $init = false;
        $dryRun = false;
        $value = static function (int &$index, string $option) use ($arguments): string {
            $index++;
            return $arguments[$index] ?? throw Runtime::fail("{$option} requires a value");
        };
        for ($index = 0; $index < count($arguments); $index++) {
            $argument = $arguments[$index];
            if (!mb_check_encoding($argument, 'UTF-8')) {
                throw Runtime::fail('deploy:remote arguments must be UTF-8');
            }
            switch ($argument) {
                case '--path':
                    $path = $value($index, '--path');
                    break;
                case '--name':
                    $name = $value($index, '--name');
                    break;
                case '--workers':
                    $raw = $value($index, '--workers');
                    if (preg_match('/^\+?[0-9]+$/D', $raw) !== 1 || (int) ltrim($raw, '+') > 65535 || strlen(ltrim($raw, '+0')) > 5) {
                        throw Runtime::fail('--workers requires a number from 1 to 65535');
                    }
                    $workers = (int) ltrim($raw, '+');
                    break;
                case '--health-check-url':
                    $healthCheckUrl = $value($index, '--health-check-url');
                    break;
                case '--keep':
                    $raw = $value($index, '--keep');
                    if (preg_match('/^\+?[0-9]+$/D', $raw) !== 1 || strlen(ltrim($raw, '+0')) > 19) {
                        throw Runtime::fail('--keep requires a number');
                    }
                    $keep = (int) ltrim($raw, '+');
                    break;
                case '--pam':
                    $pam = $value($index, '--pam');
                    break;
                case '--init':
                    $init = true;
                    break;
                case '--dry-run':
                    $dryRun = true;
                    break;
                default:
                    if (str_starts_with($argument, '-')) {
                        throw Runtime::fail("unknown deploy:remote option: {$argument}");
                    }
                    if ($host !== null) {
                        throw Runtime::fail('deploy:remote accepts one host');
                    }
                    $host = $argument;
            }
        }
        $host ??= $text('host') ?? throw Runtime::fail('deploy:remote requires a host (user@server) or deploy.host in pam.json');
        $name ??= $fallbackName;
        $path ??= "pam-apps/{$name}";
        self::validateHost($host);
        self::validateName($name);
        self::validatePath($path, 'deploy path');
        self::validatePath($pam, 'remote pam executable');
        if ($workers === 0) {
            throw Runtime::fail('--workers must be positive');
        }
        if ($keep < 1 || $keep > 100) {
            throw Runtime::fail('--keep must be between 1 and 100');
        }
        if ($healthCheckUrl !== null && (!str_starts_with($healthCheckUrl, 'http://') || preg_match('/\s/u', $healthCheckUrl) === 1)) {
            throw Runtime::fail('--health-check-url must be an http:// URL of the application');
        }
        return new self($host, $path, $name, $workers, $healthCheckUrl, $keep, $pam, $init, $dryRun);
    }

    /** `YYYYMMDDHHMMSS` in UTC; releases sort by name. */
    public static function releaseId(int $timestamp): string
    {
        return gmdate('YmdHis', $timestamp);
    }

    public static function prepareScript(self $deploy, string $release): string
    {
        $path = self::shellQuote($deploy->path);
        return "set -eu\nmkdir -p -- {$path}/releases/{$release} {$path}/shared/storage {$path}/state\n";
    }

    /** @return list<string> */
    public static function rsync(self $deploy, string $source, string $release): array
    {
        if (!str_ends_with($source, '/')) {
            $source .= '/';
        }
        $command = ['rsync', '-az', '--delete'];
        foreach (['/vendor/', '/.git/', 'node_modules/', '/.pam/', '/.env', '/storage/'] as $excluded) {
            $command[] = "--exclude={$excluded}";
        }
        // Unchanged files are hard links to the active release instead of new copies.
        $command[] = '--link-dest=../../current/';
        $command[] = $source;
        $command[] = "{$deploy->host}:{$deploy->path}/releases/{$release}/";
        return $command;
    }

    public static function releaseScript(self $deploy, string $release): string
    {
        $pam = self::shellQuote($deploy->pam);
        $name = self::shellQuote($deploy->name);
        $path = self::shellQuote($deploy->path);
        $up = "\"\$PAM\" up --name {$name}";
        if ($deploy->workers !== null) {
            $up .= " --workers {$deploy->workers}";
        }
        if ($deploy->healthCheckUrl !== null) {
            $up .= ' --health-check-url ' . self::shellQuote($deploy->healthCheckUrl);
        }
        $firstPruned = $deploy->keep + 1;
        return <<<SCRIPT
            set -eu
            PAM={$pam}
            ROOT=\$(cd -- {$path} && pwd -P)
            RELEASE="\$ROOT/releases/{$release}"
            cd -- "\$RELEASE"
            ln -sfn "\$ROOT/shared/storage" storage
            ENV_FILE=""
            if [ -f "\$ROOT/shared/.env" ]; then
                ln -sfn "\$ROOT/shared/.env" .env
                ENV_FILE="\$ROOT/shared/.env"
            fi
            export PAM_ENV=production
            "\$PAM" composer install --no-dev --optimize-autoloader --no-interaction --no-progress
            if [ -f bin/migrate ]; then
                "\$PAM" exec bin/migrate
            fi
            export PAM_MANAGER_STATE_DIR="\$ROOT/state"
            export PAM_MANAGER_RUNTIME_DIR="\$ROOT/state/run"
            if "\$PAM" describe {$name} >/dev/null 2>&1; then
                "\$PAM" deploy {$name} "\$RELEASE"
            elif [ -n "\$ENV_FILE" ]; then
                {$up} --env-file "\$ENV_FILE" index.php
            else
                {$up} index.php
            fi
            "\$PAM" save >/dev/null
            ln -sfn "releases/{$release}" "\$ROOT/current.next"
            mv -T "\$ROOT/current.next" "\$ROOT/current"
            cd -- "\$ROOT/releases"
            ls -1 | sort -r | tail -n +{$firstPruned} | while read -r old; do
                [ "\$old" = "{$release}" ] || rm -rf -- "\$old"
            done

            SCRIPT;
    }

    /** @param list<string> $forced what productionEnvironmentFrom() set, listed when the file is created */
    public static function initScript(self $deploy, string $unit, string $environment, array $forced = []): string
    {
        $service = "pam-{$deploy->name}.service";
        $path = self::shellQuote($deploy->path);
        $created = $forced === [] ? '' : ' with ' . implode(', ', $forced);
        $write = in_array('APP_KEY=' . self::GENERATED_KEY, self::lines($environment), true)
            ? self::writeWithGeneratedKey("{$path}/shared/.env", $environment)
            : "    cat > {$path}/shared/.env <<'PAM_ENV_FILE'\n{$environment}PAM_ENV_FILE\n";
        return <<<SCRIPT
            set -eu
            mkdir -p -- {$path}/releases {$path}/shared/storage {$path}/state
            if [ ! -f {$path}/shared/.env ]; then
                umask 077
            {$write}    echo "Created {$path}/shared/.env{$created}; review it before the first request."
            fi
            mkdir -p "\$HOME/.config/systemd/user"
            cat > "\$HOME/.config/systemd/user/{$service}" <<'PAM_UNIT'
            {$unit}PAM_UNIT
            systemctl --user daemon-reload
            systemctl --user enable --now {$service}
            loginctl enable-linger "\$(id -un)" 2>/dev/null || echo "Run 'sudo loginctl enable-linger \$(id -un)' so {$service} starts at boot without a login."

            SCRIPT;
    }

    public static function systemdUnit(string $name, string $root, string $pam): string
    {
        self::validateName($name);
        foreach ([[$root, 'remote deploy path'], [$pam, 'remote pam executable']] as [$value, $label]) {
            if (!str_starts_with($value, '/')) {
                throw Runtime::fail("{$label} must resolve to an absolute path");
            }
            self::validatePath($value, $label);
        }
        return "[Unit]\nDescription=PAM application {$name}\nAfter=network-online.target\nWants=network-online.target\n\n"
            . "[Service]\nType=simple\nWorkingDirectory={$root}\nEnvironment=PAM_ENV=production\n"
            . "Environment=PAM_MANAGER_STATE_DIR={$root}/state\nEnvironment=PAM_MANAGER_RUNTIME_DIR={$root}/state/run\n"
            . "ExecStart={$pam} __pamd\nExecStop={$pam} daemon stop\nRestart=on-failure\nRestartSec=1\n"
            . "NoNewPrivileges=true\nPrivateTmp=true\n\n[Install]\nWantedBy=default.target\n";
    }

    /**
     * The value initScript() replaces with a key the server generates: the key
     * never exists on this machine, and no command line on either side
     * carries it. `--dry-run` shows the script as it runs.
     */
    private const GENERATED_KEY = '<generated>';

    /**
     * The `.env` lines, with `APP_KEY=<generated>` replaced by a new key made
     * from 32 bytes of the server's /dev/urandom, written to a temporary file
     * that the umask keeps at 0600 and then moved into place. Only bash
     * builtins (read, test, printf) handle the key; head and base64 make it
     * and hand it over a pipe.
     */
    private static function writeWithGeneratedKey(string $file, string $environment): string
    {
        $marker = self::shellQuote('APP_KEY=' . self::GENERATED_KEY);
        return <<<SCRIPT
                key=\$(head -c 32 /dev/urandom | base64)
                if [ "\${#key}" -ne 44 ]; then echo "cannot generate APP_KEY from /dev/urandom" >&2; exit 1; fi
                rm -f -- {$file}.pam-new
                while IFS= read -r line; do
                    if [ "\$line" = {$marker} ]; then
                        builtin printf '%s\\n' "APP_KEY=base64:\$key"
                    else
                        builtin printf '%s\\n' "\$line"
                    fi
                done > {$file}.pam-new <<'PAM_ENV_FILE'
            {$environment}PAM_ENV_FILE
                unset key
                mv -f -- {$file}.pam-new {$file}

            SCRIPT;
    }

    /**
     * `.env.example` with production values (see productionEnvironmentFrom());
     * the server generates APP_KEY (see initScript()).
     *
     * @return array{0: string, 1: list<string>}
     */
    private static function productionEnvironment(string $root): array
    {
        $example = @file_get_contents($root . '/.env.example');
        return self::productionEnvironmentFrom(
            $example === false ? '' : $example,
            static fn (): string => self::GENERATED_KEY,
        );
    }

    /**
     * The production `.env` written by `--init`: `.env.example` with a fresh
     * APP_KEY, APP_ENV=production and APP_DEBUG=false (added when a variable
     * is named `APP_*`), LOG_LEVEL=info instead of debug, secure session
     * cookies and PAM_ENV=production; every other line is kept. Also returns
     * what was forced, without the key itself, for the message on the server.
     *
     * @return array{0: string, 1: list<string>}
     */
    public static function productionEnvironmentFrom(string $example, callable $key): array
    {
        $forced = ['APP_ENV' => 'production', 'APP_DEBUG' => 'false', 'SESSION_SECURE_COOKIE' => 'true'];
        $lines = self::lines($example);
        // A Laravel or Nimbus application: some variable is named APP_*.
        $application = array_filter($lines, static fn (string $line): bool => preg_match('/^APP_[A-Z0-9_]*=/', $line) === 1) !== [];
        $environment = '';
        $seen = [];
        $set = [];
        foreach ($lines as $line) {
            $name = strstr($line, '=', true);
            if ($name === 'APP_KEY') {
                $seen[$name] = true;
                $environment .= 'APP_KEY=' . $key() . "\n";
            } elseif ($name !== false && isset($forced[$name])) {
                $seen[$name] = true;
                $environment .= "{$name}={$forced[$name]}\n";
                $set[$name] = true;
            } elseif ($line === 'LOG_LEVEL=debug') {
                $environment .= "LOG_LEVEL=info\n";
                $set['LOG_LEVEL'] = true;
            } elseif ($name !== 'PAM_ENV') {
                $environment .= $line . "\n";
            }
        }
        if ($application && !isset($seen['APP_KEY'])) {
            $seen['APP_KEY'] = true;
            $environment .= 'APP_KEY=' . $key() . "\n";
        }
        foreach ($forced as $name => $value) {
            if (!isset($seen[$name]) && ($application || $name === 'SESSION_SECURE_COOKIE')) {
                $environment .= "{$name}={$value}\n";
                $set[$name] = true;
            }
        }
        $environment .= "PAM_ENV=production\n";
        if (in_array('PAM_ENV_FILE', self::lines($environment), true)) {
            throw Runtime::fail('.env.example cannot contain the line PAM_ENV_FILE');
        }
        $summary = [];
        foreach (['APP_ENV' => 'production', 'APP_DEBUG' => 'false', 'LOG_LEVEL' => 'info', 'SESSION_SECURE_COOKIE' => 'true'] as $name => $value) {
            if (isset($set[$name])) {
                $summary[] = "{$name}={$value}";
            }
        }
        $summary[] = 'PAM_ENV=production';
        if (isset($seen['APP_KEY'])) {
            $summary[] = 'a new APP_KEY';
        }
        return [$environment, $summary];
    }

    /** Rust `str::lines` (splits on \n, strips one trailing \r per line). @return list<string> */
    private static function lines(string $text): array
    {
        if ($text === '') {
            return [];
        }
        $lines = explode("\n", $text);
        if (end($lines) === '') {
            array_pop($lines);
        }
        return array_map(static fn (string $line): string => str_ends_with($line, "\r") ? substr($line, 0, -1) : $line, $lines);
    }

    /** Resolves the absolute deploy path and the `pam` executable on the server. @return array{0: string, 1: string} */
    private static function probe(self $deploy): array
    {
        $path = self::shellQuote($deploy->path);
        $pam = self::shellQuote($deploy->pam);
        $command = self::ssh($deploy->host, "set -eu\nmkdir -p -- {$path}\ncd -- {$path}\npwd -P\ncommand -v {$pam}\n");
        $program = self::which($command[0]) ?? throw Runtime::fail('cannot run ssh: No such file or directory (os error 2)');
        $result = Runtime::capture([$program, ...array_slice($command, 1)], null, 1 << 20);
        if ($result['code'] !== 0) {
            throw Runtime::fail(sprintf(
                'cannot prepare %s:%s or find %s there: %s',
                $deploy->host,
                $deploy->path,
                $deploy->pam,
                trim($result['stderr']),
            ));
        }
        $lines = array_values(array_filter(self::lines($result['stdout']), static fn (string $line): bool => $line !== ''));
        if (count($lines) < 2) {
            throw Runtime::fail("{$deploy->pam} is not installed on {$deploy->host}; install PAM there first");
        }
        return [$lines[0], $lines[1]];
    }

    /** Runs the script in a login shell, so the PATH of the remote profile applies. @return list<string> */
    public static function ssh(string $host, string $script): array
    {
        return ['ssh', '-o', 'BatchMode=yes', $host, '--', 'bash -lc ' . self::shellQuote($script)];
    }

    /** POSIX single quoting. */
    public static function shellQuote(string $value): string
    {
        if ($value !== '' && preg_match('#^[A-Za-z0-9/._\-:=@+,]+$#D', $value) === 1) {
            return $value;
        }
        return "'" . str_replace("'", "'\\''", $value) . "'";
    }

    /** @param list<string> $command */
    private static function display(array $command): string
    {
        return implode(' ', array_map(self::shellQuote(...), $command));
    }

    /** PATH lookup, as std::process::Command does. */
    private static function which(string $program): ?string
    {
        if (str_contains($program, '/')) {
            return is_file($program) && is_executable($program) ? $program : null;
        }
        foreach (explode(':', (string) getenv('PATH')) as $directory) {
            $candidate = ($directory === '' ? '.' : $directory) . '/' . $program;
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    private static function validateHost(string $host): void
    {
        if ($host === '' || strlen($host) > 255 || str_starts_with($host, '-')
            || preg_match('/^[A-Za-z0-9@._\-\[\]:]+$/D', $host) !== 1) {
            throw Runtime::fail('invalid deploy host ' . Text::debug($host));
        }
    }

    private static function validateName(string $name): void
    {
        if ($name === '' || strlen($name) > 64 || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $name) !== 1) {
            throw Runtime::fail('invalid application name ' . Text::debug($name) . "; use letters, digits, '.', '_' and '-'");
        }
    }

    /** Paths end up in shell scripts and systemd units: a conservative character set. */
    private static function validatePath(string $path, string $label): void
    {
        if ($path === '' || strlen($path) > 512 || str_starts_with($path, '-')
            || in_array('..', explode('/', $path), true)
            || preg_match('#^[A-Za-z0-9/._\-+@]+$#D', $path) !== 1) {
            throw Runtime::fail("invalid {$label} " . Text::debug($path) . "; use letters, digits, '/', '.', '_', '-', '+' and '@'");
        }
    }
}
