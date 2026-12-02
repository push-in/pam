<?php

declare(strict_types=1);

namespace Nimbus\TwoFactor;

use Nimbus\App;
use Nimbus\Database\ArcanoDatabaseProvider;
use Nimbus\Security\Crypt;
use Pam\Contracts\Http\ApplicationInterface;
use Pam\Contracts\Package\ServiceProviderInterface;
use Symfony\Component\Console\Command\Command as SymfonyCommand;

/**
 * Discovered from composer.json (`extra.pam.providers`): registers `two-factor:prune` (with
 * symfony/console) and, at boot, binds what the application did not bind itself:
 *
 * - `TwoFactorStore` over the application's `ArcanoDatabaseProvider`;
 * - `TwoFactor`, when APP_KEY is set (the TOTP secrets are encrypted with it), with
 *   APP_NAME as the issuer authenticator apps show;
 * - `Passkeys`, with web-auth/webauthn-lib installed and WEBAUTHN_RP_ID set
 *   (WEBAUTHN_RP_NAME, default APP_NAME; WEBAUTHN_ORIGINS, comma-separated, default
 *   `https://{WEBAUTHN_RP_ID}`).
 *
 * The login integration (`TwoFactorLogin` around the application's token issuer) and the
 * routes (`TwoFactorRoutes`) are wired by the application.
 */
final class TwoFactorServiceProvider implements ServiceProviderInterface
{
    public function register(ApplicationInterface $application): void
    {
        if ($application instanceof App && class_exists(SymfonyCommand::class)) {
            $application->commands([Console\PruneChallengesCommand::class]);
        }
    }

    public function boot(ApplicationInterface $application): void
    {
        if (!$application instanceof App) {
            return;
        }
        $container = $application->container();
        if (!$container->has(TwoFactorStore::class) && $container->has(ArcanoDatabaseProvider::class)) {
            $databases = $container->get(ArcanoDatabaseProvider::class);
            if ($databases instanceof ArcanoDatabaseProvider) {
                $container->instance(TwoFactorStore::class, new TwoFactorStore($databases));
            }
        }
        $store = $container->has(TwoFactorStore::class) ? $container->get(TwoFactorStore::class) : null;
        if (!$store instanceof TwoFactorStore) {
            return;
        }
        $name = str_replace(':', ' ', trim((string) getenv('APP_NAME'))) ?: 'Nimbus';
        if (!$container->has(TwoFactor::class) && is_string(getenv('APP_KEY')) && getenv('APP_KEY') !== '') {
            $container->instance(TwoFactor::class, new TwoFactor($store, Crypt::fromEnvironment(), $name));
        }
        $rpId = getenv('WEBAUTHN_RP_ID');
        if (!$container->has(Passkeys::class) && is_string($rpId) && $rpId !== ''
            && class_exists(\Webauthn\PublicKeyCredentialCreationOptions::class)
        ) {
            $origins = array_values(array_filter(array_map('trim', explode(',', (string) getenv('WEBAUTHN_ORIGINS')))));
            $container->instance(Passkeys::class, new Passkeys(
                $store,
                trim((string) getenv('WEBAUTHN_RP_NAME')) ?: $name,
                $rpId,
                $origins === [] ? ['https://' . $rpId] : $origins,
            ));
        }
    }
}
