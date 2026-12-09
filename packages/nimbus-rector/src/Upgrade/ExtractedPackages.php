<?php

declare(strict_types=1);

namespace Nimbus\Rector\Upgrade;

/**
 * The parts of `pushinbr/nimbus` that Nimbus 0.8 moved to their own packages, with the
 * same namespaces and class names.
 */
final class ExtractedPackages
{
    /** Constraint `--write` adds to composer.json. */
    public const CONSTRAINT = '^0.8';

    /** Requiring it installs every package below. */
    public const FULL = 'pushinbr/nimbus-full';

    /**
     * Class or namespace prefix (without the leading backslash) => package. A prefix ending in
     * `\` covers a namespace; otherwise it is one class. The longest match wins.
     *
     * @var array<string, string>
     */
    private const SYMBOLS = [
        'Nimbus\\Admin\\' => 'pushinbr/nimbus-admin',
        'Nimbus\\Broadcasting\\' => 'pushinbr/nimbus-broadcasting',
        'Nimbus\\Testing\\Broadcast' => 'pushinbr/nimbus-broadcasting',
        'Nimbus\\Testing\\FakesBroadcasts' => 'pushinbr/nimbus-broadcasting',
        'Nimbus\\Notifications\\Push\\' => 'pushinbr/nimbus-notifications-push',
        'Nimbus\\Notifications\\Webhook\\' => 'pushinbr/nimbus-notifications-webhook',
        'Nimbus\\OpenApi\\' => 'pushinbr/nimbus-openapi',
        'Nimbus\\Profiler\\' => 'pushinbr/nimbus-profiler',
        'Nimbus\\Sentry\\' => 'pushinbr/nimbus-sentry',
        'Nimbus\\Telemetry\\' => 'pushinbr/nimbus-otel',
        'Nimbus\\Auth\\OAuth\\' => 'pushinbr/nimbus-socialite',
        'Nimbus\\Redis\\RedisOAuthStateStore' => 'pushinbr/nimbus-socialite',
        'Nimbus\\View\\' => 'pushinbr/nimbus-view',
        'Nimbus\\Redis\\' => 'pushinbr/nimbus-redis',
        'Nimbus\\Jobs\\RedisJobQueue' => 'pushinbr/nimbus-redis',
        'Nimbus\\Scheduling\\RedisSchedulerLock' => 'pushinbr/nimbus-redis',
        'Nimbus\\Tenancy\\' => 'pushinbr/nimbus-tenancy',
        'Nimbus\\Middleware\\ResolveTenantMiddleware' => 'pushinbr/nimbus-tenancy',
        'Nimbus\\Database\\ArcanoTenantScope' => 'pushinbr/nimbus-tenancy',
        'Nimbus\\Database\\ArcanoTenantMapper' => 'pushinbr/nimbus-tenancy',
    ];

    /**
     * Global functions that moved.
     *
     * @var array<string, string>
     */
    private const FUNCTIONS = [
        'view' => 'pushinbr/nimbus-view',
    ];

    /**
     * Methods of core classes that moved: `$app->openApi()`, `$app->docs()`,
     * `$arcano->protectTenant()`, `$this->fakeBroadcasts()`.
     *
     * @var array<string, string>
     */
    private const METHODS = [
        'openapi' => 'pushinbr/nimbus-openapi',
        'docs' => 'pushinbr/nimbus-openapi',
        'protecttenant' => 'pushinbr/nimbus-tenancy',
        'fakebroadcasts' => 'pushinbr/nimbus-broadcasting',
    ];

    private function __construct()
    {
    }

    /** The package of a fully qualified class name, or null when it stayed in the core. */
    public static function forClass(string $class): ?string
    {
        $class = ltrim($class, '\\');
        $lower = strtolower($class);
        $best = null;
        $bestLength = 0;
        foreach (self::SYMBOLS as $prefix => $package) {
            $candidate = strtolower($prefix);
            $matches = str_ends_with($candidate, '\\')
                ? str_starts_with($lower, $candidate)
                : $lower === $candidate;
            if ($matches && strlen($candidate) > $bestLength) {
                $best = $package;
                $bestLength = strlen($candidate);
            }
        }
        return $best;
    }

    /** The package of a global function, or null. */
    public static function forFunction(string $function): ?string
    {
        return self::FUNCTIONS[strtolower(ltrim($function, '\\'))] ?? null;
    }

    /** The package of a moved method name, or null. */
    public static function forMethod(string $method): ?string
    {
        return self::METHODS[strtolower($method)] ?? null;
    }

    /** @return list<string> Every extracted package, sorted. */
    public static function all(): array
    {
        $packages = array_values(array_unique([...array_values(self::SYMBOLS), ...array_values(self::FUNCTIONS)]));
        sort($packages);
        return $packages;
    }
}
