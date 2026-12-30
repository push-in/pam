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

Resolve the tenant of each request with a ready resolver over your own
`TenantRepository` (`findByIdentifier(string): ?Tenant`):

```php
use Nimbus\Middleware\ResolveTenantMiddleware;
use Nimbus\Tenancy\SubdomainTenantResolver;

$resolver = new SubdomainTenantResolver($companies, ['app.example.com']); // acme.app.example.com → "acme"
$app->middleware(new ResolveTenantMiddleware($resolver, $app->container()));
```

`HeaderTenantResolver` (a header such as `X-Tenant`, only with a required membership
check), `PrincipalTenantResolver` (the authenticated principal) and
`ChainTenantResolver` (the first tenant found wins) cover the other cases.

A subdomain identifies a tenant but does not authorize the caller: a client sends any
`Host`. On authenticated routes where users can belong to more than one tenant, wrap the
subdomain resolver, or a chain that contains it, in `MemberTenantResolver`:

```php
use Nimbus\Tenancy\MemberTenantResolver;

$resolver = new MemberTenantResolver($resolver, $isMember); // Closure(Tenant, Request): bool
```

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

A scope given to a query replaces the tenant scope in Arcano 0.2.15 and older:
`select()->scope(new SoftDeleteScope())`, `select()->scope()` and
`load('order', ['scope' => false])` (or any `scope` load option) read every tenant's
rows of a protected role. Do not use them on a protected role; add filters with
`where()`, which keeps the tenant scope. SQL written by hand (`$arcano->database()`)
is not protected either: add `WHERE tenant_id = ?` yourself.

The `exists` and `unique` validation rules query the table without the tenant
scope: add the tenant column with `Rule::exists('orders', 'id')->where('tenant_id', ...)`.

Jobs dispatched inside a tenant can run in it: dispatch through `TenantJobDispatcher`,
which wraps the job in a `TenantJob` of the current tenant, and run the queue with
`TenantJobHandler`, which finds the tenant again by the `identifier()` the dispatcher
recorded and runs the job inside `ArcanoTenancy::run()`. Its second argument finds a
tenant by `identifier()`: pass the resolvers' `TenantRepository` only when the key they
look up is that identifier, and a callable otherwise (below, the resolvers look up the
subdomain and `identifier()` is the id). A tenant deleted before the job runs, or a lookup
that returns a tenant with another identifier, fails the job with
`TenantNotFoundException`; jobs dispatched outside a tenant are not wrapped. Keep
`identifier()` stable and never reuse it: pending jobs and the tenant cache are bound to
it. With a persistent queue, register `TenantJob` and the jobs it carries in the
`JobCodec`:

```php
use App\Jobs\SendInvoice;
use App\Models\Company;
use Nimbus\Jobs\InvokableJobHandler;
use Nimbus\Jobs\JobCodec;
use Nimbus\Jobs\JobDispatcher;
use Nimbus\Jobs\JobWorker;
use Nimbus\Tenancy\TenantJob;
use Nimbus\Tenancy\TenantJobDispatcher;
use Nimbus\Tenancy\TenantJobHandler;

$codec = new JobCodec([SendInvoice::class, TenantJob::class]);
$app->container()->instance(JobDispatcher::class, new TenantJobDispatcher($queue, $app->container(), $codec));
$worker = new JobWorker($queue, new TenantJobHandler(
    new InvokableJobHandler($app->container()),
    static fn (string $id): ?Company => $arcano->repository(Company::class)->findByPK((int) $id),
    $arcano,
    $codec,
));
```

`TenantCache` is a cache `Repository` whose keys, tags, locks and counters belong to the
current tenant; its `flush()` clears only that tenant. Bind it next to the central
`Repository`, not instead of it: the rate limiter uses the `Repository` binding before any
tenant is resolved, and `TenantCache` throws without a `TenantContext`:

```php
use Nimbus\Cache\Repository;
use Nimbus\Tenancy\TenantCache;

$app->container()->instance(Repository::class, new Repository($store));
$app->container()->instance(TenantCache::class, new TenantCache($store, $app->container()));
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
