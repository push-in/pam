<?php

declare(strict_types=1);

namespace Pam\Cli;

/**
 * Tooling dispatch (port of the command routing in src/main.rs).
 *
 * argv: [pam-cli.php, command, args...]. The C binary routes every tooling
 * command here, plus unknown names inside a project (they may be commands
 * registered by pam.json or by installed packages).
 */
final class Application
{
    /** Commands resolved before project-registered commands, as in main.rs. */
    private const BEFORE_PROJECT = ['completion', 'catalog'];

    /** Commands the C engine runs itself once project commands are resolved (src/main.c). */
    private const ENGINE_COMMANDS = ['start', 'cache:purge'];

    public function __construct(private readonly Registry $registry, private readonly Io $io)
    {
    }

    /** @param list<string> $argv */
    public static function main(array $argv): int
    {
        $jsonErrors = getenv('PAM_CLI_JSON_ERRORS') === '1' || getenv('PAM_ERROR_FORMAT') === 'json';
        putenv('PAM_CLI_JSON_ERRORS');
        $io = new Io($jsonErrors);
        try {
            return (new self(new Registry(), $io))->run(array_slice(array_values($argv), 1));
        } catch (Fail $failure) {
            return $failure->report($io);
        }
    }

    /** @param list<string> $arguments [command, args...] */
    public function run(array $arguments): int
    {
        $name = $arguments[0] ?? null;
        if ($name === null) {
            throw new Fail('a tooling command is required');
        }
        $args = array_slice($arguments, 1);

        if (!in_array($name, self::BEFORE_PROJECT, true)) {
            $project = Project::current();
            if ($project !== null) {
                $commands = $project->registeredCommands();
                $resolved = $project->kind === Project::NATIVE && in_array($name, ['serve', 'start'], true) ? 'dev' : $name;
                if ($resolved !== $name) {
                    $this->io->errLine("PAM Native uses `pam dev`; forwarding `{$name}` to it.");
                }
                foreach ($commands as $command) {
                    if ($command->name === $resolved) {
                        return $command->run($project, $args, $this->io);
                    }
                }
            }
        }

        // `pam <command> --help` (or -h) is `pam help <command>` for a command this CLI routes. A
        // project or package command answered it above with its own help, Composer keeps its own,
        // and a name the core does not route (`run`) stays a script path below.
        if (
            in_array($args[0] ?? null, ['--help', '-h'], true)
            && $name !== 'composer'
            && ($this->registry->find($name) !== null || str_starts_with($name, 'make:')
                || in_array($name, self::ENGINE_COMMANDS, true))
        ) {
            return Process::replace(Paths::binary(), ['help', $name], Process::environment());
        }

        // The engine runs these itself; it asked first because the project could register or forward them.
        if (in_array($name, self::ENGINE_COMMANDS, true)) {
            $environment = Process::environment();
            $environment['PAM_PROJECT_CHECKED'] = '1';
            $prefix = $this->io->jsonErrors() ? ['--json-errors'] : [];
            return Process::replace(Paths::binary(), [...$prefix, $name, ...$args], $environment);
        }

        $command = $this->registry->find($name);
        if ($command !== null) {
            return $command->run($args, $this->io);
        }
        // `make:*` generators: one command receives [make:<kind>, args...].
        $generator = str_starts_with($name, 'make:') ? $this->registry->find('make:*') : null;
        if ($generator !== null) {
            return $generator->run([$name, ...$args], $this->io);
        }

        // A script whose name matches a catalog entry this core does not route
        // (e.g. `run`): the reference CLI ran it as a script.
        if (is_file($name)) {
            return Process::replace(Paths::binary(), ['exec', $name, ...$args], Process::environment());
        }
        // `run` is in the catalog, but src/main.rs never routed it: a script path.
        if ($name !== 'run' && self::isTooling($name)) {
            throw new Fail("`{$name}` is not available in the C core yet");
        }
        // Not a tooling command: the reference CLI treats it as a script path.
        if (is_dir($name)) {
            throw new Fail("{$name} is not a file", Fail::NOT_A_FILE);
        }
        throw Fail::cannotOpen($name);
    }

    /** Built-in names the C binary routes here even when no PHP command implements them yet. */
    private static function isTooling(string $name): bool
    {
        if (Catalog::isBuiltIn($name) || in_array($name, ['heap', 'fibers', 'connections', 'trace', 'production'], true)) {
            return true;
        }
        foreach (['make:', 'dashboard:', 'monit:', 'distribution:'] as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }
        return false;
    }
}
