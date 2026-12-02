# pushinbr/nimbus-sentry

[Documentation](https://pamphp.com/basics/routing/)

Sentry exception reporting with worker-safe scopes for Nimbus.

Up to Nimbus 0.7 this code was part of `pushinbr/nimbus`. From 0.8 the core keeps
only the base framework and the extension points; the Sentry support lives
here, with the same namespaces, so an application only adds the package.

## Start here

Install PAM first (`curl -fsSL https://pamphp.com/install | sh`), then
add the package to a Nimbus application:

```bash
pam composer require pushinbr/nimbus-sentry
```

```php
SentryReporter::fromEnvironment($app->container())?->install($app);
```

Documentation: [docs/nimbus/observabilidade.md](https://github.com/push-in/pam/blob/main/docs/nimbus/observabilidade.md).

## Development

The package is developed in the [push-in/pam](https://github.com/push-in/pam)
monorepo (`packages/nimbus-sentry`); `push-in/nimbus-sentry` is a read-only split. Its
tests share the runtime stubs and fixtures of `packages/nimbus/tests`:

```bash
cd packages/nimbus-sentry
composer config repositories.monorepo '{"type": "path", "url": "../*", "options": {"symlink": true}}'
composer update && composer test
```

## License

Apache-2.0. See [LICENSE](LICENSE).
