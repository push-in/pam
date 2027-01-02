# Use PAM as the project console

PAM is the only global executable required by an application. Composer,
Artisan, PAM Native, PAM Desktop, formatters, analyzers, generators, and release
gates are reached through the same contextual command surface.

## Daily workflow

```bash
pam doctor --fix
pam support --output pam-support.json
pam dev
pam make:component ProfileCard
pam format
pam lint
pam test
pam release --check
pam package
```

PAM discovers the nearest `pam.json` while walking toward the filesystem root.
The integer `type` selects the implementation: `1` API, `2` Native, `3`
Laravel, `4` Desktop, and `5` raw runtime. Legacy discovery from
`pam-native.json`, `artisan`, or Composer remains available during migration.
A project without `pam.json` whose `composer.json` requires a bridge that
serves another framework from PAM workers (`pushinbr/pam-leaf`,
`pushinbr/pam-codeigniter` or `pushinbr/pam-symfony-runtime`) is a raw runtime
project: the bridge's commands run (`pam leaf:start`), and `pam doctor --fix`
writes its `pam.json` with `type` 5.

The walk stops at the first directory another user could have written: owned
by someone other than you or root, writable by others (a sticky `/tmp`
included), or writable by a group that is not yours. A project file in or
above that directory is ignored, and `pam` says why on stderr
(`pam: ignoring /tmp/pam.json: the project lookup stops at /tmp, which is
writable by other users (…)`), so a `pam.json` or `vendor/` another user
planted in `/tmp` never runs its commands as you. The registered commands of a
`pam.json` or `vendor/composer/installed.json` that others could write are
ignored the same way. The Composer lookups of `pam doctor` and of the
preload follow the same rule.

When you run `pam` on a project you trust that belongs to someone else, list
it in `PAM_TRUSTED_DIRS`: absolute paths separated by `:`, each one trusting
the directory and everything below it, compared by physical path (symlinks
resolved). `*` trusts every directory, like git's `safe.directory=*`. Relative
and empty entries are ignored. `pam` reads the variable from its own
environment only, never from the project's `pam.json`, `.env` or
`composer.json`, so a planted project cannot vouch for itself.

```bash
# root in a container, on a checkout owned by the host user
docker run -v "$PWD":/app -w /app -e PAM_TRUSTED_DIRS=/app my-image pam start public/index.php

# www-data running the checkout the deploy user owns
sudo -u www-data env PAM_TRUSTED_DIRS=/srv/app pam artisan queue:work
```

## Contextual commands

| Command | API/runtime | Laravel | PAM Native | Desktop |
| --- | --- | --- | --- | --- |
| `pam dev` | PHP hot reload | Laravel host | device hot reload | desktop host |
| `pam console` | app extension | Tinker | app extension | app extension |
| `pam make:*` | app extension | Artisan | screens/components/views | app extension |
| `pam format` | installed PHP formatter | Pint | PAM formatter | installed PHP formatter |
| `pam lint` | Composer/PHPStan | Composer/PHPStan | PAM formatter/PHPStan | Composer/PHPStan |
| `pam build` | production bundle | production bundle | release APK | desktop build |
| `pam package` | `tar.gz` + SHA-256 | `tar.gz` + SHA-256 | AAB + SHA-256 | desktop implementation |
| `pam diagnostics` | runtime snapshot | runtime snapshot | live Android/iOS Simulator snapshot | live development snapshot |
| `pam timeline snapshot.json` | Chrome/Perfetto timeline | Chrome/Perfetto timeline | Chrome/Perfetto timeline from bounded device events | Chrome/Perfetto counter sample from bounded host metrics |

`pam format` and `pam lint` check, when no path is given, the `sources` listed in
`pam.json`; without it, the existing PSR-4 directories of `composer.json`
(`autoload` and `autoload-dev`, for example `app/`, `database/` and `tests/` in
the API template); otherwise `src/` or `app/`.

When PHPStan is installed (`vendor/bin/phpstan`), `pam lint` runs it after the
formatter and `composer validate`. With a `phpstan.neon`, `phpstan.neon.dist`
or `phpstan.dist.neon`, the config alone decides what is analysed. Without
one, `pam lint` passes the template paths that exist (`app`, `bootstrap`,
`database`, `routes.php`, `src` and `tests`) at PHPStan's default level and
prints which; list `paths` in `phpstan.neon` to choose them.

`pam test` runs the `test` script of `composer.json` when the project declares
one, the convention of `composer test`. With runner arguments (`pam test
--filter UserTest`), `--pest` or `--phpunit`, or without a script, it runs Pest
or else PHPUnit from `vendor/` directly: Composer would append the arguments to
every command of a script written as a list. At the root of a product workspace
it runs the tests of `apps/server`, `apps/native` and `apps/desktop`, then the
contract test, as `pam release --check` does.

`pam dev` stops its PHP runtime on Ctrl+C, `SIGTERM` and `SIGHUP`. On Linux the
runtime also receives `SIGTERM` if the supervisor dies without stopping it, so it
never keeps the port as an orphan.

Explicit namespaces such as `pam mobile ...` and `pam desktop ...` are stable
advanced interfaces for CI and cross-project automation.

`pam top --json` streams one bounded, versioned NDJSON object per sample from the
control plane `/diagnostics` contract. This is the automation interface; the
default terminal view and Prometheus integrations continue to use `/metrics`.

## Privacy-safe support reports

`pam support [path]` runs the structured Doctor audit and emits one bounded JSON
report to standard output. It does not read application file contents, copy
environment variables, capture network data, or create a cache. Absolute project
and home paths are replaced with `$PROJECT` and `$HOME`; the embedded diagnostic
payload has a SHA-256 digest so a support recipient can detect accidental changes.
`--manager` explicitly adds the versioned `pam monit --json` snapshot with its
own SHA-256 digest after the same path redaction. The privacy contract then marks
process metadata as included while continuing to exclude environment values,
network data and log contents. Failure to collect requested manager evidence
makes the overall report unsuccessful instead of silently omitting it.

Persistence is opt-in:

```bash
pam support . --output pam-support.json
pam support . --manager --output pam-support-manager.json
```

The output path must end in `.json`, must not already exist, and is created with
owner-only permissions on Unix. PAM refuses oversized Doctor output instead of
producing an unbounded report. Review every report before sharing it: installed
package names and toolchain diagnostics can still reveal project metadata even
when paths and common secret-bearing sources are excluded.

CI exercises this contract against both a direct Runtime target and a generated
Server/Native/Desktop Product workspace containing adversarial source and
environment secrets. It recomputes the embedded diagnostic digest, checks the
512 KiB bound and owner-only persisted mode, verifies redaction, and proves that
an existing report cannot be overwritten. These reports reuse the seven-day
Doctor evidence artifact instead of creating another retained CI bundle.

## Private manager dashboard

`pam dashboard [FILE.html]` creates a dependency-free, read-only HTML snapshot
of every managed application. The default output is `pam-dashboard.html`; an
explicit path can also be supplied with `--output FILE.html`.

The snapshot includes application name and kind, textual process state, worker
count, aggregate resident memory, task count, and resource-warning state. It
excludes commands, paths, environment values, network data, and log contents.
It contains no JavaScript or external assets and adapts to light, dark,
high-contrast, reduced-motion, narrow-screen, keyboard, and screen-reader use.

Dashboard files must end in `.html`, are bounded to 2 MiB, and are created with
owner-only permissions on Unix. PAM never overwrites an existing snapshot:

```bash
pam dashboard manager-health.html
```

This is a local point-in-time flight recorder, not a network service. Review it
before sharing and use a new filename whenever fresh evidence is needed.

While `pamd` is running, it records one private resource sample per managed
application every 60 seconds. `pam monit:history [NAME] [--limit N] [--json]`
reads the newest samples; `--record` captures an explicit sample for incident
response and deterministic automation. Each application retains at most 120
samples in its own owner-only JSON record, so a busy or long-lived manager cannot
grow one unbounded history file. Deleting an application deletes this history.

History contains timestamps, integer state and alert codes, workers, aggregate
RSS, and task counts. It contains no commands, paths, environment values,
network data, or logs. The dashboard summarizes sample count, peak RSS, and the
RSS direction in text; exact samples remain available through the CLI table or
versioned JSON contract.

### Authenticated live local view

`pam dashboard:start --token-file TOKEN` starts the read-only dashboard as a
detached local service on `127.0.0.1:9615`. The token file must be a bounded,
regular, non-symlink file with 32–256 printable ASCII characters and owner-only
permissions. PAM reads it once, persists only its SHA-256 digest in private
manager state, and never places the token in arguments, URLs, status, HTML, or
logs. Override the address with `--listen 127.0.0.1:PORT`; non-loopback binds and
port zero fail closed.

```bash
umask 077
openssl rand -hex 32 > pam-dashboard.token
pam dashboard:start --token-file pam-dashboard.token
pam dashboard:status --json
pam dashboard:stop
```

Browsers can authenticate through HTTP Basic with user `pam` and the token as
password. Automation can send `Authorization: Bearer TOKEN`. `/` renders fresh
manager state on every authenticated GET and `/health` returns a versioned
integer-coded health envelope. Responses disable caching, framing, referrers,
MIME sniffing, scripts, external assets, and form submission through headers and
CSP. Refresh is explicit so screen-reader and keyboard context is not reset by a
timer. `status` never exposes credential material; `stop` removes runtime state
and the stored digest.

## Machine interfaces

These commands emit JSON without terminal decoration:

```bash
pam info --json
pam doctor --json
pam commands --json
pam catalog --json
```

Each payload contains an integer `schema`. Automation must reject schemas it
does not understand and use the process exit code as the success contract.
`pam doctor --json` additionally reports the resolved target, sequential integer
result and project-type codes, relevant manifest paths, the measured footprint
of every regenerable build directory, and an exact remediation/verification
pair under `nextActions`. Result code `1` is healthy and `2` needs attention;
action code `1` runs the healthy target, `2` repairs a recognized project, and
`3` requests manual inspection when no safe automatic repair exists. Consumers
should execute the separate `arguments` array instead of parsing display-only
command text.

`pam catalog --json` is the versioned discovery authority shared by help,
shell completion and the generated reference. Each command exposes its name,
summary, `supportsJson` capability, presentation-only group label and a backed
integer `groupCode`: `1` Project, `2` Develop, `3` Generate, `4` Ecosystem,
`5` Quality, `6` Ship, `7` Runtime, `8` Observe and `9` Advanced. Tooling can
therefore discover structured commands without scraping terminal output.
`pam catalog --schema` prints the embedded strict Draft 2020-12 contract for
offline validation; it limits command count and field sizes, rejects unknown
properties, and constrains names and group codes.
`pam catalog --validate catalog.json [--json]` performs the same bounded checks
inside PAM: it accepts only a regular non-symlink file up to 256 KiB, rejects
unknown/duplicate commands, verifies name and summary limits, and requires each
integer group code to match its presentation label.
`pam catalog --compat baseline.json candidate.json [--json]` validates both
documents and exits with `1` when the candidate removes a command (`changeCode`
`1`), moves it to another group (`2`), or withdraws existing JSON support (`3`).
Additive commands and presentation-only summary changes remain compatible. The
report order follows the baseline, making CI evidence deterministic.
`pam catalog --compat-schema` prints the strict Draft 2020-12 schema for this
report, including the invariant that compatible results have no changes and
incompatible results have at least one enum-backed change.
CI generates the candidate catalog and embedded schemas from the compiled
binary, consumes the saved catalog through this validator, compares it against
the committed `docs/contracts/cli-catalog-v1.json` baseline, independently
cross-checks every schema code/label pair, seals all JSON documents with SHA-256,
and retains the `pam-cli-catalog-contract-<commit>` evidence artifact for seven
days.

Any command can request a structured error envelope without changing its normal
success output:

```bash
pam --json-errors build
PAM_ERROR_FORMAT=json pam doctor
```

CLI validation, runtime, and server failures then write one JSON object to
standard output containing `schema`, the sequential integer `errorCode`,
`message`, `remediation`, `verificationCommand`, and `exitCode`. Human errors
show the same stable identifier as `PAM-E001` through `PAM-E009`, a suggested
fix, and the exact command that verifies the repaired state. `PAM-E009` means
a lookup or download over the network failed, such as `pam self-update` not
finding the latest release; the fix names the way around it. Existing
scripts that do not opt in retain the human-readable error stream; application
process exit codes remain application-owned.

Warnings use stable `PAM-Wnnn` identifiers on standard error, with a suggested
fix, and the command goes on. `PAM-W001`: `--php-extension`,
`--isolate-php-extensions` or an extension profile on a build with every PHP
extension built in (Linux x86_64, macOS), where isolation has no effect; see
[process-manager.md](process-manager.md). `PAM-W002`: `PAM_IO_THREADS` is set
to something other than `0`. The variable brought back separate I/O threads
from 2.2.25 to 2.2.28; since 2.2.29 each worker serves HTTP on its PHP thread,
so it has no effect. `pam start` (and so `pam up`) and a script that starts a
server, `PAM_WORKERS` clusters included, print it once at boot; see
[production.md](production.md). `PAM-W003`: the Composer that
`pam composer` runs is older than the release floor below.

## PHP and Composer compatibility

`pam composer` uses the verified Composer toolchain: `PAM_COMPOSER`, then the
copy in the user cache (`~/.cache/pam/composer.phar`), then `composer` on
`PATH`, then a download whose signature PAM checks. The release floor is
Composer 2.11.4, the current release (2026-12-09): it fixes 11 security issues
(GHSA-9hpw-685q-356f among them), and older releases also miss earlier fixes
such as GHSA-374h-4mh9-7rpm and CVE-2026-84361. The 2.2 LTS line is below the
floor too: it only exists for PHP older than 7.2.5, and its support ends on
2026-12-31. None of them runs below the floor without `PAM-W003`:

- the cached copy updates itself with `composer self-update` (with `--2` from
  2.2 or 1.x: their plain self-update keeps a stored `2.2` or `1` channel),
  which checks the signature;
- an older `composer` on `PATH` is passed over for a verified download (set
  `PAM_COMPOSER` to that path to run it anyway);
- `PAM_COMPOSER` is your explicit choice: it runs, with the warning;
- offline, the older copy still runs, with the warning.

`pam doctor` shows which Composer that is, its version and where it comes
from, and `pam doctor --json` reports it as `composer` (`source`, `path`,
`version`, `status`).

Composer runs with the PHP CLI identity (`PHP_SAPI` is `cli`), and so does
what its scripts start with `PHP_BINARY`: `@php` commands and `pam <script>`,
as under the PHP CLI. A server that a script starts with `pam start` (for
example `"dev": "pam start"`) serves HTTP: its workers report the `pam`
SAPI, as when you run `pam start` yourself.

Composer bin proxies run
inside an isolated Embed lifecycle so PHAR-scoped dependencies do not collide
with application classes. When a tool starts `PHP_BINARY`, PAM accepts the
relevant PHP CLI options such as `-c` and `-d` and remains the child PHP binary.
Script arguments arrive as with `php`: `pam -r '<code>' -- a b` and
`pam -f script.php -- a b` drop the `--`, `pam -- a b` reads the script from
stdin, and the `$argv[0]` of `-r` code is `Standard input code`.

Laravel commands retain normal Artisan arguments, streams, environment, and
exit codes:

```bash
pam artisan migrate
pam make:model Post --migration
pam console
```

Nimbus projects have native generators for Arcano entities, controllers,
typed `Input` requests, Resources, migrations, services, repositories, jobs,
factories, seeders and API tests:

```bash
pam make:model User
pam make:controller UserController
pam make:request StoreUserRequest
pam make:resource UserResource
pam make:service CreateUserService
pam make:repository UserRepository
pam make:migration CreateUsersTable
pam make:job SendWelcomeEmail
pam make:factory UserFactory
pam make:seeder DatabaseSeeder
pam make:test UserApiTest
pam make:admin Product          # app/Admin/ProductAdmin.php (Nimbus admin panel)
```

Generators require a bounded PascalCase name (`make:migration` also takes
Laravel's snake_case, `pam make:migration create_users_table`), create missing
application directories and refuse to overwrite existing files. They also work
in a Nimbus application without `pam.json`, such as one created with
`composer create-project pushinbr/nimbus-skeleton`. Generated controllers use
named methods, ready for `[UserController::class, 'index']` route handlers.
`pam make:view orders.index` creates `resources/views/orders/index.nim.php`,
inside `<x-layout>` when the application has that component.

## One-shot runs and the OPcache file cache

One-shot runs (`pam script.php`, `pam -r`, `pam artisan`, Composer tools and
the CLI itself) keep compiled opcodes in the OPcache file cache, so a later run
skips compiling the PAM runtime prelude and your code again. The cache lives
in `$XDG_CACHE_HOME/pam/opcache-<version>`, or `$HOME/.cache/pam/opcache-<version>`
when `XDG_CACHE_HOME` is unset. Servers (`pam start`) do not use it.

PHP loads cached opcodes without checking who wrote them, so PAM uses the
directory only when nobody else can change what it holds:

- the cache directory is a real directory (not a symlink), owned by the user
  running `pam`, writable by that user and not by group or others;
- every directory from `XDG_CACHE_HOME` or `HOME` down to it belongs to that
  user (or root) and is not writable by group or others, unless it is sticky
  like `/tmp`;
- as root, every directory from `/` down belongs to root: `sudo -E pam` with
  your `HOME` runs without the cache and creates nothing in your home.

Otherwise the run goes on without the file cache, silently, so a read-only
home (`docker run --read-only`, systemd `ProtectHome=`) or a home that does not
exist is fine. `PAM_OPCACHE_FILE_CACHE=0` turns the file cache off.

## Nimbus starter kits

```bash
pam init my-api --template api   # JSON API (the default)
pam init my-app --template web   # server-rendered pages with login
```

`pam new` is an alias of `pam init`, with the same arguments and options, for
anyone used to `laravel new` or `symfony new`.

The web starter is a Nimbus application with sessions (files in
`storage/sessions`), CSRF on every form, `resources/views/**/*.nim.php` views
with the layout as the `<x-layout>` component, login, registration, logout,
password reset by e-mail (`PasswordResets`, `MAILER_DSN`) and a dashboard that
only signed-in users reach. Users are an Arcano entity (`app/Models/User.php`)
hashed with `Nimbus\Security\Hash`; texts come from `lang/en` and `lang/pt_BR`.
A visitor gets the language of `?lang=`, then of the session (`/locale/pt_BR`
switches it), then of the browser's `Accept-Language`, and otherwise
`APP_LOCALE` from `.env`: `en`, or `pt_BR` for Portuguese. `bootstrap/app.php` builds the application
for `index.php`, `bin/migrate` and the tests, and reads `.env`, which `pam init`
creates with a random `APP_KEY`. No JavaScript is required. `pam init` also
installs the Composer packages and runs `bin/migrate` (SQLite in
`storage/database.sqlite` by default), so the first sign-up works right away.

```bash
cd my-app
pam dev index.php
pam test                      # feature tests on in-memory SQLite
pam exec bin/migrate          # after adding a migration
```

With `--no-install`, run `pam composer install && pam exec bin/migrate` first;
the `Next` line that `pam init` prints lists the steps left for every template.

## Checking views

`pam views:check` compiles every `resources/views/**/*.nim.php` template of the
project with the installed `vendor/pushinbr/nimbus-view/bin/nimbus-views`
(Nimbus 0.8; `vendor/pushinbr/nimbus/bin/nimbus-views` on 0.3 to 0.7) and
prints each problem as `file:line: message`. It exits with `0` when every
template compiles and `1` otherwise, so it can gate CI:

```bash
pam views:check
pam views:check resources/admin-views 'App\Admin\Views'
```

The optional arguments are the views directory and the namespace of class
components (default `App\Views`).

## Deploying to your own server

`pam deploy:remote` ships a Composer application to a Linux server that has
`pam`, `rsync` and an SSH key for the user, using the local `ssh` and `rsync`:

```bash
pam deploy:remote deploy@app.example.com --init   # first time
pam deploy:remote deploy@app.example.com          # every release
pam deploy:remote deploy@app.example.com --dry-run
```

Each run copies the project into `ROOT/releases/<UTC timestamp>` (without
`vendor/`, `.git/`, `node_modules/`, `.pam/`, `.env` and `storage/`), links
`ROOT/shared/.env` and `ROOT/shared/storage` into it, runs
`pam composer install --no-dev --optimize-autoloader`, runs `bin/migrate` when
the application has one, and activates the release. The first release is
started with `pam up`; the next ones go through the readiness-gated
`pam deploy`, which keeps the previous release online when the new one fails
to start. `ROOT/current` points to the active release, the last five releases
are kept, and `pam rollback NAME` (with `PAM_MANAGER_STATE_DIR=ROOT/state` and
`PAM_MANAGER_RUNTIME_DIR=ROOT/state/run`) returns to an earlier one.

`--init` also creates `ROOT/shared/.env` from `.env.example` when the server
has none, with production values: a new `APP_KEY`, `APP_ENV=production` and
`APP_DEBUG=false` (added when the file has `APP_` variables), `LOG_LEVEL=info`
instead of `debug`, `SESSION_SECURE_COOKIE=true` and `PAM_ENV=production`. The
server generates the key from its own `/dev/urandom`, so the key never exists
on the machine that deploys, and prints what was forced. `--init` then installs and starts
`~/.config/systemd/user/pam-<name>.service`. The unit
runs the application's own `pamd` with its state in `ROOT/state`, which brings
the saved application back after a reboot; `loginctl enable-linger` keeps it
running without a login session.

Options: `--path` (`ROOT`, absolute or relative to the remote home; default
`pam-apps/<name>`), `--name` (default: `name` in `pam.json`), `--workers`,
`--health-check-url`, `--keep`, `--pam` (the executable on the server) and
`--dry-run`, which prints the commands. Defaults can live in `pam.json`:

```json
{
    "deploy": {
        "host": "deploy@app.example.com",
        "path": "/srv/shop",
        "workers": 4,
        "healthCheckUrl": "http://127.0.0.1:3000/login"
    }
}
```

The server resolves Composer packages itself, so path repositories that only
exist on the development machine must be published or removed first.

See the generated [complete command catalog](cli-reference.md) and
[CLI extension contract](extending-cli.md).
