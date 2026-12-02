# pushinbr/nimbus-view

[Documentation](https://pamphp.com/basics/routing/)

Blade-like `*.nim.php` templates, components and the view() helper for Nimbus.

Up to Nimbus 0.7 this code was part of `pushinbr/nimbus`. From 0.8 the core keeps
only the base framework and the extension points; the views support lives
here, with the same namespaces, so an application only adds the package.

## Start here

Install PAM first (`curl -fsSL https://pamphp.com/install | sh`), then
add the package to a Nimbus application:

```bash
pam composer require pushinbr/nimbus-view
```

```php
$app->provider(new ViewServiceProvider(__DIR__ . '/resources/views'));
```

Documentation: [docs/nimbus/views.md](https://github.com/push-in/pam/blob/main/docs/nimbus/views.md).

## Development

The package is developed in the [push-in/pam](https://github.com/push-in/pam)
monorepo (`packages/nimbus-view`); `push-in/nimbus-view` is a read-only split. Its
tests share the runtime stubs and fixtures of `packages/nimbus/tests`:

```bash
cd packages/nimbus-view
composer config repositories.monorepo '{"type": "path", "url": "../*", "options": {"symlink": true}}'
composer update && composer test
```

## License

Apache-2.0. See [LICENSE](LICENSE).
