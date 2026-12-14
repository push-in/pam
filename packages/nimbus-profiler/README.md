# pushinbr/nimbus-profiler

[Documentation](https://github.com/push-in/pam/blob/main/docs/nimbus/observabilidade.md)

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
use Nimbus\Auth\Principal;
use Nimbus\Profiler\DebugPanel;

// bootstrap/app.php, after the ArcanoServiceProvider if the app has one (its queries are recorded too)
$debug = DebugPanel::register($app);

// The panel is closed until the application opens it, here to one account:
$app->gate()->define('viewDebugPanel', static fn (Principal $user): bool => $user->identifier() === 'user:1');
```

`/_debug` (HTML) and `/_debug/entries` (JSON) answer only when all three hold:

- `APP_ENV` (or `PAM_ENV`) is `local`, `development`, `dev` or `testing`, and `APP_DEBUG` is not
  `false`. Otherwise `register()` returns `null` and registers nothing (`/_debug` is a 404); its
  third argument, `enabled`, forces it on or off.
- The container has a `Nimbus\Auth\Authenticator` (the one your API authenticates with).
  Without it the panel answers 403 `The debug panel requires a bound Nimbus\Auth\Authenticator.`
- The signed-in principal passes the `viewDebugPanel` ability, as defined above.

Entries live in the worker's memory only (1,000 by default), and secrets in headers and bodies are
masked. Recording jobs, mails and outgoing HTTP calls:
[docs/nimbus/observabilidade.md](https://github.com/push-in/pam/blob/main/docs/nimbus/observabilidade.md#painel-de-debug).

Documentation: [docs/nimbus/observabilidade.md](https://github.com/push-in/pam/blob/main/docs/nimbus/observabilidade.md).

## Development

The package is developed in the [push-in/pam](https://github.com/push-in/pam)
monorepo (`packages/nimbus-profiler`); `push-in/nimbus-profiler` is a read-only split. Its
tests share the runtime stubs and fixtures of `packages/nimbus/tests`:

```bash
scripts/nimbus-package-test.sh nimbus-profiler
```

## License

Apache-2.0. See [LICENSE](LICENSE).
