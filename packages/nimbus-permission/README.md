# pushinbr/nimbus-permission

Roles and permissions with optional teams, Gate integration and route middleware for Nimbus.

Roles carry permissions; a subject (the principal identifier, `user:42`) gets roles and
direct permissions, globally or inside a team. A Gate `before()` hook lets a permission
authorize the ability of the same name, `role:`/`permission:` route middleware check them,
and the reads are cached per request and, with a shared cache repository, across workers.

## Start here

Install PAM first (`curl -fsSL https://pamphp.com/install | sh`), then
add the package to a Nimbus application (Nimbus 0.8.1 or later):

```bash
pam composer require pushinbr/nimbus-permission
```

Roles, permissions and assignments live in five tables (`permissions`, `roles`,
`role_has_permissions`, `model_has_roles`, `model_has_permissions`) that ship as a migration;
without them the first call fails with `no such table: roles`.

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

Then publish the migration into the application's migration
directory and run it, once, from a booted application: a setup script that boots the
application before its first `get()` (the providers bind the database and `Permissions` at
boot), or `pam exec bin/nimbus tinker`, which starts with a booted `$app`:

```php
use Nimbus\Database\ArcanoMigrationManager;
use Nimbus\Permission\PermissionTablesMigration;

$app = require __DIR__ . '/bootstrap/app.php'; // a setup script at the root; tinker has $app
$app->boot();

$migrations = $app->container()->get(ArcanoMigrationManager::class);
$migrations->publish('create_permission_tables', PermissionTablesMigration::class);
$migrations->migrate();
```

`publish()` writes the migration to the directory once (`null` when it is already there):
commit the file, and other environments only run `migrate()`.

`Permissions` is registered at boot: take it as a route or controller parameter, or from the
container of the booted application in a seeder, command or script:

```php
use Nimbus\Permission\Permissions;

$permissions = $app->container()->get(Permissions::class);
$permissions->createRole('editor', permissions: ['posts.edit']);
$permissions->assignRole('user:42', 'editor');
```

```php
// routes.php
use App\Controllers\PostController; // your controller

$router->post('posts', [PostController::class, 'store'])->auth()->middleware('permission:posts.edit');
```

A token principal counts only the roles its scope names: `role:admin`, `role:*` or `*`. A token
issued for `['orders:read']` does not pass `role:admin` because its owner is an admin; issue it
with `['orders:read', 'role:admin']` for that. The scope never grants a role the owner lacks, and
principals that are not tokens (sessions) keep every role.

Documentation: [docs/nimbus/permissoes.md](https://github.com/push-in/pam/blob/main/docs/nimbus/permissoes.md).

## Evaluated packages

Checked on Packagist (search `rbac`, `acl`, `role permission`) on 2026-12-02 before writing the package (downloads: total / last month).

None of the framework-agnostic libraries stores roles per subject or per team: they evaluate an
in-memory graph the application builds. What this package implements is that storage over Arcano,
its per-request and shared cache, and the Gate and middleware integration; the evaluation itself is
a set lookup.

| Package | Downloads | License | Latest | Decision |
| --- | --- | --- | --- | --- |
| `casbin/casbin` | 1.75M / 62k | Apache-2.0 | 4.6.2 (2026-11-16) | Not used. Its RBAC-with-domains model covers roles per team, but the enforcer loads the whole policy into memory and needs a storage adapter plus a watcher to invalidate other workers; here each check reads only the subject's rows (indexed) and caches them per request, and it adds `symfony/cache` and `symfony/expression-language`. |
| `laminas/laminas-permissions-rbac` | 4.2M / 171k | BSD-3-Clause | 3.9.0 (2026-11-15) | Not used. An in-memory role graph with no storage, subjects or teams; with flat roles its check is the set lookup the package already does, so it would add a dependency without behaviour. Worth revisiting if role inheritance is added. |
| `laminas/laminas-permissions-acl` | 16.8M / 847k | BSD-3-Clause | 2.19.0 (2026-11-15) | Not used. Resource/privilege ACL, also in memory and without storage; a different model from roles and permissions per subject. |
| `nette/security` | 10.6M | BSD-3-Clause or GPL | 3.2.8 (2026-11-18) | Not used. `Nette\Security\Permission` is an in-memory ACL (roles, resources, privileges) bundled with Nette's authenticator and identity; no storage, subjects or teams. |
| `spiral/security` | 7.1M | MIT | 3.19.0 (2026-11-30) | Not used. In-memory permission manager and rules tied to Spiral's actor/guard model; no storage or teams. |
| `symfony/security-acl` | 41.7M | MIT | 3.5.0 (2026-10-29) | Not used. Per-object ACL entries stored through Doctrine DBAL and Symfony Security; a different model and stack. |
| `silber/bouncer`, `santigarcor/laratrust` | 5.5M, 6.8M | MIT | — | Not usable: Eloquent-based. |
| `spatie/laravel-permission` | 141M / 10.9M | MIT | 8.5.2 (2026-11-30) | Not usable: requires `illuminate/database`, `illuminate/auth` and the Laravel container. Its table layout, team support and API names are the reference for this package. |

## Development

The package is developed in the [push-in/pam](https://github.com/push-in/pam)
monorepo (`packages/nimbus-permission`); `push-in/nimbus-permission` is a read-only split. Its
tests share the runtime stubs and fixtures of `packages/nimbus/tests`:

```bash
scripts/nimbus-package-test.sh nimbus-permission
```

## License

Apache-2.0. See [LICENSE](LICENSE).
