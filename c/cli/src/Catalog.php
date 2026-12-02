<?php

declare(strict_types=1);

namespace Pam\Cli;

/** The versioned CLI command catalog (port of src/catalog.rs). */
final class Catalog
{
    public const GROUPS = [1 => 'Project', 2 => 'Develop', 3 => 'Generate', 4 => 'Ecosystem', 5 => 'Quality', 6 => 'Ship', 7 => 'Runtime', 8 => 'Observe', 9 => 'Advanced'];

    /** name => [summary, group label] in catalog order */
    public const COMMANDS = [
        'new' => ['Create a project interactively', 'Project'],
        'init' => ['Create a project from a preset', 'Project'],
        'info' => ['Describe the active project', 'Project'],
        'doctor' => ['Validate or repair the active project', 'Project'],
        'support' => ['Create a bounded redacted support report', 'Project'],
        'clean' => ['Remove bounded project development artifacts', 'Project'],
        'dev' => ['Start the contextual development session', 'Develop'],
        'run' => ['Build and launch the active application', 'Develop'],
        'logs' => ['Query or follow managed application logs', 'Develop'],
        'daemon' => ['Manage the per-user PAM supervisor', 'Develop'],
        'scale' => ["Change a managed application's worker count", 'Develop'],
        'save' => ['Save the desired managed process list', 'Develop'],
        'resurrect' => ['Restore the saved managed process list', 'Develop'],
        'startup' => ['Generate or install the Linux user service', 'Develop'],
        'monit' => ['Show managed process health and capacity', 'Develop'],
        'monit:history' => ['Inspect bounded process resource history', 'Observe'],
        'dashboard' => ['Create a private manager health dashboard', 'Develop'],
        'dashboard:start' => ['Start the authenticated local live dashboard', 'Observe'],
        'dashboard:status' => ['Inspect the local live dashboard service', 'Observe'],
        'dashboard:stop' => ['Stop the local live dashboard service', 'Observe'],
        'apply' => ['Reconcile applications from pam.toml', 'Develop'],
        'plan' => ['Preview pam.toml reconciliation without mutation', 'Develop'],
        'config:check' => ['Validate a pam.toml ecosystem contract', 'Develop'],
        'deploy' => ['Activate a readiness-gated release', 'Ship'],
        'deploy:history' => ['Inspect bounded deployment history', 'Ship'],
        'deploy:remote' => ['Ship the app to a server over ssh and activate it', 'Ship'],
        'rollback' => ['Restore a previous healthy release', 'Ship'],
        'traffic:start' => ['Start a weighted release ingress', 'Ship'],
        'traffic:set' => ['Change candidate traffic atomically', 'Ship'],
        'traffic:promote' => ['Promote candidate to stable', 'Ship'],
        'traffic:abort' => ['Abort candidate traffic', 'Ship'],
        'traffic:status' => ['Inspect release traffic state', 'Observe'],
        'traffic:evaluate' => ['Gate a candidate using live evidence', 'Ship'],
        'traffic:stop' => ['Stop a release traffic ingress', 'Ship'],
        'commands' => ['List application and package commands', 'Develop'],
        'packages' => ['List direct Composer requirements', 'Ecosystem'],
        'add' => ['Legacy alias for Composer require', 'Ecosystem'],
        'remove' => ['Legacy alias for Composer remove', 'Ecosystem'],
        'outdated' => ['Inspect available dependency updates', 'Ecosystem'],
        'composer' => ['Run Composer inside PAM', 'Ecosystem'],
        'extensions' => ['Derive an explainable PHP extension profile from Composer', 'Ecosystem'],
        'format' => ['Format project source', 'Quality'],
        'lint' => ['Run formatting and static-analysis gates', 'Quality'],
        'test' => ['Run Pest or PHPUnit inside PAM', 'Quality'],
        'views:check' => ['Compile every Nimbus view and report file:line errors', 'Quality'],
        'benchmark' => ['Run the contextual benchmark', 'Quality'],
        'profile' => ['Capture contextual performance data', 'Quality'],
        'build' => ['Create a release build', 'Ship'],
        'package' => ['Create a distributable package', 'Ship'],
        'release' => ['Validate and publish a release candidate', 'Ship'],
        'release:verify' => ['Verify a Product release offline', 'Ship'],
        'distribution:verify' => ['Verify signed clean-host distribution evidence', 'Ship'],
        'distribution:sign' => ['Sign verified clean-host distribution evidence', 'Ship'],
        'distribution:desktop-report' => ['Bind native Desktop trust proofs to an installer', 'Ship'],
        'start' => ['Run a supervised server cluster', 'Runtime'],
        'up' => ['Start an environment-aware, health-supervised application', 'Runtime'],
        'ps' => ['List managed PAM applications', 'Runtime'],
        'status' => ['Inspect managed application health', 'Runtime'],
        'describe' => ['Describe a managed application', 'Runtime'],
        'reload' => ['Reload a managed application without downtime', 'Runtime'],
        'restart' => ['Restart a managed application', 'Runtime'],
        'stop' => ['Gracefully stop a managed application', 'Runtime'],
        'delete' => ['Remove a stopped application from PAM', 'Runtime'],
        'exec' => ['Execute a PHP script explicitly', 'Runtime'],
        'inspect' => ['Inspect runtime capabilities', 'Observe'],
        'routes' => ['List application routes', 'Observe'],
        'diagnostics' => ['Capture runtime diagnostics', 'Observe'],
        'timeline' => ['Export a bounded performance timeline', 'Observe'],
        'top' => ['Stream live runtime metrics', 'Observe'],
        'cache:purge' => ['Purge the edge page cache by tag, URL or all', 'Runtime'],
        'catalog' => ['Discover the versioned CLI contract', 'Advanced'],
        'completion' => ['Generate shell completion', 'Advanced'],
        'editor:install' => ['Install PAM language support in an editor', 'Advanced'],
        'self-update' => ['Install a cryptographically authorized PAM release', 'Advanced'],
        'docs:generate' => ['Generate the CLI reference', 'Advanced'],
    ];

    public const JSON_COMMANDS = ['apply', 'catalog', 'clean', 'commands', 'config:check', 'distribution:verify', 'doctor', 'extensions', 'info', 'logs', 'monit', 'monit:history', 'dashboard:start', 'dashboard:status', 'dashboard:stop', 'packages', 'plan', 'top'];

    public const PACKAGE_OVERRIDABLE = ['artisan', 'benchmark', 'build', 'console', 'desktop', 'diagnostics', 'devices', 'devtools', 'dev', 'doctor', 'format', 'lint', 'logs', 'make:command', 'make:component', 'make:controller', 'make:migration', 'make:model', 'make:native-view', 'make:request', 'make:resource', 'make:screen', 'make:test', 'make:view', 'package', 'profile', 'release', 'run', 'sign', 'test'];

    public static function isBuiltIn(string $name): bool
    {
        return isset(self::COMMANDS[$name]);
    }

    public static function packageCanOverride(string $name): bool
    {
        return in_array($name, self::PACKAGE_OVERRIDABLE, true);
    }

    public static function supportsJson(string $name): bool
    {
        return in_array($name, self::JSON_COMMANDS, true);
    }

    public static function groupCode(string $label): int
    {
        return (int) array_search($label, self::GROUPS, true);
    }

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::COMMANDS);
    }
}
