# pushinbr/nimbus-permission

Roles and permissions with optional teams, Gate integration and route middleware for Nimbus.

Roles carry permissions; a subject (the principal identifier, `user:42`) gets roles and
direct permissions, globally or inside a team. A Gate `before()` hook lets a permission
authorize the ability of the same name, `role:`/`permission:` route middleware check them,
and the reads are cached per request and, with a shared cache repository, across workers.

## Start here

Install PAM first (`curl -fsSL https://push-in.github.io/pam/install.sh | sh`), then
add the package to a Nimbus application (Nimbus 0.8.1 or later):

```bash
pam composer require pushinbr/nimbus-permission
```

```php
$permissions->createRole('editor', permissions: ['posts.edit']);
$permissions->assignRole('user:42', 'editor');
$app->post('/posts', PostController::class)->auth()->middleware('permission:posts.edit');
```

Documentation: [docs/nimbus/permissoes.md](https://github.com/push-in/pam/blob/main/docs/nimbus/permissoes.md).

## Development

The package is developed in the [push-in/pam](https://github.com/push-in/pam)
monorepo (`packages/nimbus-permission`); `push-in/nimbus-permission` is a read-only split. Its
tests share the runtime stubs and fixtures of `packages/nimbus/tests`:

```bash
scripts/nimbus-package-test.sh nimbus-permission
```

## License

Apache-2.0. See [LICENSE](LICENSE).
