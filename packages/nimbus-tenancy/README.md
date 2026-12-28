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
use Nimbus\Tenancy\Tenant;

ArcanoTenancy::protect($arcano, 'order');
```

Outside a request (a queued job, a command), run the tenant's work through
`ArcanoTenancy::run()`. It opens the container scope with the tenant and empties
Arcano's identity map, and at the end closes the scope and empties the map again, so
a worker that serves several tenants never resolves a lazy relation from another
tenant's entities. Replace every `beginScope()`/`endScope()` pair of your jobs with it:

```php
ArcanoTenancy::run($arcano, $company, function (Tenant $tenant) use ($arcano): void {
    // queries limited to $company
});
```

`run()` works in both queue modes: under task workers (`pam start --task-workers`),
whose tick runs outside the request scope, and in a standalone `Background::run()`
worker. It needs `pushinbr/nimbus` 0.8.22 or newer: before it, the task-worker tick ran
inside the request scope and every `run()` threw `LogicException: A Nimbus container
scope is already active.`

The tenant scope is an Arcano required scope (`RequiredScopeInterface`, Arcano 0.2.16+): a
scope given to a query (`select()->scope(new SoftDeleteScope())`, the `scope` option of
`load()`) adds to it, and `select()->scope()` or `'scope' => false` keep it. Only
`Select::withoutRequiredScope()` reads every tenant's rows; keep it to administration jobs.
The entities it reads stay in the ORM heap (identity map), where a later promise resolves to
them without a query. `ArcanoTenancy::run()` cleans the heap when it enters and leaves a
tenant; outside it, call `$arcano->orm()->getHeap()->clean()` after the administration job.
Before nimbus-tenancy 0.8.3 the query's scope replaced the tenant scope. SQL written by hand
(`$arcano->database()`) is not protected: add `WHERE tenant_id = ?` yourself.

The `exists` and `unique` validation rules query the table without the tenant
scope: add the tenant column with `Rule::exists('orders', 'id')->where('tenant_id', ...)`.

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
