# pushinbr/nimbus-2fa

TOTP, recovery codes and passkeys (WebAuthn) for Nimbus logins.

TOTP through spomky-labs/otphp (secrets encrypted with the application key, codes accepted
once per time step, constant-time comparison), single-use hashed recovery codes, a lockout
after repeated wrong codes, passkeys through web-auth/webauthn-lib (optional), and the
login challenge: `TwoFactorLogin` wraps the application's token issuer and `TwoFactorRoutes`
adds the `/two-factor` routes under the account routes.

## Start here

Install PAM first (`curl -fsSL https://push-in.github.io/pam/install.sh | sh`), then
add the package to a Nimbus application (Nimbus 0.8.1 or later):

```bash
pam composer require pushinbr/nimbus-2fa
```

```php
$login = new TwoFactorLogin($pairs, $container->get(TwoFactor::class));
(new AuthRoutes(tokens: $pairs, extensions: [new TwoFactorRoutes($login)]))->register($app, '/auth');
```

Documentation: [docs/nimbus/dois-fatores.md](https://github.com/push-in/pam/blob/main/docs/nimbus/dois-fatores.md).

## Development

The package is developed in the [push-in/pam](https://github.com/push-in/pam)
monorepo (`packages/nimbus-2fa`); `push-in/nimbus-2fa` is a read-only split. Its
tests share the runtime stubs and fixtures of `packages/nimbus/tests`:

```bash
scripts/nimbus-package-test.sh nimbus-2fa
```

## License

Apache-2.0. See [LICENSE](LICENSE).
