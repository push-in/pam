# Nimbus

The API-first PHP framework for the PAM runtime: a Laravel-like application
structure, one routes file, the Arcano ORM, and persistent PAM workers.

**[Official documentation](https://github.com/push-in/nimbus#readme) ·
[PAM introduction](https://pamphp.com/introduction/) ·
[Upgrade guide](UPGRADE.md) · [Changelog](CHANGELOG.md) ·
[Architecture](docs/ARCHITECTURE.md) ·
[Report an issue](https://github.com/push-in/pam/issues)**

**Contents:** [Start here](#start-here) ·
[Adding Nimbus to an existing app](#adding-nimbus-to-an-existing-app) ·
[Core and packages](#core-and-packages) ·
[Arcano ORM (optional)](#arcano-orm-optional) · [Route groups](#route-groups) ·
[Container lifetimes](#container-lifetimes) · [Typed configuration](#typed-configuration) ·
[Validation and resources](#validation-and-resources) · [Quality gate](#quality-gate) ·
[Distributed rate limiting](#distributed-rate-limiting) ·
[Signed bearer tokens](#signed-bearer-tokens) · [API authentication](#api-authentication) ·
[File storage](#file-storage) · [Production building blocks](#production-building-blocks) ·
[Queues and the scheduler](#queues-and-the-scheduler) ·
[Web: sessions, CSRF, views and translation (optional)](#web-sessions-csrf-views-and-translation-optional) ·
[Notifications](#notifications) · [HTTP client](#http-client) ·
[Events, queued listeners and broadcasting](#events-queued-listeners-and-broadcasting) ·
[Cache and tags](#cache-and-tags) · [Tinker](#tinker) · [Debug panel](#debug-panel) ·
[Request lifecycle observers](#request-lifecycle-observers) ·
[OpenAPI and generated clients](#openapi-and-generated-clients) ·
[In-memory testing](#in-memory-testing) · [Recommended PAM workflow](#recommended-pam-workflow) ·
[API guide](#api-guide) · [Production checklist](#production-checklist) ·
[Troubleshooting](#troubleshooting) · [Documentation and support](#documentation-and-support)

## Start here

Nimbus runs on the PAM runtime; it is not a standalone server.
[Install PAM](https://pamphp.com/getting-started/installation/) first, then
create a project:

```bash
pam init my-api            # JSON API
pam init my-app --template web   # pages, login, sign-up
cd my-api && pam dev index.php
```

`pam init` has already run Composer install; the `web` template also writes
`.env` with a random `APP_KEY` and migrates SQLite in
`storage/database.sqlite`, so the first sign-up works right away. The API
answers on port 3000 (`PAM_PORT` changes it):

```bash
curl http://127.0.0.1:3000/api/ping
# {"message":"pong"}
```

`pam new` is the same command as `pam init`. `pam test` runs the tests that
come with the project, and the `Next` line that `pam init` prints lists the
steps left when you pass `--no-install`.

## Adding Nimbus to an existing app

In a PAM project that already exists, let PAM run Composer for you:

```bash
pam composer require pushinbr/nimbus
```

Routes live in one file, `routes.php`, which receives the router as `$router`:

```php
use App\Controllers\ProductController;
use Nimbus\RouteRegistrar;

$router->get('ping', fn ($request, $response) => $response->json(['pong' => true]));

$router->controller(ProductController::class, function (RouteRegistrar $router): void {
    $router->get('products', 'index');
    $router->get('products/{product}', 'show');
    $router->post('products', 'store');
});

// index, store, show, update and destroy, plus extras bound to the same controller
$router->resource('users', UserController::class, function (RouteRegistrar $users): void {
    $users->post('{user}/ban', 'ban');
});
```

```php
// index.php
$app = new Nimbus\App();
$app->routes(__DIR__ . '/routes.php');
$app->listen(3000);
```

`pam composer create-project pushinbr/nimbus-skeleton my-api` creates the
larger [skeleton](https://github.com/push-in/pam/blob/main/packages/skeleton/README.md)
instead, with Arcano, a products slice, health checks and a production
Dockerfile.

## Core and packages

`pushinbr/nimbus` is the core: HTTP, routing, container, configuration,
validation, authentication and authorization, the Arcano integration, cache,
jobs and scheduler, events, mail and database notifications, sessions,
storage, translation and testing. Since 0.8 the optional integrations are
separate packages with the same namespaces; add the ones the application uses:

| Package | Contents |
| --- | --- |
| `pushinbr/nimbus-admin` | `Nimbus\Admin`: admin panel over Arcano entities |
| `pushinbr/nimbus-broadcasting` | `Nimbus\Broadcasting`: PAM socket, Pusher and Redis broadcasting |
| `pushinbr/nimbus-notifications-push` | `Nimbus\Notifications\Push`: APNs and FCM channel |
| `pushinbr/nimbus-notifications-webhook` | `Nimbus\Notifications\Webhook`: signed webhook channel |
| `pushinbr/nimbus-openapi` | `Nimbus\OpenApi`: OpenAPI document, `/docs`, typed clients |
| `pushinbr/nimbus-otel` | `Nimbus\Telemetry`: metrics and OpenTelemetry |
| `pushinbr/nimbus-profiler` | `Nimbus\Profiler`: profiler and debug panel |
| `pushinbr/nimbus-redis` | `Nimbus\Redis` and the Redis cache, session, lock, queue and rate limit drivers |
| `pushinbr/nimbus-sentry` | `Nimbus\Sentry`: exception reporting |
| `pushinbr/nimbus-socialite` | `Nimbus\Auth\OAuth`: social login |
| `pushinbr/nimbus-tenancy` | `Nimbus\Tenancy`: tenant resolution and Arcano tenant scopes |
| `pushinbr/nimbus-view` | `Nimbus\View`: `*.nim.php` templates and `view()` |
| `pushinbr/nimbus-permission` | `Nimbus\Permission`: roles, permissions, teams, `role:`/`permission:` middleware |
| `pushinbr/nimbus-2fa` | `Nimbus\TwoFactor`: TOTP, recovery codes, passkeys and the login challenge |
| `pushinbr/nimbus-audit` | `Nimbus\Audit`: activity log of entity changes and manual entries |
| `pushinbr/nimbus-full` | the core and every package above |

`vendor/bin/nimbus-packages` (from `pushinbr/nimbus-rector`) lists the packages an
application's code needs; see [UPGRADE.md](UPGRADE.md).

Standalone routes keep `[Controller::class, 'method']`; `where()`, `name()` and
`middleware()` chain on any route.

Controllers are resolved through the container. Both constructor dependencies
and action parameters are injected:

```php
final readonly class LoginController
{
    public function __construct(private LoginService $login) {}

    public function onLogin(LoginRequest $request): AuthResource
    {
        return new AuthResource($this->login->handle($request->validated()));
    }
}
```

## Arcano ORM (optional)

Arcano is the PAM data mapper, derived from Cycle ORM: attribute entities,
relations, an identity map, migrations and SQLite, MySQL, PostgreSQL and SQL
Server drivers. Install it (`pam composer require pushinbr/arcano`) when the
application needs a database; the guide is [docs/ARCANO.md](docs/ARCANO.md).

## Route groups

```php
$app->prefix('/api/v1')
    ->middleware(Authenticate::class)
    ->group(function (RouteRegistrar $routes): void {
        $routes->apiResource('/users', UserController::class);
        $routes->post('/login', [LoginController::class, 'onLogin']);
    });
```

Global, group and route middleware use the same PAM middleware contract.

`head()` and `options()` are available on both `App` and `RouteRegistrar`.
When no explicit `OPTIONS` route exists, PAM returns `204` with a deterministic
`Allow` header; every `GET` route automatically advertises and matches `HEAD`.
PAM suppresses the final `HEAD` body after middleware and error handling while
preserving its status and headers. An explicit `OPTIONS` or `HEAD` handler
always takes precedence.

Router configuration is bounded before the application freezes: 10,000 routes
by default (configurable up to 100,000), 2 KiB paths, 128 segments, 32 route
parameters and 512-byte custom constraints. Compiled patterns carry PCRE match
and depth budgets, and oversized untrusted request paths bypass PCRE entirely.

## Container lifetimes

```php
$app->container()->bind(UserRepository::class, DatabaseUserRepository::class);
$app->container()->singleton(Cache::class, RedisCache::class);
$app->container()->scoped(CurrentUser::class);
```

`scoped` values are created once per request and discarded even when the
handler throws. This boundary is essential for PAM's persistent workers.

## Typed configuration

Define configuration once and fail during boot when required environment is
missing or malformed:

```php
$config = Configuration::fromEnvironment([
    new ConfigDefinition('app.port', 'PAM_PORT', ConfigType::Integer),
    new ConfigDefinition('auth.secret', 'AUTH_SECRET', sensitive: true),
]);

$port = $config->integer('app.port');
```

Supported types are represented by the sequential integer-backed `ConfigType`
enum. Diagnostics should use `$config->redacted()`, which deterministically
masks sensitive values. Validation errors name the variable and expected type
without including its supplied value.

## Validation and resources

```php
final class LoginRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email'],
            'type' => ['required', Rule::enum(UserType::class)],
        ];
    }
}

enum UserType: int
{
    case Regular = 1;
    case Administrator = 2;
}
```

Return a `JsonResource` from a handler to receive a consistent `data` envelope.
Validation failures use Problem Details with stable sequential integer codes.

### Problem Details

Routing failures, `HttpException` instances and unexpected exceptions use one
safe Problem Details envelope with `application/problem+json`:

```json
{"type":"https://pamphp.com/problems/conflict/","title":"Version conflict.","status":409,"code":5}
```

Exception details may add domain fields but cannot replace `type`, `title`,
`status` or `code`. Unexpected exception messages are logged and never returned
to the client. `405` responses retain their deterministic `Allow` header and
use the sequential `MethodNotAllowed=9` problem code.

## Quality gate

```bash
composer install
composer verify
```

The verification gate runs PHPStan at level 9 and the PHPUnit suite on every
supported PHP version. It also compares all public classes, interfaces, enums,
methods, parameters, properties and constants against `api-surface.json`:

```bash
composer api:compat
```

The gate rejects unreviewed additions as baseline drift and rejects removed
symbols/members, signature changes, new interface methods, newly abstract/final
contracts and enum changes as incompatibilities. Run `bin/api-compat update`
after approving a compatible public addition. A breaking baseline update is
reserved for an intentional major version whose migration guide and changelog
are ready. Types are recorded the same way on every supported PHP version (a
type naming the declaring class as `self`, `parent` as the parent class name),
so the update writes the same baseline whichever version runs it.

The same reviewed baseline generates the complete
[public API reference](docs/PUBLIC-API.md). `composer verify` rejects stale
reference output; regenerate it only after explicitly accepting compatible API
additions:

```bash
composer docs:generate
```

### PHPStan extension

`phpstan/extension.neon` (registered for `phpstan/extension-installer`, or include
`vendor/pushinbr/nimbus/phpstan/extension.neon`) teaches PHPStan about Nimbus and Arcano:

- `$container->get(Foo::class)` is a `Foo`.
- `$arcano->repository(Product::class)` is `RepositoryInterface<Product>` and
  `$arcano->select(Product::class)` is `Select<Product>`, so fetched entities and their properties
  are typed.
- A FormRequest's `input('field')` and `validated()` are typed from its `rules()` (`required` +
  `integer` is `int`; an optional `string` is `string|null`; `validated()` is an array shape).
- Rule `nimbus.routeParameter`: a required scalar parameter of a route closure must match a
  `{placeholder}` of the path, and placeholders are strings (`nimbus.routeParameterType`).

See the [Nimbus design and delivery contract](docs/API-2.md) for the complete
15-track implementation plan and current delivery status.

## Distributed rate limiting

`RateLimitMiddleware` uses a bounded in-memory token bucket by default and
accepts any `RateLimitStore` for process-wide or distributed enforcement:

```php
$app->middleware(new RateLimitMiddleware(
    requestsPerSecond: 20,
    burst: 40,
    store: $redisRateLimitStore,
));
```

The middleware emits limit/remaining/retry headers and a Problem Details `429`
response. Without a `keyResolver`, the key is the client of `REMOTE_ADDR` through
`ClientIpResolver::rateLimitKey()`: the IPv4 address, or the /56 network of an
IPv6 address, since one IPv6 host usually holds a whole /64. Outside PAM, behind
proxies, key by a resolver that trusts only your proxy boundary:
`keyResolver: (new ClientIpResolver(['10.0.0.0/8']))->rateLimitKey(...)`.

Key by an identity you have verified: a global middleware runs before
authentication, so a raw header such as `Authorization` lets a client pick a
fresh bucket per request (and would put the token in the store's key names).
For a limit per user, put `->auth()->throttle(...)` on a route group: after
`auth()`, `throttle()` keys by the authenticated principal.

The default in-memory store keeps at most `maxBuckets` buckets (65,536). When it
is full, a new key drops the idle buckets and then the least recently used ones,
and a warning is logged, at most once a minute, when buckets still in use go.

## Signed bearer tokens

`HmacTokenCodec` provides a strict HS256 access-token foundation with bounded
token/payload sizes, constant-time signature and issuer/audience checks,
`iat`/`nbf`/`exp` validation, unique token IDs and abilities:

```php
$tokens = new HmacTokenCodec(
    secret: $secretFromYourSecretManager,
    issuer: 'https://auth.example.com',
    audience: 'orders-api',
);
$app->middleware(new AuthenticateMiddleware(
    new BearerTokenAuthenticator($tokens),
    $app->container(),
));
```

Set `keyIdentifier` on the active signing key and pass at most four retiring
keys through `verificationKeys` for bounded zero-downtime rotation. Unknown
`kid` values fail closed before claims are trusted. `BearerTokenAuthenticator`
also accepts a `TokenRevocationStore`; `MemoryTokenRevocationStore` is bounded
and intended for development/tests, while clustered applications should back
the contract with an atomic shared store.

Signing secrets must contain at least 32 bytes and must not be stored in source
control. Access tokens are capped at 24 hours; renew them with the rotating
[refresh tokens](docs/AUTHENTICATION.md#access-and-refresh-tokens) rather than
issuing long-lived access tokens.

## API authentication

Personal access tokens, access and refresh token pairs, JWT, social login,
password reset, e-mail verification, gates and policies; stored tokens are
SHA-256 hashes of 256-bit random secrets. See
[docs/AUTHENTICATION.md](docs/AUTHENTICATION.md).

## File storage

`Nimbus\Storage` puts named disks over [league/flysystem](https://flysystem.thephpleague.com)
v3. Nimbus does not require it: install `league/flysystem` for local disks and
`league/flysystem-aws-s3-v3` for S3 (also AWS-compatible stores such as MinIO and R2).

```php
$app->provider(new StorageServiceProvider(
    StorageConfig::fromEnvironment(),
    routes: '/files', // opt-in signed upload and download routes for local disks
));

$disk = $app->storage()->disk();           // FILESYSTEM_DISK, `local` by default
$disk->put('avatars/42.png', $bytes);
$disk->get('avatars/42.png');
$disk->url('avatars/42.png');               // STORAGE_URL / AWS_URL prefix, or the S3 object URL
$disk->temporaryUrl('invoices/7.pdf', 300); // download URL valid for 5 minutes
```

`StorageConfig::fromEnvironment()` defines `local` from `STORAGE_ROOT` (default `./storage`)
and `STORAGE_URL`, and `s3` when `AWS_BUCKET` is set (`AWS_DEFAULT_REGION`, `AWS_ENDPOINT`,
`AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_USE_PATH_STYLE_ENDPOINT`, `AWS_URL`).
`APP_URL` prefixes the signed routes. Pass an array of disks to the constructor for more,
or wrap any flysystem operator with `StorageManager::filesystem($name, $operator)`. A
`Disk` is injectable and resolves to the default disk; `Disk::filesystem()` exposes the
flysystem operator for listing, moving and visibility.

### Direct uploads

`temporaryUploadUrl()` returns a URL the client sends the file to with `PUT`, so the
upload does not pass through your handler:

```php
$app->post('/avatars', static fn (Disk $disk, Response $response): Response => $response->json([
    'upload' => $disk->temporaryUploadUrl('avatars/42.png', ttl: 600, maxBytes: 2_000_000, contentType: 'image/png'),
]));
```

On S3 the URL is a presigned `PutObject` from the AWS SDK; S3 binds the content type
but cannot cap the size of a presigned PUT, so check `Disk::size()` once the client
reports the upload. On local disks it points at `PUT {routes}/upload`, which answers
`413` above `maxBytes`, `415` for another content type and `403` for a tampered or
expired URL, then writes the body and answers `201` with `{disk, path, size}`. The
runtime buffers request bodies up to the `maxBodyBytes` listen option (2 MiB by
default); raise it for larger local uploads or use S3. `GET {routes}/download` streams
the file behind a local `temporaryUrl()`.

### Signed URLs

`UrlSigner` signs a path and its query with HMAC-SHA256 under a key derived from
`APP_KEY`; changing the path, any parameter or the expiry invalidates the signature,
which is compared in constant time. `signed()` guards a route or a group and answers
`403` with problem code `InvalidSignature`:

```php
$signer = $app->container()->get(UrlSigner::class);
$link = $signer->temporary('/reports/7', ttl: 3600, query: ['format' => 'csv']);

$app->get('/reports/{id}', ReportController::class)->signed();
```

## Production building blocks

Nimbus exposes small, replaceable contracts instead of choosing application
infrastructure:

- authenticators, principals and ability checks;
- idempotency and response-cache stores;
- request-scoped tenant resolution;
- transactions, events and bounded jobs;
- retry, circuit breakers and cooperative deadlines;
- normalized observations, health checks and scope diagnostics.

Shared production state belongs in atomic Redis/database/broker adapters. The
included memory stores are bounded and intended for development and tests.

`JobQueue` defines reservation leases, acknowledgement, delayed release and
dead-letter transitions for durable adapters. The bounded memory implementation
and `JobWorker` exercise the same at-least-once lifecycle in tests:

```php
$queue = new MemoryJobDispatcher();
$queue->dispatch(new SendInvoice($invoiceId), maximumAttempts: 3);

$worker = new JobWorker(
    $queue,
    static fn (object $job): JobOutcome => JobOutcome::Complete,
);
$worker->runOne();
```

Attempts increment when a lease is reserved. Expired leases can be reclaimed;
exceptions and explicit retry outcomes release the job with a bounded delay,
and exhausted jobs enter the dead-letter set. Only failure class names are
retained, never exception messages that may contain application data.

Cross-process adapters should encode only `SerializableJob` implementations
through `JobCodec`. The codec uses an explicit name-to-class allowlist, a
versioned JSON envelope, a 64 KiB size limit and a depth limit. It never accepts
PHP serialized objects or client-supplied class names.

## Queues and the scheduler

Durable Redis and database job queues with leases, retries and failed jobs, and a
cron-style scheduler, both running on PAM task workers with no system cron and no
extra process. See [docs/QUEUES.md](docs/QUEUES.md).

## Web: sessions, CSRF, views and translation (optional)

API apps need none of this. Cookies, sessions, CSRF, `*.nim.php` templates, translation
and the admin panel over Arcano entities for server-rendered pages: [docs/WEB.md](docs/WEB.md).

## Notifications

`Nimbus\Notifications` sends one `Notification` through the channels its `via()`
returns: `mail`, `push`, `database` and `webhook`, or channels of your own
(`NotificationChannel`). See [docs/NOTIFICATIONS.md](docs/NOTIFICATIONS.md).

## HTTP client

`Nimbus\Http\Client\Http` is a fluent client for outgoing HTTP calls. Inside the PAM runtime it
sends through `Pam\Http\Client`, so a request suspends only its request Fiber and the worker keeps
serving other requests; elsewhere (CLI, tests) it uses `symfony/http-client` (suggested).

```php
use Nimbus\Http\Client\Http;
use Nimbus\Http\Client\Pool;

$user = Http::withToken($token)
    ->timeout(5)
    ->retry(3, [100, 500])               // connection failures, 5xx and 429; throws when exhausted
    ->get('https://api.example.com/users/1', ['expand' => 'teams'])
    ->throw()                             // RequestException on 4xx/5xx
    ->json('data');

Http::asForm()->post('https://auth.example.com/token', ['grant_type' => 'client_credentials']);

$responses = Http::pool(fn (Pool $pool) => [
    $pool->as('orders')->get('https://api.example.com/orders'),
    $pool->as('stock')->with(fn ($request) => $request->withToken($other))->get('https://stock.example.com/'),
]);
```

Requests in a pool run in sibling Fibers inside PAM (`Pam\Async\async()`) and are multiplexed by
Symfony elsewhere; a pooled request that gets no response yields its `ConnectionException`.
`PendingRequest` is immutable, so a configured builder (`Http::baseUrl(...)->withToken(...)`) can be
kept in a service. Inject a `Factory` (or bind your own transport) instead of the facade when you
prefer constructor injection.

## Events, queued listeners and broadcasting

`SyncEventDispatcher` calls listeners in order. A listener class that implements
`Nimbus\Events\ShouldQueue` is pushed to the bound `Jobs\JobDispatcher` as a `CallQueuedListener`
job instead; optional `public int $tries`, `public int $delay` and `shouldQueue($event): bool` tune
it. The event must survive the queue: implement `SerializableJob`, or keep scalar, array and null
public properties that the constructor accepts by name. Register `CallQueuedListener` (and
`BroadcastEvent`) in the `JobCodec` and run them with `InvokableJobHandler($container)`; the
worker only calls listeners still registered for the event.

```php
$events = (new SyncEventDispatcher($container))
    ->listen(OrderShipped::class, SendShipmentEmail::class);   // implements ShouldQueue
$container->instance(EventDispatcher::class, $events);
```

An event that implements `Nimbus\Broadcasting\ShouldBroadcast` is also pushed to WebSocket
channels by the bound `BroadcastManager` (queued as a `BroadcastEvent` job when a dispatcher is
bound, immediately for `ShouldBroadcastNow`). `broadcastAs()`, `broadcastWith()` and
`broadcastWhen()` are optional; a public `$socket` property excludes the sender.

```php
final readonly class OrderStatusChanged implements ShouldBroadcast
{
    public function __construct(public int $orderId, public string $status) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('orders.' . $this->orderId)];
    }
}

$broadcasts = new BroadcastManager(PusherBroadcaster::fromEnvironment());
$container->instance(BroadcastManager::class, $broadcasts);
$broadcasts->channel('orders.{order}', fn (User $user, string $order) => $user->owns((int) $order));
$broadcasts->channel('room.{id}', fn (User $user, string $id) => ['name' => $user->name]); // presence
$broadcasts->routes($app);   // POST /broadcasting/auth, principal from the bound Authenticator
```

Drivers:

- `PamSocketBroadcaster`: PAM's native WebSocket server. A channel is a room; the auth route signs a
  private or presence subscription for the `socket_id`, and the socket's own connection joins the
  room with `broadcasting:subscribe` (`listen()` in the connection handler). Fan-out across workers
  and nodes comes from the socket server's Redis Streams or NATS adapter. Events sent from HTTP
  requests reach the sockets of the same worker from `pam` 2.2.30, and the other workers within
  `websocketAdapterPollMs` (100 ms by default) through the adapter.
- `PusherBroadcaster`: the Pusher protocol through `pusher/pusher-php-server` (suggested), for
  Pusher Channels or a compatible server (Soketi, Reverb) with pusher-js / Laravel Echo clients.
  `fromEnvironment()` reads `PUSHER_APP_ID`, `PUSHER_APP_KEY`, `PUSHER_APP_SECRET`, `PUSHER_HOST`,
  `PUSHER_PORT`, `PUSHER_SCHEME` and `PUSHER_APP_CLUSTER`.
- `RedisBroadcaster`: `PUBLISH` of `{"event", "data", "socket"}` on Redis pub/sub (Laravel Echo
  Server format) through a `Nimbus\Redis\Connection`.

## Cache and tags

`Nimbus\Cache\Repository` is the application cache over a `Store`: `MemoryStore` (per worker,
bounded), `SharedTableCacheStore` (one PAM shared table for every worker of a `pam start` server,
with atomic `add()` and locks; `CACHE_STORE=shared` makes it the facade's default) or
`Redis\RedisCacheStore` (across servers; integers as Redis integers, other values serialized;
objects restored only for the classes you allow). `Cache` is a static facade over the worker's
default repository (`Cache::useRepository()`).

```php
$cache = new Repository(new RedisCacheStore($redis));
$page = $cache->tags(['products'])->remember('page:1', 300, fn () => $products->page(1));
$cache->tags(['products'])->flush();        // only the keys stored with the products tag

Cache::tags(['users', "user:{$id}"])->put("profile:{$id}", $profile, 600);
```

Tags work on every store: each tag has a version kept in the store and a tagged key lives under the
versions of its tags, so flushing a tag makes its keys unreachable at once. Give tagged entries a
TTL so the orphaned values expire.

## Tinker

`pam bin/nimbus tinker` (installed as `vendor/bin/nimbus`) opens a PsySH shell (`psy/psysh`, suggested)
with the booted application in scope: `$app`, `$container` and, with Arcano, `$arcano` and `$orm`.
The application comes from `bootstrap/app.php` (or `app.php`), a file that returns the `App` (or a
closure building it) without calling `listen()`; pass `--bootstrap=path` for another file and
`--execute='code'` to run code non-interactively. It prints what the code prints, then the value of
the last expression (`var_export()` for a scalar, the type otherwise), or no value for a statement
such as `echo`. `Tinker::execute($app, $code, $output)` does the same from PHP.

```bash
pam vendor/bin/nimbus tinker
>>> $orm->getRepository(App\Models\Product::class)->findByPK(1)
```

## Debug panel

`Profiler\DebugPanel` is a development panel in the spirit of Laravel Telescope, built on the
`MemoryProfiler`. It records requests (with secrets masked), queries, exceptions, mails, jobs and
outgoing HTTP calls in a bounded in-memory ring per worker, each linked to its request, and serves
them at `/_debug` (HTML) and `/_debug/entries[?type=query&request=token]` (JSON).

```php
$debug = DebugPanel::register($app);                  // null unless APP_ENV/PAM_ENV is local, development, dev or testing
$app->gate()->define('viewDebugPanel', fn (User $user) => $user->isDeveloper);
$jobs = $debug?->jobs($jobs) ?? $jobs;                 // dispatched jobs
$handler = $debug?->jobHandler($handler) ?? $handler;  // processed and failed jobs
$mailer = $debug ? $mailer->withTransport($debug->mailTransport($mailer->transport())) : $mailer;
$debug?->recordHttpFacade();                           // Http:: calls
```

It is disabled in production by default (`APP_DEBUG=false` also disables it); the routes require an
`Auth\Authenticator` and the `viewDebugPanel` ability, which stays closed until the application
defines it. Queries are recorded when `ArcanoServiceProvider` is registered before the panel.

## Request lifecycle observers

Register a `RequestLifecycleObserver` with `$app->observe()` to build profilers,
traces and leak diagnostics around the complete request pipeline. Observers
start in registration order and finish in reverse order, receive the handled
failure when one occurred, and execute before the request scope is destroyed.
An observer cleanup failure is logged and cannot prevent later observers or
container cleanup from running.

`MemoryProfiler` is the bounded first PAM Lens collector. Enable it explicitly
with `ProfilerMode::Development` or `ProfilerMode::Testing` and register it as
an observer. It emits `X-Debug-Token` and stores only method, path, status,
duration, memory delta and failure class; request/response bodies and headers
are never retained. Disabled mode is the default and emits nothing.

## OpenAPI and generated clients

```php
$app->post('/users', [UserController::class, 'store'])
    ->name('users.store')
    ->summary('Create a user')
    ->tags(['Users'])
    ->input(StoreUserRequest::class)
    ->output(UserResource::class);

$contract = OpenApiGenerator::forApp($app, 'My API', '1.0.0'); // pushinbr/nimbus-openapi
$openapi = $contract->toJson();
$typescript = $contract->client(ClientLanguage::TypeScript);
$kotlin = $contract->client(ClientLanguage::Kotlin);
$swift = $contract->client(ClientLanguage::Swift);
```

`CompatibilityChecker` reports breaking path and operation removals using
sequential integer codes.

## In-memory testing

`Nimbus\Testing\TestCase` (PHPUnit) boots a fresh application per test and sends
requests to it in memory, with JSON assertions, `RefreshDatabase`, fakes,
factories and seeders. See [docs/TESTING.md](docs/TESTING.md).

Run `composer benchmark` for the standalone router benchmark. Its schema 1 JSON
reports warmed static and constrained-dynamic throughput, p50/p95/p99 latency,
peak memory and the exact regression budget. `composer verify` runs
`benchmark:check` with intentionally conservative ceilings to catch severe
regressions while avoiding hardware-specific marketing claims.

## Evaluated packages

Checked on Packagist on 2026-12-08 (downloads: total / last month).

| Package | Downloads | License | Latest | Decision |
| --- | --- | --- | --- | --- |
| `mlocati/ip-lib` | 9.5M / 683k | MIT | 1.22.3 (2026-11-27) | Not used: it covers the IPv6 network of rate-limit keys (`ClientIpResolver::rateLimitKey()`), but the core takes no runtime dependency for an `inet_pton` mask that `ClientIpResolver` already applies to trusted proxy ranges. |
| `darsyn/ip` | 2.3M / 56k | MIT | 6.1.0 (2026-11-20) | Not used, for the same reason. |
| `symfony/http-foundation` | 1.07B / 41.5M | MIT | 8.2.0 (2026-11-27) | Not used: `IpUtils::anonymize($ip, 0, 9)` gives the /56, in whole bytes only, but would add an HTTP stack to the core. |
| `s1lentium/iptools` | 7.4M / 179k | MIT | 1.2.0 (2022-08-17) | Not used: no release since 2022; needs ext-bcmath. |
| `rlanvin/php-ip` | 977k / 40k | MIT | 3.0.0 (2022-03-02) | Not used: no release since 2022; needs ext-gmp. |

## License

Free and open-source under the [Apache License 2.0](LICENSE). You may use,
modify, and distribute this package for any purpose, including commercially.

See [CONTRIBUTING.md](CONTRIBUTING.md) to contribute and [SECURITY.md](SECURITY.md)
for private vulnerability reporting.


## Recommended PAM workflow

Start new applications with `pam init my-api` ([Start here](#start-here)). In an existing PAM project, install the higher-level router with `pam composer require pushinbr/nimbus`; PAM runs Composer inside its private Embed SAPI.

Run `pam doctor` after dependency changes and before creating a release. The project remains a normal Composer project with a standard manifest, lockfile, PSR-4 autoloading, and `vendor/autoload.php`.

## API guide

| Surface | Use it for |
| --- | --- |
| `App` | Register routes, middleware, providers, error boundaries, and the listener. |
| `Router` | Compile and match method/path routes with typed results. |
| `Pipeline` | Execute middleware and the destination handler in order. |
| `CorsMiddleware` | Apply explicit origin, method, and header policy. |
| `RateLimitMiddleware` | Apply bounded per-key request limits. |
| `SecurityHeadersMiddleware` | Set conservative browser security headers. |

Route parameters are available through `$request->route()`. A path that exists for another method produces 405 behavior; an unknown path produces 404 behavior. Register error handling with `onError()` and keep transport-level timeouts and request limits in the PAM listener options.

## Production checklist

- Keep request data and mutable state scoped to the current request.
- Test success, validation failure, exception, cancellation, and timeout paths.
- Configure explicit limits and avoid unbounded payloads, queues, or retained collections.
- Run `pam doctor`, `pam test`, and the relevant integration suite before release.
- Validate real dependencies and workload behavior; compatibility is not inferred from package installation alone.

## Troubleshooting

- **Class not found:** run `pam composer install`, verify PSR-4 configuration, and rerun `pam doctor`.
- **Behavior differs over the network:** reproduce with PAM's transport integration tests; in-memory execution does not model the socket boundary.
- **A dependency blocks a worker:** use PAM-native I/O, a compatible event loop, a process pool, or additional isolated workers.

## Documentation and support

- [PAM introduction](https://pamphp.com/introduction/)
- [Package ecosystem](https://pamphp.com/packages/overview/)
- [Runtime compatibility](https://pamphp.com/runtime/compatibility/)
- [Report an issue](https://github.com/push-in/pam/issues)

Report security vulnerabilities through GitHub private vulnerability reporting or the PAM security policy, not a public issue.
