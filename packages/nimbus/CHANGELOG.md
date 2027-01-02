# Changelog

All notable changes to Nimbus are documented here. Nimbus follows Semantic
Versioning; the 0.x line may still adjust public API between minor versions.

## 0.8.22 - 2026-12-30

### Security

- `ArcanoManager::firstOrCreate()`, `createOrFirst()` and `updateOrCreate()` accept only field
  names of the entity (and of its inheritance parents) as `$attributes` keys, plus relation
  names in `$values`, and throw `InvalidArgumentException` before any query for any other key. The keys reached `Select::where()` as identifiers, and the query
  builder kept a key with an expression (`id*0+(substr(secret,1,1)='S')`) as raw SQL: an app
  that passed request data whole as `$attributes` let the client read any column of the table
  one bit per request, and `updateOrCreate()` wrote `$values` into the row the client picked.
  A column name that differs from its field name (`owner_id` for `ownerId`) or a relation path
  (`owner.name`) is now refused too; use the field name.
  The values of `$attributes` must be a scalar, null, a date, an enum or a `Stringable` too,
  else the same exception is thrown before any query, without echoing the value: an array
  value was read as operator => operand, so a JSON body `{"email":{"like":"%"},"secret":{"like":"S%"}}`
  or a form field `secret[like]=S%` (which `RequestData::only()` lets through) picked the row
  and leaked a column one character per request, and a raw `Fragment` reached the SQL as is.
- `EntityFields::isSecretName()` recognizes the common names of PINs, one-time codes and
  wallet keys: `SECRET_NAME_PARTS` gains `passcode`, `pincode`,
  `pinhash`, `verificationcode`, `resetcode`, `onetimecode`, `twofactorcode`, `smscode`,
  `privkey`, `mnemonic`, `seedphrase`, `mfacode`, `authcode` (OAuth authorization codes),
  `backupcode` and `securitycode`; the new `SECRET_NAME_WORDS` matches `otp`, `totp`, `cvv` and
  `cvc` as whole words (`otpHash`, `sms_otp`, `totpCode`, `cardCvv`, but not `footprint`); and a name whose last word is `pin`
  (`walletPin`, not `pinColor`) matches too. `Session::flashInput()` leaves these fields out of
  the old input, which the session store keeps in clear text, and nimbus-audit and
  nimbus-admin, which share the rule, mask and hide them.
- New `EntityFields::isSecretCodeName()` and `CODE_NAMES`: whether the last words of a name
  spell a code that a number can hold (`otp`, `otpCode`, `smsCode`, `walletPin`,
  `email_verification_code`, `totpCode`, `backupCode`, `cardCvv`, `pinNumber`), so callers mask an integer there too. `otpAttempts` and
  `otpExpiresAt` are not code names.
- `AuthRoutes` answers `POST {path}/token/refresh` with `Cache-Control: no-store` and
  `Pragma: no-cache`, as RFC 6749 section 5.1 requires of token responses (CWE-525): a browser,
  proxy or CDN no longer keeps the new token pair.

### Added

- `Background::afterEachJob(Closure $reset)` runs `$reset` after every job of a `queue()`
  task and after every task, and `JobWorker::work()` takes it as `afterEach:`. A reset that
  throws is reported like a failing task and does not stop the others.
- Queued mail: `Mailer::queue()` and `Mailer::later($delay)`, also on
  `to()` (`PendingMail`), push a `Nimbus\Mail\SendQueuedMail` job instead of talking to the
  transport in the request; the job worker sends it with the container's `Mailer`. The whole
  message travels as JSON (headers of every type, Bcc included, text and HTML bodies with their
  charsets, attachments with name, type, disposition, Content-ID and transfer encoding), never
  `serialize()`, and is rebuilt into the same `Email`. A message that cannot be queued (no
  recipient, no body, a `setBody()` part, an `Email` subclass, over the 64 KiB job limit) fails
  in the caller. `later()` takes seconds, a `DateInterval` or a `DateTimeInterface`. The
  `Mailer` gets the dispatcher as a new optional constructor argument, through
  `fromEnvironment(jobs:)` or `withJobs()`. Register `SendQueuedMail` in the `JobCodec`.
- `MailFake` records queued mail with its delay instead of sending it: `queued()`,
  `assertQueued()`, `assertNotQueued()` and `assertNothingQueued()`, also on the `Mail` facade.
- `Nimbus\Cache\SharedTableCacheStore`: a cache store in a named PAM shared table
  (`Pam\Shared\Table`), so the workers of one `pam start` server share the cache without
  Redis: `remember()` computes once, `forget()` in one worker is seen by the others, and
  `add()` and `lock()` hold across workers. `add()` is atomic through
  the table's `incr()` (one increment returns 1), never read-then-write. Integers are table
  integers: every `increment()` adds through `incr()`, so concurrent increments, including
  the ones that create a counter, are never lost. It is also a `WindowCounter`, so the
  `RateLimiter`'s windows count through the same atomic path (a burst at the start of a
  window counts every hit); other values are serialized into a fixed `valueBytes`
  column (8 KiB by default, 8,192 rows); a larger value is not stored and logs a warning.
  Objects come back only for `allowedClasses`, as in `RedisCacheStore`. A full table drops
  expired entries, then the least recently written ones.
- `CACHE_STORE=shared` makes the `Cache` facade's default repository use it
  (`SharedTableCacheStore::orMemoryStore()`: a `MemoryStore` with a warning where the runtime
  has no shared tables). Other values keep the per-worker `MemoryStore`, as before.
- `StorageManager::registerLocal(string $name, string $root)` registers a local disk at run
  time, replacing a disk of that name, with the signed URLs of the storage routes like a
  configured local disk.
- Uploaded files: `FormData::file($request, 'avatar')` and
  `FormData::files($request)` return `Nimbus\Http\UploadedFile`s, read from the temporary files
  PAM's server streams a multipart body to (`$_FILES`) or from the file parts of a raw body (the
  test client, another server; up to 8 MiB, like the fields, and with PHP's
  `max_file_uploads`, `max_multipart_body_parts` and `max_input_nesting_level` limits). `photos[]` gives a list and
  `doc[front]` a map. `UploadedFile` has the client's name, media type and size, `isValid()` and
  `error`, `mediaType()` read from the content with `finfo` (a `.png` holding HTML is
  `text/html`), `contents()`, `stream()` and `store($disk, $directory)`, which writes under a
  random name with the extension of the detected type and returns the path; the client's name
  never reaches the path. `RequestData::file()` (dot notation) and `hasFile()` cover Laravel's
  `$request->file()`/`hasFile()`. `UploadedFile::fromContents()` builds one for tests.

### Changed

- Asking the container for `ArcanoMigrationManager` when `ArcanoServiceProvider` was registered
  without `migrations:` now says what is missing: "it needs the application's migration
  directory: pass migrations: to ArcanoServiceProvider in bootstrap/app.php, as in …". The
  message used to suggest binding the class or registering a provider, without naming the
  argument. Nothing is bound in that case, as before, so
  `RefreshDatabase` and `bin/nimbus migrate` behave the same.
- The README is down from 1,392 to 700 lines: the six longest sections (Arcano ORM, API
  authentication, queues and the scheduler, web, notifications, in-memory testing) moved
  unchanged to `docs/ARCANO.md`, `docs/AUTHENTICATION.md`, `docs/QUEUES.md`, `docs/WEB.md`,
  `docs/NOTIFICATIONS.md` and `docs/TESTING.md`, and the README keeps a short summary and a link
  for each.
- The README opens with a quick start that creates the project with `pam init` (API and `web`
  templates), and `pam composer require pushinbr/nimbus` moves to "Adding Nimbus to an existing
  app".

### Fixed

- The container gives an optional class or interface parameter its default when it has nothing
  to resolve it with: `?Tenant $tenant = null` in a handler on a route with
  `ResolveTenantMiddleware(required: false)` answered 500 (`Container entry Nimbus\Tenancy\Tenant
  is not bound and is not a class.`) on every request without a tenant, and a service with
  `?LoggerInterface $logger = null` could not be built without a logger bound. The default applies only when the type is not bound, not in the
  request scope and not a class the container can build; a nullable parameter without a default
  gets `null`. A concrete class with a `null` default is still built, and an error while building
  it still propagates.
- The distributed rate limiting example no longer keys `RateLimitMiddleware` by the raw
  `Authorization` header, which let a client pick a fresh bucket per request; it uses the default
  client-address key and points per-user limits to `auth()->throttle()`.
- `RequestMetrics` reads the worker id and `PAM_TASK_WORKER` while a request runs, not when it
  is constructed. Since PAM 2.2.43 forks the workers from a process that
  already booted the application, every worker wrote `nimbus_worker_resident_memory_bytes` under
  the pid of that process, so `nimbus_workers` stayed at 1 and the RSS panels showed whichever
  worker wrote last, and the ticks of a `--task-workers` worker were counted as HTTP requests in
  `http_server_request_duration_seconds`. Each worker now reports under its `PAM_WORKER_ID`, and
  a task worker reports its memory after each tick (without a request duration), so
  `nimbus_workers` matches `pam_cluster_workers`.
- `CacheSchedulerLock` and `DatabaseSchedulerLock` keep the lock or owner token of a key only
  until it expires. The Scheduler never releases its minute claims, so both kept every claim a
  process ever made: a task worker (`pam start --task-workers`) grew about 16 MiB a day with 20
  tasks due every minute. A long-lived worker now holds about an hour of
  claims per task, as `MemorySchedulerLock` already did. `release()` still frees only a lock the
  instance owns. New API: an optional trailing `$clock` parameter on
  `CacheSchedulerLock::__construct()` (seconds since the epoch, `time()` by default), as the other
  scheduler locks have.
- `MemorySchedulerLock` sweeps its expired claims at most once a minute instead of on every
  `acquire()`, as `DatabaseSchedulerLock` does and `CacheSchedulerLock` now does too.
  `Scheduler::runDue()` claims every due task in the same second, so each sweep walked all held
  claims once per task: with 500 tasks due every minute a tick spent about 0.2 s sweeping, and the
  last tasks of the minute started that late.
- A disk faked with `Nimbus\Testing\Storage::fake()` in an application that serves the storage
  routes signs download and upload URLs as the real local disk does, and those URLs reach the
  fake. `temporaryUrl()` on it threw
  `League\Flysystem\UnableToGenerateTemporaryUrl` ("No generator was configured"), so a handler
  that answers with a download link worked under `pam start` and answered 500 in its test.
  Without the storage routes, both methods still throw as before.
- `Nimbus\Testing\TestResponse::body()` returns what the client receives for a streamed
  response too, its chunks joined; it was an empty string, so `assertSee()` and `json()` never
  matched a streamed body (a storage download, `Response::stream()`).
- The tick of a PAM task worker (`pam start --task-workers`) no longer runs inside the request
  scope that `App::handle()` opens for every other request, so a job can open a container
  scope of its own: `ArcanoTenancy::run()` of nimbus-tenancy threw `LogicException: A Nimbus
  container scope is already active.` for every job there. A job now
  resolves `Request`, `Response` and other request-scoped entries under task workers as it
  already did in a standalone `Background::run()` worker: it cannot.
- Jobs end like requests: Arcano's identity map was never emptied between jobs, so a job got
  the entities the job before it loaded (in a standalone `Background::run()` worker, for its
  whole life). `ArcanoServiceProvider` now runs `ArcanoManager::releaseCurrentRequest()`, as
  `ArcanoLifecycleMiddleware` does after a request, after every job and every scheduler task:
  the identity map is emptied, a transaction the job left open is rolled back and the
  connection goes back to the pool.

## 0.8.21 - 2026-12-23

### Added

- `Nimbus\Jobs\InspectableQueue` (from push-in/pam#247): read access to a
  durable queue for dashboards and metrics. `counts($now)` returns a `QueueCounts` (pending,
  delayed, running, failed) and `jobs($state, $now, $limit)` lists up to 1,000 `QueuedJob`s of
  one `QueuedJobState` (`Pending`, `Delayed`, `Running`), oldest first, without reserving or
  changing them. A `QueuedJob` carries the job name, attempts, availability, lease and last
  failure class, never the payload. It extends `FailedJobRepository`. `DatabaseJobQueue`
  implements it with four `COUNT` queries and one bounded `SELECT` that reads only the first
  192 bytes of each payload. A reservation whose lease expired counts and lists as pending.
- `JobCodec::nameOf($encoded)`: the job name from the head of an encoded job, without decoding
  the payload or loading the job class; `null` for anything `encode()` did not write.

### Fixed

- The `unique` and `exists` validation rules, and `ArcanoPresenceVerifier`, refuse a table,
  column, id column or `where()` column with three dot-separated parts (`app.users.email`)
  instead of querying the wrong column. The query builder quotes only
  `table.column` and dropped the rest without an error. `users.email` and `connection.users`
  keep working.
- `PamHttpClient` documents `connectTo` as available from PAM 2.2.43; the 0.8.20 notes said
  2.2.42, which does not have it. On 2.2.42 `pinsAddresses()` is
  `false` and the fallback client is used, as before.

## 0.8.20 - 2026-12-22

### Security

- `Crypt::keyFromEnvironment()` and `Crypt::previousKeysFromEnvironment()` refuse a key shorter
  than 32 bytes (CWE-326). They only checked the `base64:` prefix, so `APP_KEY=base64:` gave an
  empty key and `base64:eA==` a one-byte key to every caller that did not check the length
  itself; the PAM socket broadcaster signed channel subscriptions with it (see
  `pushinbr/nimbus-broadcasting`). `Crypt`, `UrlSigner` and the cookie codec already refused such
  keys. The error says how long the key is and how to generate one
  (`echo "base64:$(head -c 32 /dev/urandom | base64)"`, or `Crypt::generateKey()`), never the key itself.

  **For applications:** `pam init` and `pam deploy:remote --init` write 32-byte keys, so nothing
  changes for them. An application whose `APP_KEY` or `APP_PREVIOUS_KEYS` holds a shorter key
  now gets that error where it used to get a weak key: generate a new key and keep the old
  one only if something encrypted or signed with it must still be read.
- The `unique` and `exists` validation rules refuse a table, column, id column or `where()`
  column that is not a plain identifier (letters, digits and `_`, up to three dot-separated
  parts), with an `InvalidArgumentException` before any query runs (CWE-89).
  The query builder quotes names but passes expressions through, so an application that built a
  string rule from request input, the Laravel habit `'unique:users,email,' . $id`, let a comma
  in `$id` put an SQL expression in the id column slot, and the outcome of the validation could
  leak columns of the matched row. Affected: 0.7.0 to 0.8.19. The same check covers
  `exists:table` with the column taken from a client-chosen key (`'meta.*'`) and the
  `ArcanoPresenceVerifier` for any other caller; the entity-class check no longer hands a rule's
  table name to the autoloaders unless it is shaped like a class name.

  **For applications:** rules with literal names keep working. A rule whose table or column was
  not an identifier now throws where it used to build SQL; build it with
  `Rule::unique($table, $column)->ignore($id)` and keep request values out of rule strings.
- `PamHttpClient` connects to a request's `resolve` addresses (the PAM client's `connectTo`, PAM
  2.2.42 and later), as `CurlHttpClient` does, instead of resolving the host again. On an older runtime it hands such a request to its fallback client, or
  without one resolves the host as before. `PamHttpClient::pinsAddresses()` tells whether the
  runtime can pin.

### Added

- Maintenance mode (from push-in/pam#247): `bin/nimbus down` writes a state
  file (`storage/framework/down`, or `NIMBUS_MAINTENANCE_FILE`) and `bin/nimbus up` removes it.
  `MaintenanceMiddleware`, registered first, then answers every request with 503
  (`ProblemCode::ServiceUnavailable`; `--status` picks another 4xx or 5xx), `Retry-After` from
  `--retry` and `Cache-Control: no-store`. `/health`, `/ready`, `/metrics` and `/metrics/*` stay
  up, and so do the `--allow` paths. With `--secret`, a request gets through with the
  `X-Maintenance-Bypass` header, or with the `nimbus_maintenance` cookie (`HttpOnly`,
  `SameSite=Lax`, `Secure` over HTTPS, 12 hours) that a visit to `/<secret>` sets. Only the
  SHA-256 of the secret is stored, the cookie carries an expiry and an HMAC, and every comparison
  uses `hash_equals`. The file is written under a temporary name and renamed into place, so a
  worker never reads half a state. Each persistent worker stats it at most once a second and
  parses it only when it changed (or while its mtime is still the current second, since two
  `down` in one second can produce the same inode, size and mtime), so `down` and `up` reach
  running workers without a reload. A state file that cannot be parsed still means maintenance.
  Register it with `MaintenanceMiddleware::fromEnvironment($root)`: `bin/nimbus` writes under the
  application root, whatever directory the server was started from. Guide: `docs/nimbus/manutencao.md`.
- `ProblemCode::ServiceUnavailable` (code `14`, type
  `https://pamphp.com/problems/service-unavailable/`). An exhaustive `match` over `ProblemCode`
  without a `default` arm needs the new case.

### Fixed

- An application that registers a service provider package discovery already registered gets one
  provider, configured as it asked: the explicit provider's `register()`
  runs after the discovered one, so its bindings win, and only it boots, in its position (the
  effect of Laravel's `dont-discover`). Before, both booted, and an observer or gate hook
  installed in `boot()` ran twice. `App::commands()` lists a command class once.
- A container resolution error names the class it was building
  (`Unable to resolve parameter $database for Nimbus\Permission\Permissions::__construct(): bind …
  or register and boot the service provider that binds it.`), not only `__construct()`.
- `IdempotencyMiddleware` treats the query string and the `Content-Type` as part of the request
  a key stands for. The fingerprint covered the method, the path and the
  body only, and `Request::$path` carries no query, so `POST /transfers?to=carol&amount=900`
  with the key of an earlier `POST /transfers?to=bob&amount=10` got the stored `201` of the
  first transfer, with `idempotency-replayed: true`, and the second transfer never ran. It now
  gets `409 Conflict` ("Idempotency-Key was reused with another request"), as
  draft-ietf-httpapi-idempotency-key-header §2.4 asks, and so does the same body sent with
  another content type. The query is compared in canonical order, so `?a=1&b=2` and `?b=2&a=1`
  still replay; the content type is compared without case or spaces around its parameters.

  **For applications:** nothing to change. Records stored by an earlier release keep replaying
  as before (method, path and body) until they expire, so retries in flight during the upgrade
  are not refused. A custom `IdempotencyStore` keeps working: the fingerprint is still an
  opaque string, now prefixed with `v2:`.

## 0.8.19 - 2026-12-16

### Fixed

- `JwtCodecTest` passes with firebase/php-jwt 7.3, which refuses an ES256/ES384 signature
  that is not the fixed-width `R || S` (RFC 7518, section 3.4) before Nimbus sees it. A re-encoded signature must now be refused or keep the original's
  `tokenIdentifier`, never get a new one. `JwtCodec` itself is unchanged.
- The package's own test suite passes on the PHP of PAM (`pam vendor/bin/phpunit`), as it does
  on a plain PHP. Under PAM the stand-ins of `tests/runtime.php` do not
  load, and 68 tests failed: they read members that only the stand-ins have
  (`Telemetry::$entries`, `Table::$available`), and the account routes shared one auth throttle
  in a process-wide PAM shared table. The tests now read the Telemetry records from the error
  log, and choose shared tables through an internal Nimbus seam.
- `bin/nimbus tinker` opens its prompt under PAM. PsySH forks its input
  loop when pcntl and posix exist, and the child calls `cli_set_process_title()`, which PAM's
  `embed` SAPI does not define, so the shell died before the first prompt with "Call to undefined
  function cli_set_process_title()". Without that function the shell now runs in-process
  (`usePcntl: false`); the new `Tinker::configuration()` returns the PsySH configuration.
- `bin/nimbus tinker --execute=<code>` and the `tinker --execute` console command print what the
  code prints. The output of `echo` or `print_r()` went to a buffer that
  nobody read, and a statement without a value printed `Psy\CodeCleaner\NoReturnValue`. Now the
  code's output comes first, then the value of the last expression, if there is one. The new
  `Tinker::execute($app, $code, $output)` does this for both entry points.

## 0.8.18 - 2026-12-16

### Added

- `SplitsDeliveries`: a notification channel whose payload holds independent deliveries splits
  it, and `Notifier::sendLater()` queues one `SendNotificationJob` per part, so a retry or a dead
  letter repeats only the part that failed. `send()` still delivers the
  whole payload.

## 0.8.17 - 2026-12-15

### Security

- `JwtCodec` identifies a JWT without `jti` by the hash of its signed `header.payload`
  instead of the whole token. The same signature has several encodings
  (non-zero padding bits in the last base64url character, characters outside the alphabet that
  firebase/php-jwt skipped, `s` and `n - s` in ES256/ES384), and each gave another
  `tokenIdentifier`: a revoked identity provider token was accepted again with its signature
  written another way. `verify()` now refuses segments outside the base64url alphabet.
  `BearerTokenAuthenticator` and `JwtAuthenticator` still honour revocations stored under the old
  identifier until they expire, for every encoding of the revoked token's signature; code that
  checks a `TokenRevocationStore` itself should revoke such tokens again.

## 0.8.16 - 2026-12-14

### Fixed

- `ArcanoMigrationManager::publish()` numbers the files it writes in the same second
  (`{timestamp}_0_…`, `_1_…`), so migrations published one after the other run in that order.
  Every call used to restart at `_0_`, and `migrate()` then ran same-second files in an
  arbitrary order: `add_webauthn_credential_kind` of nimbus-2fa, published right after
  `create_two_factor_tables` as its documentation says, ran first on a new database and failed
  (`Undefined column 'subject' in 'webauthn_credentials'`). Files published before this release
  keep their name: when two migrations of `database/migrations` share the timestamp and the
  `_0_` and one depends on the other, rename the later one to `_1_`.

## 0.8.15 - 2026-12-13

### Added

- `HttpRequest::withHeader($name, $value)` returns a copy with the header set (replacing the same
  name in any case) and every other field kept, `resolve` included. The header is validated like
  the constructor's (`InvalidArgumentException`). Decorators that add a header use it instead of
  rebuilding the request, which dropped the fields they did not copy.

## 0.8.14 - 2026-12-12

### Security

- `HttpRequest` refuses a method that is not an RFC 9110 token, a URL with a control character, a
  header name that is not a token and a header value with CR, LF or NUL
  (`InvalidArgumentException`). `CurlHttpClient` writes headers as given, so a line break in a value
  (a webhook event or a header built from outside data) added a header, or a body, the caller never
  set; `PamHttpClient` already refused CR and LF but sent NUL.

### Fixed

- `Notification::type()` of an anonymous class stops at the NUL of its name: it no longer carries
  the path of the file that declares it into the database channel or the webhook `Nimbus-Event`.

## 0.8.13 - 2026-12-11

### Fixed

- `FormRequest::dto()` no longer drops validated fields without an error. A parameter
  `$expiresInDays` also reads the validated key `expires_in_days` when `expiresInDays` is absent
  (the exact key still wins), and `#[Field('key')]` on a promoted parameter names the key. A class
  without constructor parameters gets its public, non-static properties filled, with the same
  rules. A readonly property there is refused with `InvalidArgumentException`, unless an empty
  constructor initialises it and the data has no key for it; a virtual property with only a `get`
  hook is left alone. The error for a missing required value names the keys it looked for.

## 0.8.12 - 2026-12-11

### Added

- `Nimbus\Console\Command` accepts Laravel's `protected $aliases = ['name', ...]`: other names
  the command answers to, listed next to its name.

### Fixed

- `bin/nimbus list` shows `migrate:status` and `migrate:rollback` again with symfony/console
  8.2, which collapses the commands below a registered command's name into that command's line.
  The migrate command is now named `migrate:run`, with `migrate` as its alias: `bin/nimbus
  migrate [--force]`, `Kernel::call('migrate')` and scheduled `migrate` tasks work as before.
- `DatabaseSchedulerLock` no longer grows `scheduler_locks` forever. The scheduler claims each
  minute of each task under its own key and never releases it, and `acquire()` only cleared the
  expired row of the key it tried, so every claim stayed (an `everyMinute()` task left 1,440 rows
  a day). At most once a minute per process, `acquire()` now clears the expired rows of every
  key, which keeps the table at about an hour of claims per task. Live locks are untouched.

## 0.8.11 - 2026-12-11

### Fixed

- `Nimbus\Testing\TestCase` pops the error handlers that booting the application pushed (as
  `pushinbr/nimbus-view` does for template warnings) after each test. PHPUnit 11 restores the
  handler stack it saw before every test and reported each such test as risky ("did not remove
  its own error handlers").

## 0.8.10 - 2026-12-10

### Fixed

- A route parameter typed `int`, `float`, `bool` or as a `BackedEnum` receives the segment converted, so `show(int $id)` works as it does in Laravel or Symfony. Before, the segment arrived as a string and the action failed with a `TypeError` (500) under `strict_types`. A segment the type does not accept answers 404 (`not-found` problem) without calling the action: `int` converts only its canonical form (`42`, `-7`, `0`; `+42`, `-0`, `042`, `1e3`, `0x1A` and values outside the `int` range do not), so two URLs never reach the same id while `can()` with a parameter name sees the raw segment, `float` follows `FILTER_VALIDATE_FLOAT`, `bool` follows `FILTER_VALIDATE_BOOL` (`1`/`true`/`on`/`yes` and `0`/`false`/`off`/`no`), and a segment with surrounding whitespace never converts. An enum resolves with `tryFrom()` on its backing value, unless `bindRoute()` or `RouteBindable` handles the class. `string`, `mixed`, untyped and union-typed parameters still receive the raw segment, and the conversion is planned once per action, with no reflection per request.

### Security

- The session's old input no longer keeps credentials in clear text. `Session::flashInput()`,
  which stores the form after a `ValidationException` (and nimbus-admin's edit forms), left out
  only top-level `password*` fields and `_token`: `current_password`, `new_password`,
  `user[password]`, `api_key` or `client_secret` went to the session store (file or `sessions`
  table) and back through `old()`. It now drops every field that `EntityFields::isSecretName()`
  marks, at any depth.

## 0.8.9 - 2026-12-10

### Fixed

- Multipart forms work on PAM's server. It streams a `multipart/form-data` body to disk and hands the request no raw body, only the fields in `$_POST` and the files in `$_FILES`. `Nimbus\Http\FormData` read only the body, so every multipart form came back empty: its hidden `_token` answered `419` (every upload form of the `web` template), `_method` was ignored, and `Input`, `FormRequest`, `RequestData` and the session's old input saw no fields. With an empty body, `FormData::parse()` now returns that request's `$_POST`. PAM saves and restores it around every fiber switch, so concurrent requests on a worker keep their own fields. A request that carries its raw body (the `TestClient`, another server) is still parsed from it, and `$_POST` is not read. `Input` and `FormRequest` no longer skip a form whose body is empty. Real-server check: `tests/nimbus/multipart-forms.sh` in the monorepo.

### Security

- `EntityFields::isSecretName()` and `EntityFields::SECRET_NAME_PARTS`: whether a property,
  column or key name contains a part that marks a credential (`accessToken`, `client_secret`,
  `api_key`, `smtpPassword`, `two_factor_recovery_codes`), in any spelling. It is now the single
  rule behind nimbus-admin's hidden fields, which showed such fields in clear, and nimbus-audit's
  masks. nimbus-admin and nimbus-audit need this release (`^0.8.9`).

## 0.8.8 - 2026-12-10

### Fixed

- An application whose routes require authentication (`auth()`, `can()`, an authenticated group or `AuthenticateMiddleware` by class) and that binds no `Nimbus\Auth\Authenticator` refuses to start serving: `App::listen()`, which `pam dev` and `pam start` run, throws a `LogicException` naming the routes and pointing at the authentication docs. Before, it served and every request to those routes answered `500` (`Container entry Nimbus\Auth\Authenticator is not bound`), with the cause only in the server log. `boot()` and `handle()` do not check, so tests that bind the authenticator after booting (`TestClient::actingAs()`) work as before; an `AuthenticateMiddleware` instance, which carries its own authenticator, needs no binding.

## 0.8.7 - 2026-12-10

### Security

- Problem documents point at `https://pamphp.com/problems/<slug>/`, one page per `ProblemCode` (`not-found`, `rate-limited`, `validation-failed`...). The former `type` ended in `/problems/<code>` on a domain the project never registered: it never resolved, and whoever registered it would have controlled the page that every Nimbus error response links to. `ProblemCode::TYPE_BASE`, `ProblemCode::slug()` and `ProblemCode::type()` build the URI in one place. Code that compares `type` as a string must change (see UPGRADE.md); `code` is unchanged.
- `HttpRequest` takes `resolve`, a list of IP addresses to connect to instead of resolving the URL host, so a
  channel can check the destination and connect to exactly what it checked (DNS pinning).
  `CurlHttpClient` applies it with `CURLOPT_RESOLVE` for that request only: the entry leaves curl's DNS cache on
  the next request. A pinned request opens a connection of its own and closes it after the response, since curl
  matches reusable connections by host name and port: it never runs over a connection made to other addresses,
  and no later request inherits its pin. The PAM and PSR-18 clients ignore it. `pushinbr/nimbus-notifications-webhook` 0.8.1 uses it against SSRF.
- `NotificationDeliveryException` takes an optional `status`, the HTTP status the endpoint answered, so a channel
  can keep it out of the message and still give it to the application's logs.

### Fixed

- `RateLimitMiddleware` answers 429 with `content-type: application/problem+json`, like 404, 405, 422 and 500, instead of `application/json`.
- `FormRequest` answers `422` with `body: The request body must be a JSON object.` when the body does not decode as JSON (a syntax error, invalid UTF-8, nesting deeper than 512), as `Input` already did. It answered `500` and logged two `error` lines ("Unhandled Nimbus exception" and the request), with `application/json`, `text/plain` or no `content-type`, so one unauthenticated request could inflate the 5xx metrics and the error log of any route that validates with a `FormRequest`, the skeleton's `POST /api/products` included.
- `FormRequest`, `Input` and the auth routes refuse a JSON list (`[1,2]`) with the same `422`. Before, a list passed as an object: `FormRequest` merged its numeric keys with the query string and `Input` reported each field as missing. An empty body, `{}` and `[]` still validate as an object without fields, and an object with numeric keys (`{"0":"a"}`) is an object, not a list.

## 0.8.6 - 2026-12-09

### Security

- `throttle()`, `rateLimit()`, `throttle:` and `RateLimiter::attempt()` count an attempt and decide on the count it got in one store operation, instead of checking the counter and counting in two. With `RedisCacheStore`, where every store call yields the request's Fiber, a concurrent burst passed the check before any attempt was counted: 30 concurrent logins against `throttle(3, 1)` ran the handler 30 times with one worker. They now run it 3 times, with one or eight workers and with 100 concurrent requests. A rejected attempt also counts, as in Laravel's `ThrottleRequestsWithRedis`, and `X-RateLimit-Remaining` reports the count each request got.
- `RateLimiter::increment()` no longer rewrites the counter with `put()` after the first hit, which could drop increments made in between. A window starts with the first hit and later hits never extend it.
- The count uses the new `Nimbus\Cache\WindowCounter` (`incrementWindow()`) and `Repository::incrementWindow()`, a fixed-window counter that creates and increments in one step. `MemoryStore` implements it; with a store that does not, `Repository` falls back to `add()` and `increment()`.
- Encrypted cookies (`CookieCodec::encrypt()`, `EncryptCookiesMiddleware`) bind the cookie name with an HMAC under a key derived from `APP_KEY` (`nimbus.cookie-name.v1`) instead of an unkeyed `sha256($name)`. `CookieCodec::fromEnvironment()` also encrypts them with keys derived from `APP_KEY` and `APP_PREVIOUS_KEYS` (`nimbus.cookie-encryption.v1`), apart from the application's own `Crypt`. Before, an application that returned `Crypt::encrypt()` of a value its user chose (an id in a URL, say) let that user build a valid encrypted cookie: `sha256('prefs') . 'role=admin'` came back as a `prefs` cookie worth `role=admin`. Laravel closed the same class in 6.18.35 and 7.22.4. Encrypted cookies written by earlier versions no longer decrypt and are dropped once: accepting them would keep the forgery open. The session and `XSRF-TOKEN` cookies are not encrypted, so nobody is logged out, and signed cookies keep their format. `CookieCodec` takes the raw `APP_PREVIOUS_KEYS` as an optional third argument, so cookies written before a key rotation still read; `fromEnvironment()` passes them.

### Fixed

- `IdempotencyMiddleware` reserves the `Idempotency-Key` while the first request runs. A repeat that arrives meanwhile gets `409 Conflict` with `Retry-After: 1` (draft-ietf-httpapi-idempotency-key-header) instead of running the handler again; repeats after it get the stored response. Until now every concurrent repeat ran the handler, even in a single worker whose handler waits on I/O. The reservation is a lease of `lockSeconds` (60 by default, a new constructor argument), and a handler that throws releases it so the next repeat runs. When the client disconnects, the runtime's cancellation leaves the key reserved until the lease ends, with no store call on that path: store I/O there would suspend the cancelled Fiber for good, holding a Redis connection.
- Anonymous `Idempotency-Key`s get their scope prefix like every other key, so an anonymous key can no longer address another scope's record or reservation. A repeat of an anonymous request stored before the upgrade runs once more.
- The reservation uses the new optional `Nimbus\Idempotency\IdempotencyLock` (`acquire()`, `release()`), an interface for idempotency stores that can reserve a key. `MemoryIdempotencyStore` implements it within its worker. A store without it keeps the unreserved behavior, and the middleware logs a warning when it is created.

## 0.8.5 - 2026-12-09

### Fixed

- The Arcano schema cache (`ArcanoSchemaCompiler`, `var/cache/arcano-schema.php`) records the installed versions of `pushinbr/arcano` and `pushinbr/nimbus`, the packages that generate the schema, and a cache written by other versions is compiled again, with or without `refresh`. An update of either package that changes the generated schema took effect only after `schema:clear`, or after an entity changed with `refresh`; until then the application kept the old schema without a warning. With arcano 0.2.12, `date` and `time` columns kept the old `datetime` rule, so their values still moved a day outside UTC. A cache written by 0.8.4 or older is compiled once. Before using a cache, Nimbus reads only its first two lines; without `refresh` it still scans no entity directory.
- When the cache directory refuses writes, the schema just compiled is used and a warning is logged, instead of failing the boot. `schema:clear` and `schema:cache` fail when they cannot delete or write the cache file; `schema:cache` used to report a cache it had not written.

## 0.8.4 - 2026-12-08

### Added

- `Nimbus\Database\EntityFields`: the column name of each field of an Arcano role (`columns()`, `column()`) and the floor of credential field names that nimbus-admin never shows or edits and nimbus-audit never records (`SECRETS`, `isSecret()`, `isSecretField()`). A field matches by its property or its column name, compared lowercase and without `_` or `-`, so `apiToken` and `api_token` are the same name.

## 0.8.3 - 2026-12-08

### Security

- Rate-limit keys group IPv6 addresses by prefix: the `AuthRoutes` throttle, the default key of `RateLimitMiddleware` and the per-client key of `throttle()` use `ClientIpResolver::rateLimitKey()` instead of the full address. A client that rotates addresses inside its own IPv6 network (a /64 has 2^64 of them) no longer gets a fresh limit for each address.
- When `MemoryRateLimitStore` or `SharedTableRateLimitStore` is full, a new key takes the place of the idle buckets and then of the least recently used ones, at least 1/64 of the store at a time. A warning is logged, at most once a minute and without client addresses, when buckets still in use are dropped. A full store used to answer 429 to every new client.

### Added

- `ClientIpResolver::rateLimitKey()` and the resolver's `ipv6Prefix` option (32 to 128 bits, 56 by default): the client as a rate-limit key, an IPv4 address as is and an IPv6 address as its network (`2001:db8:ab:cd00::/56`). IPv4 addresses written as IPv6 (`::ffff:192.0.2.1`, `64:ff9b::192.0.2.1`) count as the IPv4 address.

### Fixed

- `composer verify` failed on PHP 8.5 and later with three public API changes
  that did not exist (`Session::current()`, `Session::enter()`,
  `Translator::default()`). Reflection on PHP 8.5 reports `self` and `parent`
  as class names where PHP 8.4 reports the keywords. `bin/api-compat` now
  records a type naming the declaring class as `self` and `parent` as the
  parent class name on every PHP version, and reads baselines written either
  way. `api-surface.json` changes in one entry (`TaggedCache::tags()` returns
  `self`); the public API does not change.

## 0.8.2 - 2026-12-08

### Security

- `ArcanoManager::select()` did not apply the scope of a scoped role (`scopeRole()`, which
  `pushinbr/nimbus-tenancy` uses to protect tenant roles). The scope filtered `repository()`
  queries and relation loads, but not `select()`, the query API of the docs, nor the lookups of
  `firstOrCreate()`, `createOrFirst()` and `updateOrCreate()`, which go through it. Every
  `select()` of a scoped role now runs under its scope.

## 0.8.1 - 2026-12-02

Generic extension points for the auth packages (`pushinbr/nimbus-permission`,
`pushinbr/nimbus-2fa`, `pushinbr/nimbus-audit`). Additive: nothing changes for
applications that do not use them.

### Added

- `App::aliasMiddleware()` and `Routing\MiddlewareAliases`: route and group middleware written as `name:a,b` strings (`role:admin`), resolved through a factory per alias.
- `Database\EntityObserver`, `EntityChange` and `EntityChangeType` with `ArcanoManager::observe()`: observers see the entities written through `entityManager()` (created, updated with the changed fields, deleted) after each successful run, inside the caller's transaction.
- `AuthRoutes(extensions: [...])`: `AuthRouteExtension`s registered under the account path itself, besides the `$social` one under `/oauth`.

## 0.8.0 - 2026-12-02

Lean core: the optional integrations leave `pushinbr/nimbus` for their own
packages, with the same namespaces and class names. An application adds the
packages it uses (`composer require pushinbr/nimbus-x`) or `pushinbr/nimbus-full`
for everything; [UPGRADE.md](UPGRADE.md) lists the moves and the
`vendor/bin/nimbus-packages` check that finds them in an application.

### Moved (breaking)

| Code | Package |
| --- | --- |
| `Nimbus\Admin`, `resources/admin` | `pushinbr/nimbus-admin` |
| `Nimbus\Broadcasting`, `Nimbus\Testing\Broadcast`, `TestCase::fakeBroadcasts()` (now the `FakesBroadcasts` trait) | `pushinbr/nimbus-broadcasting` |
| `Nimbus\Notifications\Push` | `pushinbr/nimbus-notifications-push` |
| `Nimbus\Notifications\Webhook` | `pushinbr/nimbus-notifications-webhook` |
| `Nimbus\OpenApi`, `App::openApi()` (now `OpenApiGenerator::forApp($app)`) | `pushinbr/nimbus-openapi` |
| `Nimbus\Profiler` | `pushinbr/nimbus-profiler` |
| `Nimbus\Sentry` | `pushinbr/nimbus-sentry` |
| `Nimbus\Telemetry` | `pushinbr/nimbus-otel` |
| `Nimbus\Auth\OAuth`, `Nimbus\Redis\RedisOAuthStateStore` | `pushinbr/nimbus-socialite` |
| `Nimbus\View`, `view()`, `bin/nimbus-views` | `pushinbr/nimbus-view` |
| `Nimbus\Redis`, `Jobs\RedisJobQueue`, `Scheduling\RedisSchedulerLock` | `pushinbr/nimbus-redis` |
| `Nimbus\Tenancy`, `Middleware\ResolveTenantMiddleware`, `Database\ArcanoTenantScope`, `Database\ArcanoTenantMapper`, `ArcanoManager::protectTenant()` (now `ArcanoTenancy::protect()`) | `pushinbr/nimbus-tenancy` |

### Added

- Extension points the packages use, open to any package: `Events\EventHook` and
  `Events\EventHooks` (run after the listeners of every dispatched event),
  `Auth\AuthRouteExtension` (routes under `AuthRoutes`' `/oauth`), `App::router()`
  (read the route table), `ArcanoManager::scopeRole()` (scope and mapper of a role) and
  `ArcanoManager::container()`.
- `Notification::notRenderable()` is public, for channels in other packages.
- `benchmarks/boot.php`: boot time, memory and OPcache footprint of a worker.

### Changed

- `Notification` no longer declares `toPush()` and `toWebhook()`: the push and webhook
  channels call them when the notification defines them, as Laravel does.
- `AuthRoutes`' `$social` parameter takes any `AuthRouteExtension` (`SocialLogin` is one).
- The suggestions of `composer.json` point to the packages; `league/oauth2-client`,
  `open-telemetry/*`, `pusher/pusher-php-server` and `sentry/sentry` left the dev
  dependencies.

## 0.7.0 - 2026-11-24

Second round of fixes from the 2026-11-20 security audit.

### Security

- `AuthRoutes` throttles through a PAM shared table by default (the new
  `SharedTableRateLimitStore`), so every worker spends one budget and recycling a worker no longer
  resets it. Outside PAM it falls back to a per-process store and warns once in production (M4).
- `POST /auth/password/forgot` answers the same 202 whether or not the address exists, swallows
  transport errors and pads the response to `forgotPasswordMinimumMilliseconds` (250 ms). Unknown
  addresses do the same lookup and hashing work. `PasswordResets(queue: ...)` moves the whole
  lookup-and-send to a `SendPasswordResetLink` job that carries only the address (M5).
- **Breaking:** social login binds the OAuth state to the client that started it: the start route
  sets an HttpOnly, SameSite=Lax `nimbus_oauth_state` cookie and the callback refuses a state
  without it (login CSRF). `bindStateToClient: false` turns it off (M6).
- **Breaking:** e-mail verification tokens are bound to the address they were sent to; a link sent
  before the user changed the address no longer verifies the new one. Links sent before this
  release stop working; users request a new one (M7).
- Storage downloads carry `nosniff`, a sandboxing CSP and `Content-Disposition: attachment`,
  except passive types (`StorageRoutes::DEFAULT_INLINE_TYPES`). Uploads of HTML, SVG, XML or script
  types and extensions are refused with 415 unless `allowActiveContent: true`, and the declared
  `Content-Length` is checked before the body is read (M8).
- `ViewFactory::renderString()` keeps compiled sources in an LRU of 256 entries and documents that
  the source must be trusted (M9).
- `SecurityHeadersMiddleware` also sets its headers on error responses, honours
  `X-Forwarded-Proto` from `trustedProxies` (or with `trustForwardedProto: true`) for HSTS, and
  takes an optional `contentSecurityPolicy` (`DEFAULT_CSP`) that does not override a route's own (B5).
- `Redirect::back()` falls back when the referer path starts with `//` or `/\` (B6).
- `IdempotencyMiddleware` scopes keys by the authenticated principal (with the container) or the
  `Authorization` header (B7).
- Refresh token families have an absolute lifetime, `familyLifetimeSeconds` (30 days by default,
  `null` for none); families issued before this release keep rotating without it (B7).
- CSRF exceptions match whole path segments: `/webhooks*` matches `/webhooks` and `/webhooks/...`,
  no longer `/webhooksX` (B7).
- `Crypt` (and `CookieCodec::fromEnvironment()`) decrypt with `APP_PREVIOUS_KEYS`, so `APP_KEY`
  can be rotated without invalidating encrypted values (B7).
Productivity parity with Laravel. Every addition is optional: the production dependency set is
still `php` and `pushinbr/pam-contracts`.

### Added: gaps found porting a real Laravel application (#213 to #223)

- `Http\JsonEncoding` and `App::jsonEncoding()`: the `json_encode()` flags of every JSON body
  Nimbus writes (`JsonEncoding::LARAVEL` for the bytes of Laravel's `JsonResponse`;
  `JSON_UNESCAPED_UNICODE` stays the default). Actions may return arrays or `JsonSerializable`,
  answered as JSON with the status already set on the response (#213).
- `App::renderErrorsWith(Http\ErrorRenderer)`: one renderer for every `HttpException`, the router
  404/405, validation 422 and the 500 of unhandled exceptions without `onError()`;
  `ProblemDetailsRenderer` (default) and `LaravelErrorRenderer` (`{"message"}`, `{"message",
  "errors"}`, `Server Error`). The renderer is bound as `ErrorRenderer::class` (#214).
- `timezone` connection option, from `DB_TIMEZONE` or `APP_TIMEZONE` in
  `DatabaseConfig::fromEnvironment()`: the pgsql session `TimeZone` (set at connect), the mysql
  `time_zone`, and the zone the Arcano `datetime` typecast reads naive timestamps in (#215).
- `RateLimit\RateLimiter` and `RateLimit\Limit`: named limiters (`for('orders', fn ($request) =>
  Limit::perMinute(120)->by($id))`), fixed windows per second/minute/hour/day, `attempt()`,
  `hit()`, `tooManyAttempts()`, `availableIn()`, `clear()`; `ThrottleRequestsMiddleware` with
  `PendingRoute::rateLimit('name')`, `throttle(3, 1)`, the `throttle:name` and `throttle:3,1`
  aliases, the same on `RouteRegistrar`, and Laravel's `X-RateLimit-Limit`/`-Remaining`,
  `Retry-After` and `X-RateLimit-Reset` headers. Counters live in the bound cache repository (#216).
- `ArcanoManager::firstOrCreate()`, `updateOrCreate()` and `createOrFirst()`: race-safe under a
  unique index (the losing insert fails inside a savepoint and the winner's row is returned) (#217).
- `Cache::lock()`/`Repository::lock()` and `restoreLock()`: `Cache\Lock` with `get(fn)`,
  `block($seconds, fn)` (`LockTimeoutException`), `release()`, `forceRelease()` and owner tokens;
  `RedisLock` (`SET NX EX`, Lua compare-and-delete) for `RedisCacheStore`, `CacheLock` over `add()`
  for other stores. `Scheduling\CacheSchedulerLock` schedules over the same locks and
  `RedisSchedulerLock` now uses `RedisLock` (#218).
- `Http\RequestContext`: request-scoped values from middleware to actions (`put($account)` typed,
  `set('key', $value)` keyed). An instance in the request scope wins over a route segment of the
  same name when resolving an action parameter (#219).
- `bin/nimbus` on `symfony/console` (suggested): `migrate`, `migrate:status`, `migrate:rollback`,
  `db:seed`, `schema:cache`, `schema:clear`, `schedule:list` and `tinker` over
  `bootstrap/app.php` (#220); application commands as `Console\Command` with Laravel
  `$signature`/`handle()` injection, discovered in `app/Console/Commands` or registered with
  `App::commands()`; `Console\Kernel::call()`; `Schedule::command('name --flag')` (#221).
- `Validation\Validator` behind `FormRequest`: pipe-string rules, `nullable`, `sometimes`, `bail`,
  `required_if`/`_unless`/`_with`/`_without`, `numeric`, `date`, `date_format`, `after`/`before`,
  `min`/`max`/`between`/`size`, `in`/`not_in`, `regex`, `confirmed`, `url`, `uuid` and more,
  `exists`/`unique` over Arcano (`ArcanoPresenceVerifier`, `Rule::exists()`, `Rule::unique()->ignore()`),
  `Rule::in()`, dot paths and `items.*` wildcards, `messages()` and `attributes()`, with Laravel's
  English messages. The PHPStan extension reads pipe rules and `nullable` (#222).
- `packages/nimbus/.gitattributes` and `archive.exclude`: a Composer path repository with
  `symlink: false` no longer copies `vendor/`, `.build/` or `tests/` into the app (#223).

### Changed

- `FormRequest` validates the query string together with the body (the body wins), as Laravel;
  `integer`, `numeric` and `boolean` accept string values and `validated()` returns them cast.
  Non-implicit rules skip missing fields and empty strings, as in Laravel.
- `RateLimitMiddleware` stays the per-second token bucket; use `throttle()` for Laravel windows.

### Added

- `NativePostgresDriver` (opt-in, `DB_DRIVER=pam-pg`): Arcano's Postgres driver on the PAM runtime's
  native client (`pam_pg_*`). Statements are prepared once per session and run in one round trip,
  values are always bound, rows arrive as PHP arrays with pdo_pgsql's types, and `BEGIN` travels with
  the transaction's first statement. Outside PAM it falls back to PDO. Not the default: on
  nimbus-bench it matches PDO's CPU per request and is 3-5% below it in throughput.

- `Nimbus\Http\Client`: a fluent HTTP client (`Http::withToken()->timeout()->retry()->get()`,
  `asForm()`, `withBody()`, `baseUrl()`, `pool()`, `Response::throw()`/`json('a.b')`). Inside PAM
  it sends through `Pam\Http\Client`, suspending only the request Fiber, and pools run in sibling
  Fibers; elsewhere it uses `symfony/http-client` (suggested). Retry waits use `Pam\Async\delay()`.
- Test fakes with Laravel-style assertions, bound into the test's application by the
  `Nimbus\Testing` facades and `TestCase::fake*()` helpers: `Queue::fake()` (`Jobs\QueueFake`,
  `assertPushed`), `Event::fake()` (`Events\EventFake`, `assertDispatched`), `Mail::fake()`
  (`Mail\MailFake`, `assertSent`/`assertSentTo`), `Storage::fake()` (temporary local disk with
  `Disk::assertExists()`/`assertMissing()`), `Broadcast::fake()` and `Http::fake()` (URL pattern
  stubs, `Http::sequence()`, `assertSent`, `preventStrayRequests()`).
- `Mail\Mailer`: sends a `MailMessage` or a Symfony `Email` outside notifications
  (`$mailer->to($address)->send(...)`); `channel()` builds the notification mail channel over it.
- Queued event listeners: listeners implementing `Events\ShouldQueue` are pushed to the bound
  `JobDispatcher` as `CallQueuedListener` jobs (`$tries`, `$delay`, `shouldQueue()`).
- Broadcasting: events implementing `Broadcasting\ShouldBroadcast` (or `ShouldBroadcastNow`) go
  to public, private and presence channels through `BroadcastManager`, queued as `BroadcastEvent`
  jobs when a dispatcher is bound. Drivers for PAM's native WebSocket rooms
  (`PamSocketBroadcaster`), the Pusher protocol (`PusherBroadcaster` over
  `pusher/pusher-php-server`: Pusher, Soketi, Reverb) and Redis pub/sub (`RedisBroadcaster`).
  `BroadcastManager::channel()` authorizes subscriptions and `routes()` registers
  `POST /broadcasting/auth`.
- Cache: `Cache\Repository` (`get`, `put`, `add`, `remember`, `increment`, `pull`, `flush`) over
  `MemoryStore` or `Redis\RedisCacheStore`, with tags on every store
  (`Cache::tags(['products'])->put()`/`flush()`) and a static `Cache` facade.
- `bin/nimbus tinker`: a PsySH REPL (`psy/psysh`, suggested) with the booted application from
  `bootstrap/app.php` and `$app`, `$container`, `$arcano`, `$orm` in scope.
- `Profiler\DebugPanel`: a development panel recording requests, queries, exceptions, jobs, mails
  and outgoing HTTP calls per worker, at `/_debug`. Disabled unless `APP_ENV`/`PAM_ENV` is a
  development environment, and guarded by an `Authenticator` and the `viewDebugPanel` ability.
  `MemoryProfiler::currentToken()` exposes the token of the request being profiled.
- PHPStan extension (`phpstan/extension.neon`, registered for `phpstan/extension-installer`):
  `Container::get(Foo::class)` is a `Foo`, `ArcanoManager::repository()`/`select()` are generic
  over the entity, FormRequest `input()`/`validated()` are typed from `rules()`, and a rule checks
  route closure parameters against the path placeholders. `composer analyse` (level 9, in CI)
  covers the extension.
- `Http\RequestData`: Laravel-style input reads for ported code (`input()` with dot notation,
  `all()`, `has()`, `filled()`, `only()`, `bearerToken()`); body fields win over the query
  string. The `pushinbr/nimbus-rector` set rewrites `$request->input()` and friends to it.
- `Deprecation::trigger()` (internal): deprecation notices in the `symfony/deprecation-contracts`
  format, through `trigger_deprecation()` when installed (now suggested).
- `docs/VERSIONING.md`: semver scope, public API inventory, one-minor deprecation cycle and
  1.x LTS (security fixes for 18 months after 2.0); `UPGRADE.md` gains a template for majors.
- CI: `scripts/nimbus-bc-check.sh` runs `roave/backward-compatibility-check` against the newest
  tag of `push-in/nimbus` on every pull request that changes the package.
- `Nimbus\Health\HealthEndpoints`: `GET /health` (liveness, never checks dependencies) and
  `GET /ready` (readiness checks; 503 while the worker drains). `DrainState` reads PAM's
  `pam_draining()` and an optional `NIMBUS_DRAIN_FILE`; `Nimbus\Redis\RedisHealthCheck` pings
  Redis. A health check that throws now counts as unhealthy instead of failing the probe.
- `Nimbus\Metrics`: dependency-free Prometheus registry (counters, gauges, histograms,
  callback gauges). Inside a PAM cluster the series live in a shared table, so one scrape
  returns the totals of every worker. `RequestMetrics` records
  `http_server_request_duration_seconds` by method, route template and status, worker memory
  and count; `MetricsEndpoint` serves them at `/metrics/app` to private peers or a bearer token.
- `Nimbus\Telemetry\Telemetry`: one switch for metrics (`NIMBUS_METRICS=1`) and OpenTelemetry
  (an installed and configured `open-telemetry/sdk`): spans per request, database query, job
  (`job()`) and outgoing HTTP call (`httpClient()`, W3C `traceparent` injected), queue depth
  gauges (`queueDepth()`). Disabled parts install nothing.
- `Nimbus\Sentry\SentryReporter` and `SentryJobHandler` (`sentry/sentry`): reports 5xx
  failures and failed jobs, and restores the boot-time scope between requests so breadcrumbs,
  users and tags never leak from one request to the next.

### Changed

- Marked `@internal` and removed from `api-surface.json` (none is documented or reachable from
  a public signature): `CallableRequestHandler`, `ContainerMiddleware`, `ControllerHandler`,
  `HandlerResolver`, `Pipeline`, `PackageDiscovery`, `View\Compiler`, `View\CompiledTemplate`,
  `Validation\DtoHydrator`. The public surface is 333 symbols.

## 0.6.0 - 2026-11-21

Security hardening; requires `pushinbr/arcano` `^0.2.8`.

### Security

- `ClientIpResolver` takes the client from the right of `X-Forwarded-For`: the rightmost entry
  that is not a trusted proxy, instead of the leftmost entry the client writes itself. This closes
  a bypass of the auth route throttle by a forged header. Trusted proxies accept CIDR ranges;
  an entry that is neither an address nor a range throws at construction.
- **Breaking:** the bare `*` token scope no longer satisfies a Gate ability that has neither a
  definition nor a policy. Default tokens (`PersonalAccessTokens`, `RefreshTokens`, token pairs,
  social login) carry `*`, so any signed-in user passed undefined abilities such as `viewAdmin`.
  Explicit and namespace scopes (`products:write`, `products:*`) still do.
  `$app->gate()->wildcardScopesGrantUndefinedAbilities()` restores the old behaviour.
- **Breaking:** the admin panel answers 403 until the application defines `viewAdmin`
  (`$app->gate()->define('viewAdmin', ...)`) or registers a `before()` hook; a principal's own
  `can('viewAdmin')` is no longer enough.
- `ResponseCacheMiddleware` keys the default cache entry by the request's credentials
  (`Authorization` and `Cookie`) as well, so a cached response of one user is never served to
  another, and never stores responses that set a cookie, are `Cache-Control: private`, `no-store`
  or `no-cache`, or `Vary: *`.
- `VerifyCsrfTokenMiddleware` still skips requests with a bearer token, but such a request can
  then only be authenticated by the token: `SessionAuthenticator` ignores its session cookie. A
  cross-site request with an invented `Authorization: Bearer x` and the victim's cookie no longer
  acts as the victim. If the session already authenticated the request, the CSRF check runs.
- **Breaking:** `CorsMiddleware` throws when `'*'` is combined with `credentials: true`, which
  reflected any origin with credentials.
- **Breaking:** `PasswordResets` signs the user out everywhere on reset through the new `revoke:`
  list of `RevokesCredentials` (`RefreshTokens`, `PersonalAccessTokens` and the new
  `SessionRevocations`); constructing it with neither `revoke:` nor `afterReset:` throws
  (`revoke: []` opts out). Whoever had taken over the account used to stay signed in after the
  victim reset the password. `SessionAuthenticator` accepts a `SessionRevocations` and rejects
  sessions that logged in before the user's last revocation.

## 0.5.2 - 2026-11-19

### Changed

- Each route builds its middleware pipeline once per worker instead of on every request.

## 0.5.1 - 2026-11-19

### Changed

- `Paginator::paginate()` reads the page and the total with one statement when Arcano offers
  `Select::fetchPage()` (0.2.6+): the count is a scalar subquery column of the page query, so a
  numbered page costs one database round trip instead of two. The total is still a real `COUNT`;
  a page past the last row counts with its own statement.
- `ResourceCollection` builds its `data` list without a closure per item.
- Development and tests use `pushinbr/arcano` `^0.2.6` (page and count in one statement, cached insert plans, UTC hydration through `pam_native_utc_datetime()` on PAM).

## 0.5.0 - 2026-11-19

### Added

- Admin panel over Arcano (`Nimbus\Admin`): `Admin::panel($app, '/admin')` registers a dashboard and CRUD
  routes for `AdminResource` classes (or plain entity classes). Default `AdminField`s come from the
  compiled schema and `#[Column]` attributes (types, size, nullability, belongs-to selects) plus the Nimbus
  validation attributes on the entity; resources relabel, hide or add fields, scope the query, validate
  through an `Input` class and declare bulk `AdminAction`s. Search, filters, sorting, pagination, flash
  messages, `viewAdmin` and per-entity policy checks, CSRF, `en`/`pt_BR` texts, light/dark CSS without
  JavaScript dependencies; templates can be overridden by directory.
- CLI: `pam make:admin Product` creates `app/Admin/ProductAdmin.php`.

### Changed

- `ArcanoManager::select()` reuses a select prototype per role and connection (roles with scopes excluded); queries are only timed and logged while a query budget is active.
- Development and tests use `pushinbr/arcano` `^0.2.5` (compiled hydration, `COUNT(*)`, single-statement writes without BEGIN/COMMIT, cached `fetchOne`).

## 0.4.0 - 2026-11-19

### Added

- API authentication (`Nimbus\Auth`): `PersonalAccessTokens` (hashed, scoped, expiring, `last_used_at`,
  revoke one or all) with `PersonalAccessTokenAuthenticator`; rotating `RefreshTokens` with reuse detection
  that revokes the family, and `TokenPairIssuer` / `TokenPair` (OAuth 2 token response); `ChainAuthenticator`.
- `DatabaseTokenRevocationStore` and `Nimbus\Redis\RedisTokenRevocationStore` beside the memory store.
- `JwtCodec` and `JwtAuthenticator` on `firebase/php-jwt` (optional): HS256/384/512, RS256, ES256, EdDSA,
  JWKS and `CachedKeySet` key sets, abilities in the `scope` claim.
- Social login (`Nimbus\Auth\OAuth\SocialLogin`) on `league/oauth2-client` (optional): authorization URL
  with server-side state and PKCE, code exchange, an application `SocialUserResolver` and any
  `LoginTokenIssuer`; `MemoryOAuthStateStore`, `DatabaseOAuthStateStore`, `Nimbus\Redis\RedisOAuthStateStore`.
- Password reset and e-mail verification by API (`PasswordResets`, `EmailVerification`, `OneTimeTokens`,
  `AuthUser`, `AuthUserProvider`) with single-use hashed tokens mailed through Notifications, and
  `AuthRoutes` registering the reset, verification, refresh and social routes with per-IP throttling.
- `Gate` (`App::gate()`): `define()`, `policy()` resolved through the container, `before()` hooks,
  `allows()`, `denies()`, `authorize()` (401/403 problems); `can('update', 'product')` on routes and
  route groups authorizes the bound entity, and abilities without rules fall back to token abilities.
- `AuthTablesMigration`, `Abilities` (wildcards such as `products:*`), `Container::resolveRouteBinding()`.
- Web sessions (`Nimbus\Session`): `Session` (get/put/forget/pull, `flash()`, `now()`, `reflash()`,
  `flashInput()`/`old()`, `flashErrors()`/`errors()` as an `ErrorBag`, CSRF `token()`, `regenerate()`,
  `invalidate()`) on `MemorySessionStore`, `FileSessionStore`, `DatabaseSessionStore`
  (`SessionTablesMigration`) and `Nimbus\Redis\RedisSessionStore`; JSON payloads only, never
  `unserialize()`. `StartSessionMiddleware` keeps the session in the request scope (and
  `Session::current()` per fiber), writes it only when it existed or changed, prunes by lottery and turns
  a `ValidationException` on an HTML request into a redirect back with errors and old input.
- `VerifyCsrfTokenMiddleware`: 419 (`ProblemCode::CsrfTokenMismatch`) unless `_token`, `X-CSRF-TOKEN` or
  `X-XSRF-TOKEN` matches the session token; skips GET/HEAD/OPTIONS, bearer requests and `except` paths;
  sends the `XSRF-TOKEN` cookie.
- Cookies: `Cookie` (Set-Cookie with secure, HttpOnly and SameSite=Lax defaults), `RequestCookies`,
  the scoped `CookieJar`, `CookieCodec` (encrypt with `Crypt` or HMAC-sign, bound to the cookie name)
  and `EncryptCookiesMiddleware`.
- `SessionServiceProvider` (store, method override, cookies, session and CSRF middleware in order),
  `SessionAuthenticator` (web login that regenerates the session id, logout that invalidates it),
  `MethodOverrideMiddleware` (`_method` / `X-HTTP-Method-Override`), `Redirect` (`to()`, same-origin
  `back()`) and `FormData` (urlencoded, multipart text fields, JSON).
- `Nimbus\View`: a Blade-style template engine of its own for `*.nim.php` (`{{ }}` escaped, `{!! !!}`,
  `@if/@elseif/@else`, `@unless`, `@isset`, `@empty`, `@foreach` with `$loop`, `@forelse`, `@for`,
  `@while`, `@continue`/`@break`, `@auth`/`@guest`, `@can`/`@cannot`, `@csrf`, `@method`, `@error`,
  `@include`/`@includeIf`/`@includeWhen`, `@push`/`@prepend`/`@stack`, `@php`, `@extends`/`@section`/
  `@yield`/`@show`/`@parent`, `@props`, `@json`, `@class`, `@checked`/`@selected`/`@disabled`,
  `@lang`, `@verbatim`). Anonymous components in `components/` with `$attributes->merge()`, default and
  named slots (`<x-slot:footer>`), class components (`Component`, `App\Views` by default). Templates
  compile once per worker into closures that append to a string (no output buffering, fiber-safe), keep
  their source lines, and errors are `ViewException` with file and line.
- `ViewFactory`, `View` (a `Responsable`), `ViewServiceProvider`, `ViewChecker` and the
  `vendor/bin/nimbus-views check` command for CI; `view()` helper.
- Translation on `symfony/translation` (optional): `Translator` over `lang/{locale}/*.php` and
  `lang/{locale}.json` (`LangDirectoryLoader`), `:name`/`{name}`/`%name%` placeholders, plurals,
  fallback locales, `Accept-Language` negotiation; `LocaleMiddleware` sets the request's `Locale` from
  `?lang=`, the session or `Accept-Language`; `TranslationServiceProvider`; `__()`, `trans()`,
  `trans_choice()`, `old()` and `csrf_token()` helpers.
- `TestClient::post()`/`form()` (HTML forms), `withCookies()`, `withCookiesFrom()`;
  `TestResponse::cookies()`, `cookie()`, `assertSee()`, `assertDontSee()`, `assertRedirect()`.

### Changed

- `BearerTokenAuthenticator` accepts any `AccessTokenVerifier`; `HmacTokenCodec` implements it and
  `AccessTokenIssuer`.
- `TokenPrincipal::can()` honours namespace wildcards (`orders:*`).
- `Input` and `FormRequest` read urlencoded and multipart form bodies as well as JSON.
- `ArcanoManager::select()` clones one prototype per role and connection set, so repeated queries share
  the loader and Arcano's cached statement of their shape (roles with a scope still build a fresh select).
- The query monitor hooks the Arcano query log only when the first query budget starts; apps without
  `QueryBudgetMiddleware` no longer time and log every query.

## 0.3.0 - 2026-11-19

### Added
- `Storage`: named disks over league/flysystem v3 (local and S3, optional dependencies) with
  `StorageConfig::fromEnvironment()`, `StorageServiceProvider`, `App::storage()` and an
  injectable `Disk` (put, get, streams, exists, delete, size, mimeType, url, temporaryUrl).
- `Disk::temporaryUploadUrl()`: direct uploads by presigned S3 `PutObject`, or for local disks
  through opt-in signed `PUT {routes}/upload` and `GET {routes}/download` routes that enforce
  the signed size limit and content type.
- `UrlSigner` (HMAC-SHA256 with a key derived from `APP_KEY`, expiry, constant-time check) and
  `signed()` on routes and route groups.
- Problem codes `InvalidSignature`, `PayloadTooLarge` and `UnsupportedMediaType`.
- `Crypt::keyFromEnvironment()`.
- `RedisJobQueue`: a durable queue over `Nimbus\Redis\Connection`, with delayed jobs in a sorted set,
  lease-based reservations that return to the queue when a worker dies, and every transition in one
  Lua script; keys share a `{queue}` hash tag for Redis Cluster.
- `DatabaseJobQueue` over Arcano (`jobs` and `failed_jobs`, from `QueueTablesMigration`): reservations use
  `FOR UPDATE SKIP LOCKED` on Postgres and MySQL and a compare-and-swap update elsewhere.
- Failed-jobs store on both drivers (`FailedJobRepository`: `failed()`, `retryFailed()`, `forgetFailed()`);
  exhausted, dead-lettered and undecodable jobs land there with the exception class only.
- `RetryPolicy` and `ExponentialBackoff` (doubling delays with equal jitter); `JobWorker` takes one through
  `retryPolicy` and drains a bounded batch with `work()`. `InvokableJobHandler` runs a job's `handle()` with
  container injection.
- Scheduler (`Schedule`, `ScheduledTask`, `Scheduler`) on `dragonmantank/cron-expression`: `job()`, `call()`,
  `cron()`, `everyMinute()` to `monthlyOn()`, `dailyAt()`, `timezone()`, `withoutOverlapping()`. Each due
  minute is claimed through a `SchedulerLock` (`MemorySchedulerLock`, `RedisSchedulerLock`,
  `DatabaseSchedulerLock`), so a task runs once across workers and servers.
- `App::background()` (`Nimbus\Runtime\Background`): the scheduler and queue workers run on the ticks PAM
  sends to task workers (`--task-workers N`), without a system cron; `Background::run()` is the loop for a
  dedicated process.
- `ArcanoMigrationManager::publish()` copies a package migration into the application's migrations.
- `Nimbus\Testing\TestCase`: a PHPUnit base that boots a fresh application per test, with
  `getJson`/`postJson`/`putJson`/`patchJson`/`deleteJson`, `withHeaders`, `withToken`, `actingAs`
  (through the `Authenticator` contract), `seed()` and `assertDatabaseHas`/`Missing`/`Count`.
- `RefreshDatabase`: pending migrations, then one transaction per test shared by its requests and
  rolled back at the end.
- `TestResponse`: `assertOk`, `assertCreated`, `assertNoContent`, `assertNotFound`,
  `assertUnauthorized`, `assertForbidden`, `assertUnprocessableEntity`, `assertExactJson`,
  `assertJsonCount`, `assertJsonStructure`, `assertJsonMissingPath`, `assertJsonValidationErrors`,
  `assertJsonMissingValidationErrors`, `assertHeaderMissing`, `json($path)`, `dump()`;
  `assertJsonPath()` accepts a closure.
- `TestClient`: `getJson`, `putJson`, `patchJson`, `deleteJson`, `json()`, `withHeaders`,
  `withHeader`, `withToken`, `actingAs`; query strings in paths are parsed.
- `Nimbus\Database\Factory` (Faker-backed entity factories with `count`, `state`, `sequence`,
  `make`, `create`, `raw` and callbacks), `Seeder` and `SeederRunner`. `fakerphp/faker` is suggested.
- `Container::has()`.

### Changed
- `TestResponse::assertJson()` checks a subset of the payload; use `assertExactJson()` for the
  previous exact match.
- `TestResponse` failures are PHPUnit assertion failures when PHPUnit is loaded (they were
  `RuntimeException`, which remains the fallback).
- `TestClient::postJson()` payload is optional and sends `accept: application/json`.
- Notifications (`Nimbus\Notifications`): `Notification`, `Notifiable` with the `RoutesNotifications`
  trait, on-demand recipients, the `NotificationSender` channel registry and `Notifier::send()` /
  `sendLater()`, which queues one `SendNotificationJob` per recipient and channel through the
  existing `JobDispatcher`; `SendNotificationHandler` retries transient failures and dead-letters
  permanent ones.
- Mail channel on `symfony/mailer` (optional) with the `MailMessage` builder and
  `MAILER_DSN`/`MAIL_MAILER` configuration.
- Push channel: FCM HTTP v1 (service account RS256 assertion, access token cached per worker) and
  APNs (ES256 provider token, HTTP/2), with invalid-token callbacks.
- Database channel on Arcano with the `notifications` migration and `DatabaseNotifications`
  (list, unread count, mark read/unread, delete, prune).
- Webhook channel: JSON POST signed with `Nimbus-Signature: t=..,v1=..` (HMAC-SHA256) and
  `WebhookSignature::verify()` for receivers.
- `HttpClient` transport for push and webhooks: PAM runtime client, curl (HTTP/2) or any PSR-18 client.
- `Notifier::fake()` with `assertSentTo`, `assertNotSentTo`, `assertSentLaterTo`, `assertSentTimes`
  and `assertNothingSent`.

## 0.2.0 - 2026-11-19

### Added
- `Input`: typed requests validated from public properties and attributes (`Min`, `Max`, `Email`,
  `Url`, `Uuid`, `Regex`, `In`, `Field`), nested inputs, enums and dates; controllers and closures
  receive them already validated, and `Input::schema()` feeds the OpenAPI document.
- `Paginator::paginate()` (numbered pages) and `Paginator::cursor()` (keyset); `JsonResource::collection()`
  adds their `meta` and `links`.
- `auth()` and `can()` on routes and route groups.
- `docs()` serves `openapi.json` and an API reference page.
- Redis stores for rate limits, idempotency and response caching over a per-command pool.
- `AsyncPostgresDriver` (opt-in, `DB_ASYNC=true`): with ext-pgsql, Postgres queries suspend the
  request Fiber instead of the worker; an interrupted command closes the session instead of returning
  it to the pool. Blocking PDO stays the default, being faster for short queries. Requires
  `pushinbr/arcano` 0.2.3.
- `Hash` (Argon2id) and `Crypt` (sodium secretbox with `APP_KEY`).
- `Psr\Log\LoggerInterface` resolves to the PAM runtime structured log.

### Changed
- Each worker keeps its database connections open between requests and reuses the ORM.
- Closures declaring more than `($request, $response)` are resolved through the container.
- The container compiles parameter plans once per worker instead of reflecting per request.
- Route paths may omit the leading slash.

## 0.1.0 - 2026-11-19

Nimbus replaces `pushinbr/pam-http`, which stays frozen at 2.2.x.

### Added
- `routes.php`: `App::routes()` loads a routes file that receives the router as `$router`.
- `controller()` groups routes of one controller in a closure; each route names only the method.
- `resource()` registers index, store, show, update and destroy, and its closure adds extra
  routes bound to the same controller.

### Changed
- Package `pushinbr/pam-http` is now `pushinbr/nimbus`; namespace `Pam\Api\` is now `Nimbus\`
  and `Pam\App` is now `Nimbus\App`.
- Arcano is the only ORM; `QueryMonitor` and `DatabaseHealthCheck` read Arcano connections.

### Removed
- The third-party ORM integration and every `illuminate/*` dependency.
