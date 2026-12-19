# pushinbr/nimbus-sentry

[Documentation](https://github.com/push-in/pam/blob/main/docs/nimbus/observabilidade.md)

Sentry exception reporting with worker-safe scopes for Nimbus.

Up to Nimbus 0.7 this code was part of `pushinbr/nimbus`. From 0.8 the core keeps
only the base framework and the extension points; the Sentry support lives
here, with the same namespaces, so an application only adds the package.

## Start here

Install PAM first (`curl -fsSL https://pamphp.com/install | sh`), then
add the package to a Nimbus application:

```bash
pam composer require pushinbr/nimbus-sentry sentry/sentry
```

```php
use Nimbus\Sentry\SentryReporter;

SentryReporter::fromEnvironment($app->container())?->install($app);
```

`sentry/sentry` (4.x) is only suggested by the package, but the reporter needs it:
without the SDK, or without `SENTRY_DSN`, `fromEnvironment()` returns `null` and
nothing is reported.

### What is sent

The error, its stack (file, line, function and the lines of code around it),
the method, the path without its query string, the route template
(`/orders/{id}`) and the PAM request id, plus what the application puts in
the scope. Not sent: query strings, bodies, cookies, headers, and the
arguments of the stack frames. PAM's runtime keeps those arguments in exception traces
(`zend.exception_ignore_args` is off), and the SDK would send them whatever
`send_default_pii` says, so the reporter drops them from every event of the
process. To choose yourself, set the SDK's `data_collection` option
(sentry/sentry 4.40 and later) in `\Sentry\init()`: the reporter then leaves
the frames as the SDK builds them.

### One scope per request

A PAM worker serves several requests at a time: a request waiting on I/O
(an `Http::` call) suspends its Fiber while the worker serves the others.
The reporter installs a hub in `SentrySdk` that gives each request its own
scope, copied from the worker's scope as boot left it (when the first request
started) and dropped when the request finishes. `\Sentry\configureScope()`,
`\Sentry\addBreadcrumb()` and the rest, called during a request (also from
Fibers it starts with `Pam\Async\async()`), change only that request's
scope, so a user, tag or breadcrumb of one request never reaches the error of
another one, in flight at the same time or later. Outside requests (boot,
commands, queue workers) the worker's scope applies. Requires
`sentry/sentry` 4.x.

Code that runs during a request but outside its Fiber, such as a
`new \Fiber` of its own or an event loop callback (Revolt, Amp), writes to
the worker's scope, not the request's. What it writes reaches no request's
error and is dropped once the worker has no request in flight. To add data
to a request's error, set it in the request's Fiber or in a Fiber it starts
with `Pam\Async\async()`. Configure the worker's scope at boot: changes
made after the first request reach no request.

Documentation: [docs/nimbus/observabilidade.md](https://github.com/push-in/pam/blob/main/docs/nimbus/observabilidade.md).

## Development

The package is developed in the [push-in/pam](https://github.com/push-in/pam)
monorepo (`packages/nimbus-sentry`); `push-in/nimbus-sentry` is a read-only split. Its
tests share the runtime stubs and fixtures of `packages/nimbus/tests`:

```bash
scripts/nimbus-package-test.sh nimbus-sentry
```

## License

Apache-2.0. See [LICENSE](LICENSE).
