<?php

declare(strict_types=1);

namespace Nimbus\TwoFactor;

use Nimbus\App;
use Nimbus\Auth\AuthRoutes;
use Nimbus\Auth\LoginTokenIssuer;
use Nimbus\Container\Container;
use Nimbus\Http\ClientIpResolver;
use Nimbus\RateLimit\RateLimitStore;
use Pam\Contracts\Http\ApplicationInterface;
use Pam\Contracts\Package\ServiceProviderInterface;

/**
 * Wires two-factor login into an application with one line in `bootstrap/app.php`:
 *
 *     $app->provider(new TwoFactorAppProvider($pairs));
 *
 * At boot, after the discovered `TwoFactorServiceProvider` bound `TwoFactor` (and `Passkeys`),
 * it builds the `TwoFactorLogin` around the application's token issuer, binds it in the
 * container, so the application's login route receives it as a parameter, and registers the
 * `TwoFactorRoutes` (login challenge, TOTP, recovery codes, passkeys and step-up) under
 * `{$path}/two-factor`, throttled like the account routes of `AuthRoutes`.
 *
 * It must be registered with `$app->provider()`: the two-factor services only exist once the
 * providers boot, and routes can no longer be added after `$app->boot()`.
 */
final readonly class TwoFactorAppProvider implements ServiceProviderInterface
{
    /**
     * @param LoginTokenIssuer|\Closure(Container): LoginTokenIssuer $tokens The issuer of the
     *        login tokens (a `TokenPairIssuer`), or a closure that gets it from the container.
     * @param (\Closure(string): string)|null $label The account name of a subject in
     *        authenticator apps and passkey prompts (default: the subject).
     * @param ?RateLimitStore $throttleStore, $throttleBurst and $clientIp as given to the
     *        application's `AuthRoutes`: the same store and keys share one budget per client,
     *        and a `ClientIpResolver` with trusted proxies keys the client behind them.
     */
    public function __construct(
        private LoginTokenIssuer|\Closure $tokens,
        private string $path = '/auth',
        private ?\Closure $label = null,
        private ?RateLimitStore $throttleStore = null,
        private int $throttleBurst = 10,
        private ClientIpResolver $clientIp = new ClientIpResolver(),
    ) {
    }

    public function register(ApplicationInterface $application): void
    {
    }

    public function boot(ApplicationInterface $application): void
    {
        if (!$application instanceof App) {
            return;
        }
        $container = $application->container();
        if (!$container->has(TwoFactor::class)) {
            throw new \LogicException(
                'TwoFactorAppProvider needs the TwoFactor service: set APP_KEY and register the ArcanoServiceProvider '
                . '(or bind TwoFactorStore and TwoFactor yourself) before this provider.',
            );
        }
        $twoFactor = $container->get(TwoFactor::class);
        $passkeys = $container->has(Passkeys::class) ? $container->get(Passkeys::class) : null;
        $tokens = $this->tokens instanceof \Closure ? ($this->tokens)($container) : $this->tokens;
        if (!$twoFactor instanceof TwoFactor || ($passkeys !== null && !$passkeys instanceof Passkeys)) {
            throw new \LogicException('The container binds another TwoFactor or Passkeys.');
        }

        $login = new TwoFactorLogin($tokens, $twoFactor, $passkeys);
        $container->instance(TwoFactorLogin::class, $login);
        (new AuthRoutes(
            throttleStore: $this->throttleStore,
            throttleBurst: $this->throttleBurst,
            clientIp: $this->clientIp,
            extensions: [new TwoFactorRoutes($login, $this->label)],
        ))->register($application, $this->path);
    }
}
