# Upgrading Nimbus

## Compatibility policy

The full policy (what is public API, the one-minor deprecation cycle with
`@deprecated` and `Nimbus\Deprecation::trigger()`, and 18 months of security
fixes for 1.x after 2.0) is in [docs/VERSIONING.md](docs/VERSIONING.md).

- Patch releases fix defects without intentionally breaking public contracts.
- Minor releases add compatible public API and may deprecate existing API.
- Major releases may remove APIs only after the documented deprecation window.
- Classes and methods marked `@internal` are excluded from the public BC
  promise but remain covered by tests for the release that contains them.

`composer api:compat` compares the reflection-derived public surface against
`api-surface.json`. Unreviewed additions fail as baseline drift; breaking
symbol, member, signature, inheritance, interface and enum changes fail as
incompatibilities. All results use sequential integer change codes. Refresh the
baseline after approving compatible additions. Refreshing it for a breaking
change is allowed only on an intentional major-version branch after documenting
every reported break; normal `composer verify` never regenerates it.
`scripts/nimbus-bc-check.sh` runs `roave/backward-compatibility-check` against
the last released tag as a second, independent check.

## From 0.8.6 to 0.8.7

**Problem `type` URIs moved to pamphp.com.** Every problem document (404, 405,
429, validation, 500 and every `HttpException`) now carries
`https://pamphp.com/problems/<slug>/`, one documentation page per code:
`validation-failed`, `unauthenticated`, `forbidden`, `not-found`, `conflict`,
`rate-limited`, `timeout`, `internal-error`, `method-not-allowed`,
`invalid-signature`, `payload-too-large`, `unsupported-media-type` and
`csrf-token-mismatch`. The former `type` ended in `/problems/<code>` on a domain
the project never registered: it never resolved, and whoever registered it
would control the page every Nimbus error links to.

- Clients that compare `code` need nothing. Code that compares `type` as a
  string must use the new value; build it with `ProblemCode::X->type()`
  (`ProblemCode::TYPE_BASE`, `ProblemCode::X->slug()` and a slash, the address
  the site serves without a redirect) instead of repeating the URL.
- `RateLimitMiddleware`'s 429 is now `application/problem+json`, like every
  other error, instead of `application/json`. Its body is unchanged apart from
  `type`.

## From 0.8.0 to 0.8.1

Additive release: nothing changes for applications that do not use the new extension
points. `composer update pushinbr/nimbus` is enough.

- `App::aliasMiddleware('name', fn (Container $c, array $args) => ...)` registers route
  middleware aliases written as `name:a,b`. A route middleware string that matches a
  registered alias is now resolved through it; class names and `throttle:` are unchanged.
- `ArcanoManager::observe(EntityObserver)`: once an observer is registered,
  `entityManager()` returns a `Database\ObservedEntityManager` (an `Arcano\ORM\EntityManager`
  subclass) that reports created, updated and deleted entities after each successful `run()`.
- `new AuthRoutes(extensions: [...])` registers `AuthRouteExtension`s under the account path.

New packages built on them: `pushinbr/nimbus-permission` (roles and permissions),
`pushinbr/nimbus-2fa` (TOTP, recovery codes, passkeys) and `pushinbr/nimbus-audit`
(activity log). `pushinbr/nimbus-full` 0.8.1 requires them.

## From 0.7 to 0.8

Nimbus 0.8 keeps only the base framework in `pushinbr/nimbus`. The optional
integrations moved to their own packages **with the same namespaces and class
names**: code that uses them keeps working once the package is required.

### 1. Find the packages the application needs

```bash
pam composer require --dev pushinbr/nimbus-rector
pam vendor/bin/nimbus-packages            # lists the packages the code uses and the missing ones
pam vendor/bin/nimbus-packages --write    # adds the missing ones to composer.json
pam composer update
```

Or require everything 0.7 had with one package and trim later:
`pam composer require pushinbr/nimbus-full`.

| If the application uses | Run |
| --- | --- |
| `Nimbus\Admin\*` (admin panel) | `pam composer require pushinbr/nimbus-admin` |
| `Nimbus\Broadcasting\*`, `Nimbus\Testing\Broadcast`, `fakeBroadcasts()` | `pam composer require pushinbr/nimbus-broadcasting` |
| `Nimbus\Notifications\Push\*` (APNs, FCM) | `pam composer require pushinbr/nimbus-notifications-push` |
| `Nimbus\Notifications\Webhook\*` | `pam composer require pushinbr/nimbus-notifications-webhook` |
| `Nimbus\OpenApi\*`, `$app->openApi()`, `$app->docs()` | `pam composer require pushinbr/nimbus-openapi` |
| `Nimbus\Profiler\*` (profiler, debug panel) | `pam composer require pushinbr/nimbus-profiler` |
| `Nimbus\Sentry\*` | `pam composer require pushinbr/nimbus-sentry` |
| `Nimbus\Telemetry\*` (metrics, OpenTelemetry) | `pam composer require pushinbr/nimbus-otel` |
| `Nimbus\Auth\OAuth\*` (social login), `RedisOAuthStateStore` | `pam composer require pushinbr/nimbus-socialite` |
| `Nimbus\View\*`, `view()`, `pam views:check` | `pam composer require pushinbr/nimbus-view` |
| `Nimbus\Redis\*`, `RedisJobQueue`, `RedisSchedulerLock` | `pam composer require pushinbr/nimbus-redis` |
| `Nimbus\Tenancy\*`, `ResolveTenantMiddleware`, `ArcanoTenantScope`, `protectTenant()` | `pam composer require pushinbr/nimbus-tenancy` |

### 2. Rewrite the four calls that changed

`pam vendor/bin/rector process` with `NimbusSetList::NIMBUS_08` (pushinbr/nimbus-rector 0.2)
does these rewrites:

| 0.7 | 0.8 |
| --- | --- |
| `$app->openApi($title, $version)` | `OpenApiGenerator::forApp($app, $title, $version)` |
| `$app->docs($path, $title, $version)` | `OpenApiDocs::register($app, $path, $title, $version)` |
| `$arcano->protectTenant($role, $column)` | `ArcanoTenancy::protect($arcano, $role, $column)` |
| `$this->fakeBroadcasts()` in a `Nimbus\Testing\TestCase` | `Broadcast::fake()`, or `use FakesBroadcasts;` |

### 3. Check the rest by hand

- Broadcasting runs through an event hook. With package discovery (`new App()`,
  the default) the `BroadcastingServiceProvider` of `pushinbr/nimbus-broadcasting`
  registers it. With `new App(discoverPackages: false)`, bind the manager with
  `BroadcastManager::install($app, $driver)` or register the provider.
- `Notification` no longer declares `toPush()` and `toWebhook()`. Notifications
  that define them keep working; the channels call them.
- `RequestMetrics`' third constructor parameter is now
  `?DurationRecorder $durationRecorder` (was the OpenTelemetry histogram
  `$otelDuration`); `Telemetry` passes an `OtelHistogramRecorder`.
- `AuthRoutes(social: ...)` takes any `Nimbus\Auth\AuthRouteExtension`;
  `SocialLogin` implements it.
- `bin/nimbus-views` is now `vendor/pushinbr/nimbus-view/bin/nimbus-views`;
  `pam views:check` finds either.

Requirements are unchanged: PHP >= 8.4, `pushinbr/pam-contracts` ^1.1,
`pushinbr/arcano` ^0.2.9 when used. Every package is versioned 0.8.x with the
core (see [docs/VERSIONING.md](docs/VERSIONING.md#packages)).

## Template for a major release

Copy this section to the top of the file when preparing `X.0.0`, fill every
row from the `Deprecated` sections of the `X-1.*` changelog entries and from
the BC report of `scripts/nimbus-bc-check.sh`, then delete rows that do not
apply. Each removed API needs a before/after snippet.

```markdown
## From A.x to X.0

Requirements: PHP >= ?, pushinbr/pam-contracts ^?, PAM runtime >= ?, pushinbr/arcano ^?.

Automated part: `pam vendor/bin/rector process` with `NimbusSetList::UPGRADE_X_0` (if shipped).

### Removed APIs

| Removed | Deprecated since | Replacement |
| --- | --- | --- |
| `Nimbus\Foo::bar()` | A.3 | `Nimbus\Foo::baz()` |

Before:

    $foo->bar($x);

After:

    $foo->baz($x);

### Changed behaviour

- What changed, who is affected, how to detect it (log line, test failure, status code).

### Changed defaults and environment variables

| Setting | Old default | New default |
| --- | --- | --- |

### Checklist

1. Run the test suite on the last A.x release with deprecation notices enabled
   and fix every `Since pushinbr/nimbus` notice.
2. `pam composer require pushinbr/nimbus:^X.0`.
3. Clear `var/cache` and rebuild the Arcano schema cache.
4. Run the test suite and `composer api:compat` of your own packages, if any.
```

## From pam-http 2.2 to Nimbus 0.1

1. `pam composer remove pushinbr/pam-http` and `pam composer require pushinbr/nimbus`.
2. Replace namespaces: `Pam\Api\` becomes `Nimbus\` and `Pam\App` becomes `Nimbus\App`.
   Runtime classes keep their names (`Pam\Http\Request`, `Pam\Http\Response`).
3. Move route declarations to `routes.php` and load it with `$app->routes(__DIR__ . '/routes.php')`.
4. Use Arcano for the database (`ArcanoServiceProvider`); there is no other ORM integration.
