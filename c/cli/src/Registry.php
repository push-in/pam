<?php

declare(strict_types=1);

namespace Pam\Cli;

/**
 * Maps every command name and alias to its class in src/Command.
 *
 * A fixed table, so a tooling run loads only the class it dispatches to
 * instead of every file in src/Command. scan() rebuilds it from the
 * directory; cli/tests/registry-test.php checks that both agree.
 */
final class Registry
{
    /** @var array<string, class-string<Command>> */
    private const COMMANDS = [
        '__manager_dashboard_server' => Command\ManagerDashboardServer::class,
        '__manager_local' => Command\ManagerLocal::class,
        '__pamd' => Command\Pamd::class,
        '__traffic_proxy' => Command\TrafficProxy::class,
        'add' => Command\Add::class,
        'apply' => Command\Apply::class,
        'benchmark' => Command\Benchmark::class,
        'build' => Command\Build::class,
        'catalog' => Command\CatalogCommand::class,
        'clean' => Command\Clean::class,
        'commands' => Command\Commands::class,
        'completion' => Command\Completion::class,
        'composer' => Command\Composer::class,
        'config:check' => Command\ConfigCheck::class,
        'connections' => Command\Connections::class,
        'daemon' => Command\Daemon::class,
        'dashboard' => Command\Dashboard::class,
        'dashboard:start' => Command\DashboardStart::class,
        'dashboard:status' => Command\DashboardStatus::class,
        'dashboard:stop' => Command\DashboardStop::class,
        'delete' => Command\Delete::class,
        'deploy' => Command\Deploy::class,
        'deploy:history' => Command\DeployHistory::class,
        'deploy:remote' => Command\DeployRemote::class,
        'describe' => Command\Describe::class,
        'desktop' => Command\Desktop::class,
        'dev' => Command\Dev::class,
        'diagnostics' => Command\Diagnostics::class,
        'distribution:desktop-report' => Command\DistributionDesktopReport::class,
        'distribution:sign' => Command\DistributionSign::class,
        'distribution:verify' => Command\DistributionVerify::class,
        'docs:generate' => Command\DocsGenerate::class,
        'doctor' => Command\Doctor::class,
        'editor:install' => Command\EditorInstall::class,
        'extensions' => Command\Extensions::class,
        'fibers' => Command\Fibers::class,
        'format' => Command\Format::class,
        'heap' => Command\Heap::class,
        'info' => Command\Info::class,
        'init' => Command\Init::class,
        'inspect' => Command\Inspect::class,
        'lint' => Command\Lint::class,
        'logs' => Command\Logs::class,
        'make:*' => Command\Make::class,
        'mobile' => Command\Mobile::class,
        'monit' => Command\Monit::class,
        'monit:history' => Command\MonitHistory::class,
        'new' => Command\Init::class,
        'octane:reload' => Command\OctaneReload::class,
        'octane:start' => Command\OctaneStart::class,
        'octane:status' => Command\OctaneStatus::class,
        'octane:stop' => Command\OctaneStop::class,
        'outdated' => Command\Outdated::class,
        'package' => Command\Package::class,
        'packages' => Command\Packages::class,
        'plan' => Command\Plan::class,
        'production' => Command\Production::class,
        'profile' => Command\Profile::class,
        'ps' => Command\Ps::class,
        'release' => Command\Release::class,
        'release:verify' => Command\ReleaseVerify::class,
        'reload' => Command\Reload::class,
        'remove' => Command\Remove::class,
        'restart' => Command\Restart::class,
        'resurrect' => Command\Resurrect::class,
        'rollback' => Command\Rollback::class,
        'routes' => Command\Routes::class,
        'save' => Command\Save::class,
        'scale' => Command\Scale::class,
        'self-update' => Command\SelfUpdate::class,
        'sign' => Command\Sign::class,
        'startup' => Command\Startup::class,
        'status' => Command\Status::class,
        'stop' => Command\Stop::class,
        'support' => Command\Support::class,
        'test' => Command\Test::class,
        'timeline' => Command\Timeline::class,
        'top' => Command\Top::class,
        'trace' => Command\Trace::class,
        'traffic:abort' => Command\TrafficAbort::class,
        'traffic:evaluate' => Command\TrafficEvaluate::class,
        'traffic:promote' => Command\TrafficPromote::class,
        'traffic:set' => Command\TrafficSet::class,
        'traffic:start' => Command\TrafficStart::class,
        'traffic:status' => Command\TrafficStatus::class,
        'traffic:stop' => Command\TrafficStop::class,
        'up' => Command\Up::class,
        'views:check' => Command\ViewsCheck::class,
    ];

    public function find(string $name): ?Command
    {
        $class = self::COMMANDS[$name] ?? null;
        return $class === null ? null : new $class();
    }

    public function has(string $name): bool
    {
        return isset(self::COMMANDS[$name]);
    }

    /** @return list<string> */
    public function names(): array
    {
        $names = array_keys(self::COMMANDS);
        sort($names, SORT_STRING);
        return $names;
    }

    /** @return array<string, class-string<Command>> the table */
    public static function table(): array
    {
        return self::COMMANDS;
    }

    /**
     * Discovers the commands in src/Command/*.php (class Pam\Cli\Command\<Name>).
     *
     * @return array<string, class-string<Command>>
     */
    public static function scan(?string $directory = null): array
    {
        $directory ??= __DIR__ . '/Command';
        $files = glob($directory . '/*.php') ?: [];
        sort($files, SORT_STRING);
        $commands = [];
        foreach ($files as $file) {
            $class = 'Pam\\Cli\\Command\\' . basename($file, '.php');
            if (!class_exists($class) || !is_subclass_of($class, Command::class) || !(new \ReflectionClass($class))->isInstantiable()) {
                continue;
            }
            foreach ($class::names() as $name) {
                if (isset($commands[$name])) {
                    throw new \LogicException("command {$name} is registered by {$commands[$name]} and {$class}");
                }
                $commands[$name] = $class;
            }
        }
        ksort($commands, SORT_STRING);
        return $commands;
    }
}
