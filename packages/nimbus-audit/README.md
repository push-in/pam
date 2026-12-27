# pushinbr/nimbus-audit

Activity and audit log of Arcano entity changes for Nimbus.

Entities that use the `Auditable` trait get an entry for each creation, update (changed
fields only, before and after) and deletion, with the authenticated principal as the causer;
secrets are never recorded and chosen fields can be excluded or masked. Manual entries,
queries by subject, causer or log, and retention pruning complete it. Writes join the
application's transaction through a savepoint and never break it.

## Start here

Install PAM first (`curl -fsSL https://pamphp.com/install | sh`), then
add the package to a Nimbus application (Nimbus 0.8.1 or later):

```bash
pam composer require pushinbr/nimbus-audit
```

The log is the `activity_log` table, which ships as a migration; without it the first entry
fails with `no such table: activity_log`.

Migrations need the application's database and migration directory, which come from the
`ArcanoServiceProvider` and its `migrations:` argument. A new application
(`pam init --template api`) registers neither: add it to `bootstrap/app.php`, before
`return $app;`. The connection is read from `DB_CONNECTION`, `DB_DATABASE` and the other
[database variables](https://github.com/push-in/pam/blob/main/docs/nimbus/banco.md):

```php
use Nimbus\Database\ArcanoServiceProvider;
use Nimbus\Database\DatabaseConfig;

$app->provider(new ArcanoServiceProvider(
    DatabaseConfig::fromEnvironment(),
    [], // the entity schema: none in a new application
    migrations: dirname(__DIR__) . '/database/migrations',
));
```

Then publish
the migration into the application's migration directory and run it, once, from a booted
application (a setup script, or `pam exec bin/nimbus tinker`, which starts with `$app`):

```php
use Nimbus\Audit\AuditTablesMigration;
use Nimbus\Database\ArcanoMigrationManager;

$migrations = $app->container()->get(ArcanoMigrationManager::class);
$migrations->publish('create_activity_log', AuditTablesMigration::class);
$migrations->migrate();
```

`publish()` writes the migration to the directory once (`null` when it is already there):
commit the file, and other environments only run `migrate()`.

Entities that use the `Auditable` trait are then logged on their own. Manual entries and
queries take the `AuditLog` the provider registers at boot (`activity()` is a namespaced
function):

```php
use Nimbus\Audit\AuditLog;

use function Nimbus\Audit\activity;

activity('billing')->performedOn($invoice)->withProperties(['total' => 1990])->log('Invoice sent');
$app->container()->get(AuditLog::class)->forSubject($invoice);
```

Manual entries follow the same secret rule: the value of a key whose name holds a credential
(`password`, `token`, `secret`, `apiKey`…), at any depth of the properties and inside JSON
text, is recorded as `***`, so `withProperties(['input' => $request->json()])` does not keep
a new password.

Documentation: [docs/nimbus/auditoria.md](https://github.com/push-in/pam/blob/main/docs/nimbus/auditoria.md).

## Evaluated packages

Checked on Packagist (search `audit log`, `activity log`) on 2026-12-02 before writing the package (downloads: total / last month). Every maintained option captures changes through a specific ORM's events (Doctrine, Eloquent, CakePHP); none works with Arcano.

| Package | Downloads | License | Latest | Decision |
| --- | --- | --- | --- | --- |
| `damienharper/auditor` | 3.8M / 187k | MIT | 5.0.0 (2026-11-27) | Not used. The core is framework-agnostic, but change capture and storage come from a provider, and the only maintained one is Doctrine's; an Arcano provider would be larger than this package, and its model is one audit table per audited entity instead of a single queryable log. |
| `data-dog/audit-bundle`, `damienharper/auditor-bundle` | 1.0M, 3.8M | MIT | 1.3.2, 8.0.0 | Not usable: Symfony bundles over Doctrine ORM events. |
| `lorenzo/audit-stash` | 0.6M | MIT | 4.2.2 (2026-01-23) | Not usable: CakePHP ORM behaviour. |
| `owen-it/laravel-auditing` | 46.5M / 2.5M | MIT | 14.0.7 (2026-10-28) | Not usable: requires `illuminate/database` (Eloquent events). Reference for exclusions and masking. |
| `spatie/laravel-activitylog` | 75.9M / 6.3M | MIT | 5.1.6 (2026-11-30) | Not usable: requires `illuminate/database`. Reference for the `activity_log` table and the `activity()` API. |

Arcano has no model events, so the change capture is the generic `ArcanoManager::observe()`
hook of the core (Nimbus 0.8.1); this package only formats and stores the entries.

## Development

The package is developed in the [push-in/pam](https://github.com/push-in/pam)
monorepo (`packages/nimbus-audit`); `push-in/nimbus-audit` is a read-only split. Its
tests share the runtime stubs and fixtures of `packages/nimbus/tests`:

```bash
scripts/nimbus-package-test.sh nimbus-audit
```

## License

Apache-2.0. See [LICENSE](LICENSE).
