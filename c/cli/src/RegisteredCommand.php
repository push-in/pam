<?php

declare(strict_types=1);

namespace Pam\Cli;

/** A command registered by pam.json or by an installed package (`extra.pam.commands`). */
final class RegisteredCommand
{
    /**
     * @param list<string> $arguments
     * @param array<string, string> $environment
     */
    public function __construct(
        public readonly string $name,
        public readonly string $description,
        public readonly string $target,
        public readonly bool $phpScript,
        public readonly array $arguments,
        public readonly array $environment,
    ) {
    }

    /**
     * Runs the command in place of this process (port of main.rs
     * run_registered_command). PHP scripts run through `pam exec`, package
     * executables run in the project root without PAM's private loader paths.
     * With $wait, a package executable runs as a child and its exit code is
     * returned, so the caller can finish its own work afterwards.
     *
     * @param list<string> $args
     */
    public function run(Project $project, array $args, Io $io, bool $wait = false): int
    {
        $binary = Paths::binary();
        $arguments = [...$this->arguments, ...$args];
        $environment = Process::environment();
        $environment['PAM_BINARY'] = $binary;
        if ($this->phpScript) {
            foreach ($this->environment as $key => $value) {
                $environment[$key] = $value;
            }
            return $wait
                ? Process::run([$binary, 'exec', $this->target, ...$arguments], null, $environment)
                : Process::replace($binary, ['exec', $this->target, ...$arguments], $environment);
        }
        $environment['PAM_PACKAGE_COMMAND'] = '1';
        unset($environment['LD_LIBRARY_PATH'], $environment['DYLD_LIBRARY_PATH']);
        // The PHP configuration goes back to the host's, so a system `php`,
        // Composer or phpstan the tool starts reads its own php.ini and
        // conf.d: what the user had before the launcher (bin/pam-run) pinned
        // PAM's, or nothing. An empty PHP_INI_SCAN_DIR would turn conf.d off.
        foreach (['PHPRC', 'PHP_INI_SCAN_DIR'] as $name) {
            $host = $environment['PAM_HOST_' . $name] ?? null;
            unset($environment[$name], $environment['PAM_HOST_' . $name]);
            if ($host !== null) {
                $environment[$name] = $host;
            }
        }
        // A `pam` the tool runs is a first launcher again: it saves the host's.
        unset($environment['PAM_HOST_PHP_SAVED']);
        if (getenv('PAM_NATIVE_HOME') === false) {
            $composerSdk = Paths::join($project->root, 'vendor/pushinbr/pam-native');
            $pamHome = getenv('PAM_HOME');
            if ($project->kind === Project::NATIVE && is_file($composerSdk . '/android/settings.gradle.kts')) {
                $environment['PAM_NATIVE_HOME'] = $composerSdk;
            } elseif (is_string($pamHome) && is_dir(Paths::join($pamHome, 'native'))) {
                $environment['PAM_NATIVE_HOME'] = Paths::join($pamHome, 'native');
            }
        }
        foreach ($this->environment as $key => $value) {
            $environment[$key] = $value;
        }
        if ($wait) {
            return Process::run([$this->target, ...$arguments], $project->root, $environment, "cannot execute package command {$this->name}");
        }
        if (!@chdir($project->root)) {
            throw new Fail("cannot execute package command {$this->name}: " . Paths::lastError());
        }
        return Process::replace($this->target, $arguments, $environment, "cannot execute package command {$this->name}");
    }
}
