<?php

declare(strict_types=1);

namespace Nimbus\Integrity;

use AppAttest\AppId;
use AppAttest\CategoryPolicy;
use AppAttest\Environment;
use AppAttest\ValidationCategory;
use AppAttest\Verifier;
use Nimbus\App;
use Nimbus\Cache\Cache;
use Nimbus\Cache\Repository;
use Nimbus\Container\Container;
use Nimbus\Database\ArcanoDatabaseProvider;
use Nimbus\Http\Client\Http;
use Pam\Contracts\Http\ApplicationInterface;
use Pam\Contracts\Package\ServiceProviderInterface;

/**
 * Discovered from composer.json (`extra.pam.providers`). It registers the `integrity:<purpose>`
 * route middleware (a `RequireIntegrity` for that nonce purpose), and at boot binds what the
 * application did not bind itself:
 *
 * - `IntegrityNonces` over the application's cache repository (`INTEGRITY_NONCE_TTL` seconds,
 *   default 300);
 * - `PlayIntegrityVerifier`, when `PLAY_INTEGRITY_PACKAGE` (the Android application ID) and
 *   `GOOGLE_APPLICATION_CREDENTIALS` (the service account JSON key file) are set, with the
 *   default `PlayIntegrityPolicy`;
 * - `AppAttestVerifier`, when `APP_ATTEST_APP_ID` (`TEAMID.bundle.id`) is set and the application
 *   has a database (`ArcanoDatabaseProvider`), over `DatabaseAppAttestKeyStore`. Keys of the
 *   production environment, from App Store and TestFlight builds (or devices before iOS 27, which
 *   do not report the build kind); `APP_ATTEST_ENVIRONMENT=development` switches to development
 *   keys and Xcode builds, never both.
 *
 * Bind any of them yourself (before boot) for another policy or store.
 */
final class IntegrityServiceProvider implements ServiceProviderInterface
{
    public function register(ApplicationInterface $application): void
    {
        if ($application instanceof App) {
            $application->aliasMiddleware('integrity', static function (Container $container, array $arguments): ContainerRequireIntegrity {
                if (count($arguments) !== 1) {
                    throw new \InvalidArgumentException('Use the integrity middleware as integrity:<purpose>, for example integrity:payment.');
                }
                return new ContainerRequireIntegrity($container, $arguments[0]);
            });
        }
    }

    public function boot(ApplicationInterface $application): void
    {
        if (!$application instanceof App) {
            return;
        }
        $container = $application->container();
        if (!$container->has(IntegrityNonces::class)) {
            $cache = $container->has(Repository::class) ? $container->get(Repository::class) : null;
            $ttl = self::env('INTEGRITY_NONCE_TTL');
            $container->instance(IntegrityNonces::class, new IntegrityNonces(
                $cache instanceof Repository ? $cache : Cache::repository(),
                $ttl !== null && ctype_digit($ttl) && (int) $ttl > 0 ? (int) $ttl : 300,
            ));
        }

        $package = self::env('PLAY_INTEGRITY_PACKAGE');
        $credentials = self::env('GOOGLE_APPLICATION_CREDENTIALS');
        if (!$container->has(PlayIntegrityVerifier::class) && $package !== null && $credentials !== null) {
            $http = Http::factory();
            $container->instance(PlayIntegrityVerifier::class, new PlayIntegrityVerifier(
                $package,
                new GoogleAccessTokens(ServiceAccount::fromFile($credentials), $http),
                $http,
            ));
        }

        $appId = self::env('APP_ATTEST_APP_ID');
        if (!$container->has(AppAttestVerifier::class) && $appId !== null && $container->has(ArcanoDatabaseProvider::class)) {
            $databases = $container->get(ArcanoDatabaseProvider::class);
            [$prefix, $bundle] = array_pad(explode('.', $appId, 2), 2, '');
            if (!$databases instanceof ArcanoDatabaseProvider) {
                return;
            }
            $development = self::env('APP_ATTEST_ENVIRONMENT') === Environment::Development->value;
            $container->instance(AppAttestVerifier::class, new AppAttestVerifier(
                new Verifier(
                    new AppId($prefix, $bundle),
                    $development ? Environment::Development : Environment::Production,
                    $development
                        ? CategoryPolicy::onlyOrMissing(ValidationCategory::Development)
                        : CategoryPolicy::onlyOrMissing(ValidationCategory::AppStore, ValidationCategory::TestFlight),
                ),
                new DatabaseAppAttestKeyStore($databases),
            ));
        }
    }

    private static function env(string $name): ?string
    {
        $value = getenv($name);
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
