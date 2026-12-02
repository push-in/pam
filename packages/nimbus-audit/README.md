# pushinbr/nimbus-audit

Activity and audit log of Arcano entity changes for Nimbus.

Entities that use the `Auditable` trait get an entry for each creation, update (changed
fields only, before and after) and deletion, with the authenticated principal as the causer;
secrets are never recorded and chosen fields can be excluded or masked. Manual entries,
queries by subject, causer or log, and retention pruning complete it. Writes join the
application's transaction through a savepoint and never break it.

## Start here

Install PAM first (`curl -fsSL https://push-in.github.io/pam/install.sh | sh`), then
add the package to a Nimbus application (Nimbus 0.8.1 or later):

```bash
pam composer require pushinbr/nimbus-audit
```

```php
activity('billing')->performedOn($invoice)->withProperties(['total' => 1990])->log('Invoice sent');
$audit->forSubject($invoice);
```

Documentation: [docs/nimbus/auditoria.md](https://github.com/push-in/pam/blob/main/docs/nimbus/auditoria.md).

## Development

The package is developed in the [push-in/pam](https://github.com/push-in/pam)
monorepo (`packages/nimbus-audit`); `push-in/nimbus-audit` is a read-only split. Its
tests share the runtime stubs and fixtures of `packages/nimbus/tests`:

```bash
scripts/nimbus-package-test.sh nimbus-audit
```

## License

Apache-2.0. See [LICENSE](LICENSE).
