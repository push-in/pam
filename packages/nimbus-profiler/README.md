# pushinbr/nimbus-profiler

[Documentation](https://pamphp.com/basics/routing/)

Request profiler and development debug panel for Nimbus.

Up to Nimbus 0.7 this code was part of `pushinbr/nimbus`. From 0.8 the core keeps
only the base framework and the extension points; the profiler and debug panel support lives
here, with the same namespaces, so an application only adds the package.

## Start here

Install PAM first (`curl -fsSL https://pamphp.com/install | sh`), then
add the package to a Nimbus application:

```bash
pam composer require pushinbr/nimbus-profiler
```

```php
DebugPanel::register($app); // only when DebugPanel::enabledByDefault()
```

Documentation: [docs/nimbus/observabilidade.md](https://github.com/push-in/pam/blob/main/docs/nimbus/observabilidade.md).

## Development

The package is developed in the [push-in/pam](https://github.com/push-in/pam)
monorepo (`packages/nimbus-profiler`); `push-in/nimbus-profiler` is a read-only split. Its
tests share the runtime stubs and fixtures of `packages/nimbus/tests`:

```bash
cd packages/nimbus-profiler
composer config repositories.monorepo '{"type": "path", "url": "../*", "options": {"symlink": true}}'
composer update && composer test
```

## License

Apache-2.0. See [LICENSE](LICENSE).
