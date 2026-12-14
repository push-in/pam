# pushinbr/nimbus-admin

[Documentation](https://github.com/push-in/pam/blob/main/docs/nimbus/admin.md)

Server-rendered admin panel over Arcano entities for Nimbus.

Up to Nimbus 0.7 this code was part of `pushinbr/nimbus`. From 0.8 the core keeps
only the base framework and the extension points; the admin panel support lives
here, with the same namespaces, so an application only adds the package.

## Start here

Install PAM first (`curl -fsSL https://pamphp.com/install | sh`), then
add the package to a Nimbus application:

```bash
pam composer require pushinbr/nimbus-admin
```

```php
use App\Admin\ProductAdmin; // your resource
use Nimbus\Admin\Admin;

Admin::panel($app, '/admin')->resource(ProductAdmin::class);
```

Fields whose property or column is a credential (`Nimbus\Database\EntityFields::SECRETS`:
`password_hash`, `remember_token`, `api_token`, `two_factor_secret` and the rest, in any
spelling such as `apiToken`) never reach the panel, whatever the column type or the resource.

Documentation: [docs/nimbus/admin.md](https://github.com/push-in/pam/blob/main/docs/nimbus/admin.md).

## Development

The package is developed in the [push-in/pam](https://github.com/push-in/pam)
monorepo (`packages/nimbus-admin`); `push-in/nimbus-admin` is a read-only split. Its
tests share the runtime stubs and fixtures of `packages/nimbus/tests`:

```bash
scripts/nimbus-package-test.sh nimbus-admin
```

## License

Apache-2.0. See [LICENSE](LICENSE).
