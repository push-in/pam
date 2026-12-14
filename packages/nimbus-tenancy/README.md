# pushinbr/nimbus-tenancy

[Documentation](https://github.com/push-in/pam/blob/main/docs/nimbus/tenancy.md)

Tenant resolution middleware and Arcano tenant scopes for Nimbus.

Up to Nimbus 0.7 this code was part of `pushinbr/nimbus`. From 0.8 the core keeps
only the base framework and the extension points; the multi-tenancy support lives
here, with the same namespaces, so an application only adds the package.

## Start here

Install PAM first (`curl -fsSL https://pamphp.com/install | sh`), then
add the package to a Nimbus application:

```bash
pam composer require pushinbr/nimbus-tenancy pushinbr/arcano
```

`pushinbr/arcano` is only suggested: tenant resolution works without it, but
`ArcanoTenancy::protect()` below needs the Arcano ORM.

```php
use Nimbus\Tenancy\ArcanoTenancy;

ArcanoTenancy::protect($arcano, 'order');
```

Documentation: [docs/nimbus/tenancy.md](https://github.com/push-in/pam/blob/main/docs/nimbus/tenancy.md).

## Development

The package is developed in the [push-in/pam](https://github.com/push-in/pam)
monorepo (`packages/nimbus-tenancy`); `push-in/nimbus-tenancy` is a read-only split. Its
tests share the runtime stubs and fixtures of `packages/nimbus/tests`:

```bash
scripts/nimbus-package-test.sh nimbus-tenancy
```

## License

Apache-2.0. See [LICENSE](LICENSE).
