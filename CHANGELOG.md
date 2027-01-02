# Changelog

## 2.2.46 - 2026-12-31

- **Security:** like the PHP CLI, `pam` no longer looks for `php.ini`, `php-embed.ini` or
  `php-cli.ini` in the current directory. With `PHPRC` set to a directory (or empty), running
  `pam -r`, `pam composer` or a script inside an untrusted checkout loaded the checkout's ini
  file and its `auto_prepend_file`. The default `PHPRC` (the installation's `etc/php.ini`) was
  not affected. If you relied on a `php.ini` next to your project, pass it with `-c` or `PHPRC`.
- **Fixed:** a multipart file field whose name PHP refuses to repair
  (brackets that do not balance, or anything but `[` after a `]`, as in
  `a[b]c[d]`, `a[b`, `a[[b]]` or `a[b][`) reached `$_FILES` and the PSR
  uploaded files under a rewritten name. Like PHP, the upload and every later
  file part of the body are now skipped, and the transport no longer stores
  them; text fields are unchanged. A file field whose name starts with `[`
  (`[a]`) is no longer registered, and, like a field nested deeper than
  `max_input_nesting_level`, it still counts against `max_file_uploads`.
- **Added:** `Pam\WS\RoomEmitter::except(string ...$socketIds)` leaves the named
  sockets out of a room emit, on this worker and, through the Redis Streams or
  NATS adapter, on the other workers and nodes:
  `$ws->to('orders.7')->except($socket->id)->emit('order.status', $data)`. It
  returns a new emitter, so the one it was called on still reaches every socket.
  A worker on an older runtime that reads the event from the adapter ignores the
  exclusion, and its sockets in the room get the event.
- The `THIRD-PARTY-NOTICES` of the PHP builds from source (the Android and iOS
  runtimes and the static desktop build) keeps only the blocks of PHP's
  `README.REDIST.BINS` for code the build compiled. The Android runtime no
  longer lists PHP's bundled PCRE2 10.44 (it links the separately listed
  PCRE2), libgd, libmagic, libmbfl, libbcmath or the mbstring Unicode tables,
  which it does not contain. A block the list in
  `c/tools/php-redist-blocks.tsv` does not name, and a distribution's PHP,
  keep the whole text.
- **Fixed:** `$_FILES` and the PSR uploaded files now use the base name PHP
  registers for a multipart file field, as `$_POST` already did: leading
  spaces are dropped and `.` and spaces become `_`, so `name="user.avatar"`
  is `$_FILES['user_avatar']`. A file input left empty (`filename=""`) has an
  empty `type`, as does an upload that failed (other than a partial one). In
  a `PUT`, `PATCH` or HTTP/2 body, an empty input is registered with
  `UPLOAD_ERR_NO_FILE` instead of as an empty upload, and a file part without
  `Content-Type` has an empty `type` instead of `application/octet-stream`.
- **Fixed:** a multipart body sent by `PUT`, `PATCH` or HTTP/2 now applies
  `upload_max_filesize` (`UPLOAD_ERR_INI_SIZE`) and the `MAX_FILE_SIZE` field
  (`UPLOAD_ERR_FORM_SIZE`), as a `POST` already did: a file over the limit is
  not written and has no `tmp_name`, `type` or size. `MAX_FILE_SIZE` is read
  the way PHP reads it in every method: its name in any case, and its leading
  digits (`"2x"` is 2; a negative value refuses any file with data).
- **Fixed:** the `type` of an uploaded file in `$_FILES` and the PSR-7
  `getClientMediaType()` keep the part's `Content-Type` up to the first `;`,
  as PHP does: `text/plain; charset=utf-8` is `text/plain`. Only the leading
  spaces of the value are dropped.
- **Fixed:** the C core builds against the PHP 8.6 Embed SDK. PHP 8.6 keeps the
  `header_register_callback()` callback as a counted call cache
  (`SG(send_header_fcc)`) instead of `SG(callback_func)` and `SG(fci_cache)`,
  so `native/pam_php.c` no longer compiled. A worker still puts the callback it
  booted with back after each request that registered one, and releases the
  request's own, on PHP 8.2 to 8.6.
- **Fixed:** in a worker, the `header_register_callback()` callback now runs, as
  under PHP-FPM: once per request, after the handler and before the response
  headers are read (before the first chunk of a streamed response), so a
  `header()` or `header_remove()` inside it applies to the response. It used to
  be kept and dropped without ever running, while the function returned `true`.
  The callback a request registers is only that request's, even while it waits
  and other requests run; the one the bootstrap registered runs for every
  request; what the callback throws fails the request with 500.
- **Fixed:** a streamed response (`streamOutput()`, `stream()`, `sse()`) now
  sends what the handler set with `header()`, `setcookie()` and
  `http_response_code()`, with its first chunk, by the same rule as a buffered
  response. They were dropped without an error, so a native session cookie, a
  CORS or cache header from middleware, or a 201 status never reached the
  client. As under PHP-FPM after the first flush, `headers_sent()` is `true`
  from then on, and a later `header()` does not reach the client.
- **Added:** `flush()` in a native handler (`Pam\Http\Server::createNative()`,
  the path of frameworks that read the superglobals and answer with `echo` and
  `header()`) now sends what the request printed as a response chunk, as under
  PHP-FPM: the headers set with `header()`, `setcookie()` and
  `http_response_code()` leave with the first one, and the response is chunked
  (HTTP/1.1) or sent in data frames (HTTP/2) instead of buffered whole. Symfony's
  `StreamedResponse` and `EventStreamResponse` reach the client in parts. Before,
  `flush()` did nothing and the first byte came at the end of the handler. A
  response without `flush()` is unchanged, and `flush()` leaves the
  application's own output buffers alone. Once the headers are out, `header()`,
  `setcookie()` and `http_response_code()` warn "headers already sent" and change
  nothing, as under PHP-FPM; this applies to `streamOutput()`, `stream()` and
  `sse()` too.
- **Changed:** a `pam start` worker now reports its own SAPI name: `PHP_SAPI`
  and `php_sapi_name()` are `pam` instead of `embed`, as FrankenPHP's workers
  report `frankenphp`. Frameworks treat `embed` like the CLI. Symfony's
  `EventStreamResponse` (and `Response::send()` without
  `fastcgi_finish_request()`) skipped `flush()` there, so its events reached the
  client together at the end. They now leave one by one, and the rest of Symfony
  takes the web path it takes under PHP-FPM and FrankenPHP: the HTML error
  renderer, VarDumper's HTML output, and `container.runtime_mode` `web=1`. OPcache
  and the JIT behave as before, since PHP gives neither name special handling.
  Scripts (`pam script.php`, `pam -r`), including the ones a worker starts, keep
  `embed`. Composer, Artisan and `pam start artisan` keep `cli`. Code that checks
  `PHP_SAPI === 'embed'` to detect a PAM server should accept `pam` too. Update
  the PAM packages with this release: `pushinbr/pam-symfony-runtime` 0.1.0
  does not recognise a `pam` worker and exits before it listens (use 0.1.1 or
  later), and `pushinbr/pam-octane` up to 1.4.1 and `pushinbr/pam-laravel` up
  to 0.1.52 fall back to slower or warning paths (use 1.4.2 and 0.1.53 or
  later). `pam server.php` stays `embed`, so a Symfony `EventStreamResponse`
  streams under `pam start` only.
- **Added:** `fastcgi_finish_request()` in the native handler
  (`Pam\Http\Server::createNative()`), with PHP-FPM semantics: the output
  buffers, `header()` and `http_response_code()` go to the client as a complete
  response (HTTP/1.1, HTTP/2 and HTTP/3, also after a stream started), and the
  handler runs on with its `maxConcurrentRequests` slot, its timeout, its body
  and its uploads. A plain response goes out during the call and the handler
  goes on at once, without suspending; ending a stream that already started is a
  wait, like a `Pam\Async` one, so a request that is ready in the same worker
  may run before the handler goes on. Later output is dropped. Symfony's
  `Response::send()` calls it, so `kernel.terminate` listeners no longer add to
  the response time. It returns `false` outside a native handler's request.
- **Performance:** a request sent as `application/json` is no longer decoded
  by the runtime before the application runs. Every such request paid a
  `json_decode()` of its whole body, whether or not anything read it: 334 µs
  for a 16 KiB body on PHP 8.5, which made a 16 KiB JSON POST about 4× slower
  than the same body sent as `text/plain` (about 7,400 against 32,000 req/s on
  4 workers). **Changes for users:** `$_POST` and PSR-7's `getParsedBody()`
  are now empty for a JSON body, as they are under PHP-FPM, FrankenPHP,
  RoadRunner and Swoole, and as the docs already said; before, they held the
  decoded object. Read JSON with
  `json_decode(file_get_contents('php://input'), true)`, `Request::json()`,
  Nimbus' `FormData`/`Input` (unchanged), or the framework's own body parsing
  (Laravel's `$request->input()`, Slim's `addBodyParsingMiddleware()`,
  Mezzio's `BodyParamsMiddleware`).
  URL-encoded and multipart bodies are parsed into `$_POST` as before.
- **Fixed:** the Composer package release no longer stops at the split check
  for `pushinbr/nimbus-skeleton` and `pushinbr/nimbus-admin`. The list of files
  a package split may contain now accepts `NOTICE` (the Apache-2.0 notice that
  ships with `nimbus-admin`) and `AGENTS.md`/`CLAUDE.md` (the agent guides that
  `pam init --template api` copies from the skeleton). Since v2.2.42 the publish
  step of both packages was skipped, so Packagist stayed on
  `nimbus-skeleton` v0.5.2.
- **Added:** `pam_handle_requests(callable $handler, array $options = [])`, a
  small public API for framework runtimes (the counterpart of FrankenPHP's
  worker function). The entrypoint registers a native handler once
  (superglobals in, `header()`/`echo` out) and may then return or `exit()`:
  the worker keeps serving. Each worker serves one request at a time, as
  PHP-FPM and FrankenPHP do, even while the handler waits on PAM. The
  `maxRequests` option recycles a `pam start` worker gracefully, as
  `--max-requests` does. `pam start` sets `PAM_WORKER=1` for its workers and
  their post-boot zygote, and the new `pam start --listen IP:PORT` gives the
  address to a server that listens without a port (`PAM_HOST` and `PAM_PORT`,
  127.0.0.1:3000 by default). `Pam\Http\Server::listen()` now takes an
  optional port; a port given in code still wins.
- `pam new --help` and `pam help new` show the `pam init` page, which now lists `pam new` as
  its alias, instead of a generic page without the directory argument or the options.
- **Fixed:** `pam start` no longer preloads the Composer autoload in workers whose
  script is a symfony/runtime front controller (the project has
  `vendor/autoload_runtime.php` and the first 8 KiB of the script name it), as
  `pam <script>` already did. `vendor/autoload_runtime.php` used to return
  without running anything, so `public/index.php` could not be served by a
  runtime that listens in the worker. `PAM-E004` now says that the runner of the
  front controller returned without listening.

## 2.2.45 - 2026-12-30

2.2.44 was tagged but never released: its build stopped on the libcurl pin
below. 2.2.45 is the first release with everything in this section; install it
from 2.2.43 as usual (`pam self-update`).

- **Security:** the x86_64 engine's libcurl is built from Ubuntu's
  `7.81.0-1ubuntu1.33` source package (was `1ubuntu1.32`), published to
  jammy-security on 2026-12-28. It completes the fix for CVE-2026-8932: with
  `1ubuntu1.32`, a transfer whose client certificate type, private key, key
  type, key password or key blob differed from an earlier one could still
  reuse that transfer's TLS connection, because the connection match did not
  compare those fields. The `.debian.tar.xz` hash is the one in
  jammy-security's `Sources` index, checked through its signed `InRelease`.
- **Security:** release attestations are requested only by jobs that build
  nothing. The Android runtime job, which runs the NDK, the SDK tools and the
  PHP build, and the publish job no longer get an OIDC token. Every build job
  reports its artifact ID and the SHA-256 of its archive; `attest` (the four
  target archives) and the new `attest-assets` (the Android runtime bundle and
  `install.sh`) check nothing out, download the artifacts by ID, refuse any
  file whose digest or name differs from the reported one, and attest only the
  files they checked. Before, `attest` attested every `dist/*.tar.gz` of the
  `pam-*` artifacts against the `.sha256` shipped inside them. The publish job
  refuses an `install.sh` other than the attested one, and pull requests
  rehearse the archive check in `platform-validation.yml`.
- **Security:** a multipart file field whose name nests deeper than
  `max_input_nesting_level` is dropped from `$_FILES` and the PSR-7 uploaded
  files, together with what its base name held, as PHP does; building them no
  longer costs memory and time that grow with the square of the nesting. A
  buffered multipart body (PUT, PATCH, HTTP/2) now also skips files beyond
  `max_file_uploads` and stops after `max_multipart_body_parts` parts, like a
  streamed POST.
- **Security:** the Linux PHP bundle takes only unchanged files of installed Debian packages.
  The 2.2.29 linux-aarch64 runtime shipped `libpcre2-8.so.0` (PCRE2 10.47) from the PHP build
  that the release container's PHP setup unpacked into `/usr/lib` outside dpkg, with no pinned
  hash. `scripts/build-php-bundle.sh` now checks libphp, every extension and each of their
  dependencies with `scripts/check-dpkg-provenance.sh`: dpkg must name the package that
  installed the path (the file a symlink resolves to included), and the file's MD5 must equal
  the package's. `scripts/build-release-linux.sh`, which builds the published runtime, refuses
  any other file (`PAM_BUNDLE_PROVENANCE=strict`): it names every such file, then stops without
  a bundle. Other builds name it on stderr and go on (`warn`, the default). The source-built
  libgd and libavif (`GD_PREFIX`), PCRE2 (`PCRE2_PREFIX`) and the pinned PECL timezonedb are
  not system files and are not checked.
- **Security:** `pam <script>` and `pam start` preload a Composer autoload only
  from directories that nobody but the user (or root) could have written. The
  walk up from the script stops at a directory owned by another user, writable
  by others (a sticky `/tmp` included) or writable by a group other than the
  user's own, and the `composer.json`, the `autoload.php` and the directories
  of its `vendor-dir` follow the same rule. Before, a `composer.json` and a
  `vendor/autoload.php` planted in `/tmp` ran, with the victim's uid, before
  any script under `/tmp` started with `pam`.
  **Changes for users:** a project outside the rule is no longer preloaded, and
  `pam` says why on stderr, for instance
  `pam: not preloading the Composer autoload of /srv/app: /srv/app is owned by uid 1001, not by you or root (…)`.
  This happens when a service user runs code another user deployed (`www-data`
  running `deploy`'s checkout), when root runs a project on a volume owned by
  the host user (`docker run -v $PWD:/app`), and when the project is writable
  by a group the process is not in, or by everyone (`chmod 777`). A script that
  relies on the preload, like the `pam init` templates, then fails with a class
  not found. Give the project to the user that runs it (or to root), remove the
  extra write permission (`chmod o-w`), `require __DIR__.'/vendor/autoload.php'`
  in the script, as with `php`, or list the directory in the new
  `PAM_TRUSTED_DIRS` environment variable (absolute paths separated by `:`, `*`
  for all, like git's `safe.directory`): `docker run -e PAM_TRUSTED_DIRS=/app …`,
  or `sudo -u www-data env PAM_TRUSTED_DIRS=/srv/app pam start …`. `pam` reads it
  from its own environment only, never from a file of the project.
- **Security:** the response headers of a request's last outgoing HTTP call
  (`file_get_contents()`, `fopen()` or `get_headers()` on an `http://` URL) are
  dropped when the request ends, as PHP-FPM drops them:
  `http_get_last_response_headers()` in the next request of the worker returned
  them, `Set-Cookie` or tokens of an API response included. A call made by the
  destructor of a handler the end of the request releases is dropped too, and
  so is an error that destructor raises (`error_get_last()`).
- **Security:** on macOS, another local user could create `/tmp/pam-<uid>` before
  `pam start` and make every emulated abstract socket fail (worker balancing,
  shared tables). The private runtime directory behind those sockets and the
  emulated eventfds is now `pam-<uid>` in the per-user temporary directory
  (`confstr(_CS_DARWIN_USER_TEMP_DIR)`), then `$TMPDIR`, then `/tmp`. A candidate
  whose path leaves no room for a socket address is skipped, never truncated, and
  each refused candidate is reported once on stderr. Linux is unchanged.
- **Security:** the CLI's project lookup follows the rule of the Composer
  preload. Walking up from the working directory (or the path given to
  `pam doctor`, `pam clean`), it stops at the first directory owned by another
  user, writable by others (a sticky `/tmp` included) or writable by a group
  other than the user's own, and ignores any `pam.json`, `pam-native.json`,
  `artisan` or `composer.json` in or above it. The commands a `pam.json` or a
  `vendor/composer/installed.json` registers are also ignored when others could
  write that file, and the Composer autoload `pam doctor` loads follows the same
  walk. Before, a `pam.json` (or a `composer.json` plus an `installed.json`)
  planted in `/tmp` replaced `pam doctor`, `pam test`, `pam lint` and the other
  overridable built-ins with the attacker's script for anyone who ran them in a
  directory of their own under `/tmp` with no project file.
  **Changes for users:** a project outside the rule is no longer found, and
  `pam` says why on stderr, for instance
  `pam: ignoring /srv/app/pam.json: the project lookup stops at /srv/app, which is owned by uid 1001, not by you or root (fix the owner or permissions, or add it to PAM_TRUSTED_DIRS)`.
  The same cases as the preload apply: a service user running another user's
  checkout, root on a volume owned by the host user (`docker run -v $PWD:/app`),
  and projects writable by a foreign group or by everyone. Give the project to
  the user that runs `pam` (or to root), remove the extra write permission, or
  list the directory in the new `PAM_TRUSTED_DIRS` environment variable
  (absolute paths separated by `:`, `*` for all, like git's `safe.directory`):
  `docker run -e PAM_TRUSTED_DIRS=/app …`, or
  `sudo -u www-data env PAM_TRUSTED_DIRS=/srv/app pam …`. `pam` reads it from
  its own environment only, never from the project's `pam.json`, `.env` or
  `composer.json`.
- **Security:** process state a request changes goes back to the worker's
  first-request values when the request ends, as PHP-FPM resets it: a seed set
  with `mt_srand()` or `srand()` (it made the next requests' `mt_rand()`,
  `rand()`, `shuffle()`, `str_shuffle()` and `array_rand()` predictable), the
  default stream context of `stream_context_set_default()` (a disabled
  `verify_peer` or a proxy applied to the next requests' `file_get_contents()`),
  the context of `libxml_set_streams_context()` (the same for the next
  requests' remote XML loads), the libxml entity loader and error mode,
  variables set with `putenv()` and `$_ENV`, the working directory of
  `chdir()`, the `umask()`, the error and exception handlers,
  `error_get_last()` and the `header_register_callback()` callback. What the
  bootstrap script set stays. The state still belongs to the worker process: a
  change applies to the requests running at the same time until the last
  request that changed it ends (docs/async-runtime.md).
- **Security:** a stream wrapper scheme the worker has, built in (`phar://`,
  `http://`) or registered earlier, gets its wrapper back when a request that
  unregistered or replaced it ends: a request could take one over for every
  later request of the worker. A scheme a request registers stays, as under
  other worker runtimes, since libraries register theirs once per process
  (`laravel/serializable-closure`). `pcntl_signal()` handlers a request sets go
  back to the worker's first-request ones when it ends.
- **Fixed:** a Leaf, CodeIgniter or Symfony project that requires
  `pushinbr/pam-leaf`, `pushinbr/pam-codeigniter` or
  `pushinbr/pam-symfony-runtime` was not a PAM project until it had a
  `pam.json` with a valid `type`, so `pam leaf:start` failed with `PAM-E001`
  and `pam doctor --fix` refused to write the `pam.json`. Such a project is now
  a raw runtime project (`type` 5): its bridge's commands run and
  `pam doctor --fix` creates the `pam.json`.
- **Fixed:** after a `multipart/form-data` request, the next request on the same
  keep-alive connection was not answered when its head was shorter than the
  upload's: the parser resumed the head search where the upload's head ended,
  so the connection sat silent until the 10 s header read timeout closed it.
  Browsers reuse the connection, so the first request after every form upload
  (a list refresh, the next page) waited 10 s before the browser retried it.
  The upload path now resets the read state like any other request.
- **Fixed:** a server started by a Composer script (`"dev": "pam start"`, run with
  `pam composer run dev`) served every request with the CLI identity of Composer
  (`PHP_SAPI === 'cli'`), so code that checks the SAPI, such as Laravel's
  `runningInConsole()`, took its console path in web requests, and the worker
  passed the `PAM_COMPOSER_MODE` marker on to the processes it started. `pam start`
  now drops the marker, and its workers report the `embed` SAPI as when it runs
  from a shell. `@php` scripts and `pam <script>` keep the CLI identity.
- **Fixed:** a script, a server or a worker no longer crashes (SIGSEGV) while
  PHP shuts down when a shutdown function, a destructor or a request Fiber
  still suspended at exit (one whose code kept catching the cancellation)
  calls the runtime's `pam_native_*` functions: they stay registered until the
  engine shuts down, like the shared table and task functions. The e2e suite
  now fails a case whose server dies by a crash signal, even after its last
  check.
- **PAM Native:** each Android PHP runtime ships a `THIRD-PARTY-NOTICES` file per ABI with the license
  texts of what the app links from it (PHP, the pinned PCRE2 of `lib/libpcre2-8.a`, and every library
  PHP bundles that the build compiled), under the same license gate as the desktop archives. Every app
  links these archives, and until now no license text for them reached the app; PAM Native copies
  this file into the app's notices. The runtime bundle refuses a runtime without it.
- **Fixed:** `Pam\Async\delay()`, the deadline of `Pam\Async\socketReady()`
  (used by the Nimbus PostgreSQL connection) and the timeout of
  `Pam\Process\Command::run()` no longer end early when the request ran PHP
  since it last resumed. The server counted them from the event loop's clock
  reading taken before PHP ran, so 20 ms of work cut a 50 ms delay to ~30 ms
  (pam 2.2.29 to 2.2.43). They now count from the moment PHP waits and never
  end before the time asked for; `delay(0)` still returns at once.
- **Performance:** the HTTP/1 server checks header values for control
  characters eight bytes at a time, and checks and lowercases header names in
  one pass: about 6% fewer instructions per request for a request with 20
  headers (113.3k to 106.2k under callgrind), with the same answers for every
  head, malformed ones included.
- **Performance:** the HTTP/1 server finds the end of the request head and of
  each header line with `memchr()` for the LF instead of `memmem()`, and checks
  header-name characters against a lookup table: about 14% fewer instructions
  per request for a request with 20 headers (134.0k to 115.2k under
  callgrind), with the same answers for every head, malformed ones included.
- **Fixed:** `Pam\Async\delay()`, `readable()`/`writable()` and socket waits with
  a timeout past the `int` range in microseconds (`delay(1e15)`,
  `delay(PHP_FLOAT_MAX)`) no longer log a PHP 8.5 "not representable as an int"
  warning, and `delay(PHP_FLOAT_MAX)` no longer returns at once: the wait now
  lasts until `requestTimeoutMs`. Outside a request, `delay()` sleeps with
  `time_nanosleep()`, so long sleeps are not truncated to 32 bits.
- **Fixed:** the time limit a request sets with `set_time_limit()`
  (`max_execution_time`) ends with that request. Before, it stayed in the
  worker, and the CPU timer of `set_time_limit(2)` kept counting until an
  unrelated request failed with "Maximum execution time of 2 seconds exceeded"
  (500) and the worker restarted. Other settings a request changes with
  `ini_set()`, `error_reporting()`, `set_include_path()` or `ini_restore()`
  stay in the worker, as in the workers of FrankenPHP, RoadRunner and Octane:
  long-lived services set them once, in the first request that uses them
  (Symfony's `NativeFileSessionHandler` and CodeIgniter's session set
  `session.save_path` and `session.name`), and every later request of the
  worker needs them (ADR 0055; docs/async-runtime.md).
- **Fixed:** on a busy macOS machine, `pam start --workers N` no longer fails now
  and then with PAM-E004 ("the PHP zygote has 2 threads"): the zygote's thread
  check takes the number of libdispatch workers from the kernel instead of
  recognising each worker by where it is, which missed one that was between
  two queue items or not yet scheduled.
- **Performance:** the Android, iOS and tvOS PHP runtime builders compile
  php-src's bundled lexbor with its Unicode encodings only
  (`LXB_ENCODING_UTF8_ONLY`, `runtime-builder/lexbor/`), so ~1 MB of tables
  for 36 legacy encodings (Big5, GB18030, Shift_JIS, windows-125x...) no
  longer reaches every app. The mobile runtimes have no `ext/dom`, and
  `ext/uri` parses and serializes URLs in UTF-8 only, so its behaviour does
  not change. The builders refuse the flag together with `ext/dom` and check
  `libphp.a` with `nm`. Apps get it with runtime revision `8.5.14-r3`
  (`runtime-ios-8.5.14-r3`); `8.4.29-r2` does not change, because PHP 8.4
  keeps lexbor inside `ext/dom`, which the mobile runtimes do not build. The
  macOS, desktop and server runtimes keep every encoding.
- **Fixed:** `Pam\WS\NatsAdapter` no longer turns off the post-boot zygote of `pam start`. The connection
  it opened at boot stayed open, so `pam start` printed `post-boot zygote disabled (the application left 1
  connection open after boot ...)` and every worker booted the application again. The adapter still
  subscribes at boot, then closes that connection before the zygote forks, and each worker subscribes on
  its own connection right after its fork, before it accepts a socket: NATS keeps no history, so
  subscribing on first use would lose what other workers publish in between. A worker that cannot reach
  NATS at its fork still starts, logs a warning and reconnects on first use.
- **Changed:** the Octane comparison (`benchmarks/octane/run.sh`) records each
  server's CPU time per round, as cores in use and CPU microseconds per
  request, and runs the dynamic scenarios a second time with every server on
  one CPU. With one worker, FrankenPHP serves HTTP on a second core, so the
  published results now show both cases next to each other. The exported CSV
  gains `server_cpuset`, `server_cores` and `cpu_us_per_request`.
- **Changed:** the README's comparison with FrankenPHP and OpenSwoole comes from
  a run kept in `benchmarks/octane/results/published/`, with PHP 8.5.14 and
  the same OPcache and JIT settings in every runtime, read from each worker.
  FrankenPHP is measured as `php artisan octane:frankenphp` runs it and with
  `match *`; PAM served 1.03x to 1.16x the requests per second of the faster
  one, except on Blade views (FrankenPHP 3.6% ahead). The earlier "11 of 12
  scenarios" had no recorded result behind it.
- **Changed:** for contributors, the Octane bridge (`pushinbr/pam-octane`) is no
  longer copied in `packages/octane`; it is developed and released only in
  [push-in/pam-octane](https://github.com/push-in/pam-octane), the repository
  Packagist serves. The PAM Octane workflows, the Required PAM Octane gate, the
  release build and the Octane benchmarks test the release that
  `scripts/pam-octane-checkout.sh` pins (tag and commit) against the runtime of
  each commit, so a runtime change that breaks the published driver fails
  before a PAM release. The readiness suite moved to
  `benchmarks/octane-readiness/`.
- **Fixed:** with no `error_reporting` in php.ini, PAM now sets PHP's own default (`E_ALL`)
  as the directive's value, so `ini_get('error_reporting')` answers it and php.ini or `-d`
  still override it. PHP 8.6 starts every Fiber with that value instead of falling back to
  `E_ALL` as 8.5 did, so on 8.6 every warning and notice inside a request (each runs in a
  Fiber) was silenced. The shipped 8.5 runtime reports the same errors as before.
- **Runtime builders:** the Android and iOS PHP runtime builders and the macOS embed SDK build accept
  PHP 8.6 sources. PHP 8.6 refuses Libtool's old `--with-pic` and, with `--enable-embed`,
  `--disable-cli`; 8.4 and 8.5 builds keep the same switches and output. PHP 8.5 stays the only
  shipped series.
- **Fixed:** `pam` and `bin/php` accept the php-cli long forms of the engine
  flags: `--php-ini=<file>` and `--php-ini <file>` (as `-c`),
  `--no-php-ini` (as `-n`) and `--define=<name=value>` (as `-d`; the
  separate `--define <name=value>` already worked). Symfony Flex runs the
  `auto-scripts` with `--php-ini=<loaded php.ini>`, so
  `pam composer create-project symfony/skeleton` and `pam composer install`
  in a Flex app ended with `cache:clear` failing (exit code 66,
  `cannot open --php-ini=...`).
- **Fixed:** `Pam\WS\RedisStreamsAdapter` works with the official builds, which do not have the phpredis
  extension: without it, the adapter talks to Redis through the runtime's own RESP client
  (`Pam\Redis\Client`), and with it, through `\Redis` as before. Both write the same stream entries, so
  workers of either kind share a stream. Before, every worker died at boot with
  `The redis PHP extension is required for RedisStreamsAdapter`, and WebSocket events sent with
  `pam start --workers N` reached only the sockets of the worker that sent them. An unreachable Redis at
  boot now names the address (`Unable to connect to Redis at tcp://host:port: ...`) with a single stack
  trace. `Pam\Redis\Client` also accepts `username:` (Redis 6 ACL) and `tls:`. The connection that
  proves Redis at boot is closed right away, so the post-boot zygote stays on, and each worker opens up to
  two connections on first use: one for the engine's drain and one for emits from HTTP requests, which
  run in Fibers and would otherwise read each other's replies.
- **Added:** `pam start` with WebSocket handlers, more than one worker and no adapter logs one warning: events reach
  only the sockets of the worker that emits them, with the line that registers an adapter. The
  application sees the cluster size in `PAM_WORKER_COUNT`.
- **Fixed:** What `mb_detect_order()`, `mb_regex_encoding()`,
  `mb_substitute_character()` and `mb_http_output()` set goes back to the
  worker's boot value when the request ends, as under PHP-FPM. Before, it
  leaked into the later requests of the worker: `mb_ereg*()` with another
  request's regex encoding, `mb_convert_encoding()` dropping characters
  instead of writing `?`, `mb_detect_encoding()` without an explicit order
  detecting something else, all without an error. Only a request that calls
  one of these setters pays for its restore.
- **Fixed:** The time zone set with `date_default_timezone_set()`, the locale
  set with `setlocale()` and the encoding set with `mb_internal_encoding()` go
  back to the worker's boot values when the request ends, as under PHP-FPM.
  Before, they leaked into the later requests of the worker, so a per-user
  time zone or locale set in a middleware applied to the next user's request
  (wrong dates and formats, no error). The forgotten time zone lets
  `date.timezone` apply again. Like INI settings, they belong to the worker
  process while the request that changed them runs (docs/async-runtime.md).
- **Performance:** the HTTP/1 server writes the status line, `content-length`
  and request ids without `snprintf()`, and on PHP 8.5 the runtime reuses one
  closure as each request's capture-buffer handler instead of resolving a
  callable string on every dispatch (`ob_list_handlers()` still names it
  `Pam\Internal\Runtime::captureOutput`): about 4.8k fewer instructions per
  request for a minimal request (60.6k to 55.8k under callgrind, two runs).
- Building the runtime from source rides out a download host that refuses
  connections or fails DNS for a while. Every pinned source (the C core's,
  macOS's nghttp2 and brotli, and the Android and iOS runtimes' PHP, OpenSSL
  and libsodium) retries a refused connection for up to five minutes, and the
  last URL of each source retries any error. A 404 before a fallback URL still
  moves on at once. OpenLDAP gets a fallback mirror from openldap.org's list.
  `curl --retry 3` gave up at once on a refused connection, which failed a
  build of the release targets when www.openldap.org went down.
- `pam bin/console` and any other `symfony/runtime` front controller run again: `pam <script>`
  no longer preloads `vendor/autoload.php` when the project has `vendor/autoload_runtime.php` and
  the script names it in its first 8 KiB. `autoload_runtime.php` returns without running the
  application when the autoloader is already loaded, so the command printed nothing and exited
  with 0. `pam start` with such a front controller still preloads, and the worker that exits
  with 0 before it is ready is now reported as PAM-E004 with the cause and the
  `pushinbr/pam-symfony-runtime` fix.
- Build: the Linux builds take the timezonedb extension (still 2026.6, the same sources) from
  its repository, `php/pecl-datetime-timezonedb`, at the commit of its release tag, pinned by
  SHA-256, instead of from pecl.php.net, which the "Sunset PECL" RFC would make read-only in
  2027 and shut down in 2028. `scripts/check-timezonedb-release.py` reports a newer release tag,
  or a pinned commit that is not the tag's.
- `pam vendor/bin/phpstan`, `pam vendor/bin/rector` and `pam lint` work in a
  project that also has the package a tool bundles (a Laravel app with Reverb
  has `react/promise`): PAM no longer preloads the project's Composer autoload
  before a script whose real path is inside the project's `vendor-dir` (a
  Composer bin proxy and the file it includes) or before a phar (`.phar`, or a
  stub with `__HALT_COMPILER();`). These scripts bootstrap themselves, as under
  `php`. The preload marked the shared autoload `files` identifier as loaded,
  so the tool's prefixed copy was skipped and an unqualified call reached a
  global function of the same name (`Cannot access offset of type
  ...AnalyserResult`). This also covers the parallel workers the tool starts
  with `PHP_BINARY`, which `PAM_EXEC_ISOLATED` did not reach. Application
  scripts (`index.php`, `artisan`) keep the preload.
  The runtime's PSR-3 adapter (`Pam\Observability\Logger`, which Nimbus binds
  to `Psr\Log\LoggerInterface`) is now declared on first use instead of only
  when `psr/log` was already loaded before the runtime prelude, so
  `pam vendor/bin/phpunit` and `PAM_EXEC_ISOLATED=1 pam exec` also get it.
- The `web` starter (`pam init --template web`) defaults to English:
  `APP_LOCALE=en` in `.env.example`, `en` when `APP_LOCALE` is unset and in
  `phpunit.xml`. A visitor with no `?lang=`, session choice or matching
  `Accept-Language` got the Portuguese screens. `APP_LOCALE=pt_BR` keeps
  Portuguese as the default.
- **Behaviour change:** a function a request registers with `register_shutdown_function()`
  runs when that request ends, in order, and leaves the worker's list, as under
  PHP-FPM; before, every such function ran only when the worker exited, holding
  what it captured, and the list grew by one entry per request (ADR 0050). A
  function the bootstrap script registered still runs when the worker exits.
  Its output is dropped, since the response is already sent, and an uncaught
  exception is logged without stopping the next function.

## 2.2.43 - 2026-12-23

- **Security:** the Android PHP runtimes (PHP 8.5 and 8.4, every ABI) link
  PCRE2 10.50 instead of the 10.44 copy bundled in php-src, which PHP 8.5.14
  and 8.4.29 still ship. 10.45 to 10.50 fix out-of-bounds writes in pattern
  compilation and matching (among them GHSA-x6q9-rrjj-fq64 and
  GHSA-x6g7-56qr-5xwv) that `preg_*` reaches when an app builds a pattern
  from user input. The library is built without JIT from the same pinned,
  SHA-256-checked source as the Linux engines (`c/tools/build-pcre2.sh
  static`) and ships as `lib/libpcre2-8.a` next to `lib/libphp.a`, which
  every PAM Native release already links. Each build now runs a regex
  contract in the runtime it produced (`PCRE_VERSION` must be the pin).
- **Security:** the iOS and tvOS PHP runtimes and the PHP of the macOS engine
  link PCRE2 10.50 instead of the 10.44 copy bundled in php-src, as the Android
  runtimes do, so the runtime revision moves to `8.5.14-r2` and `8.4.29-r2`
  (`runtime-ios-8.5.14-r2` and `runtime-ios-8.4.29-r2`). 10.45 to 10.50 fix
  out-of-bounds writes in pattern compilation and matching (among them
  GHSA-x6q9-rrjj-fq64 and GHSA-x6g7-56qr-5xwv) that `preg_*` reaches when an
  app builds a pattern from user input. PCRE2 is built without JIT from the
  same pinned, SHA-256-checked source (`c/tools/build-pcre2.sh static`) and
  goes inside `PamPhp.xcframework`'s `libphp.a` and the macOS `libphp.dylib`,
  so apps and pam-native link them as before. The macOS build runs a regex
  contract in the runtime it produced, and its THIRD-PARTY-NOTICES now list
  PCRE2.
- **Security:** an atomic `Pam\Filesystem\File::write()` (the default) keeps the permission bits of
  the file it replaces. The temporary file it renames into place was created with `0666` minus the
  umask, so rewriting a `0600` secret left it `0644`, readable by every local user (CWE-732), while
  the blocking fallback (`file_put_contents()`) kept `0600`. The temporary file now gets the old
  bits before the first byte is written; setuid, setgid and sticky are dropped and the owner is the
  writer, as before. The group is kept when the writer belongs to it; otherwise the group bits are
  removed, so a `0640` file of another group does not become readable by the writer's group. A new
  file still gets `0666` minus the umask.
- **Security:** a registered command's `description` (`pam.json` `commands`, a package's
  `extra.pam.commands`) can no longer write to the developer's terminal. `pam commands` printed
  it as it came, so an installed package could clear the screen, retitle the window and forge
  output with ANSI/OSC escapes (CWE-150). Discovery now refuses a description with a control
  character (C0, DEL, C1) or longer than the documented 240 characters (counted in characters,
  not bytes), with `PAM-E005` naming the command and `pam.json` or the package; the text
  listing prints any control character left as `?`.
- **Security:** `pam composer` no longer treats the Composer 2.2 LTS line as up to date: a 2.2.x
  Composer is below the 2.11.4 floor and gets `PAM-W003`, like any older Composer. The 2.2 line
  only exists for PHP older than 7.2.5 and its support ends on 2026-12-31: the warning comes
  ahead of that date, so projects can move before the line stops getting fixes. A 2.2.x
  `composer` on `PATH` is passed over for a verified copy, a cached 2.2.x copy updates with
  `composer self-update --2` (a plain self-update keeps a stored `2.2` channel), and the
  warnings name that command.
- **Security:** a request with more than one `Host`, an HTTP/1.1 request without
  `Host` and a `Host` that is not `host[:port]` (RFC 9112 section 3.2, RFC 3986)
  are answered with 400, as nginx and Apache do; HTTP/1.0 may still omit it. The
  same rule applies to `:authority` and `host` over HTTP/2 and HTTP/3. Until now
  PHP received any value: `Host: app.test@evil.example` passed a check such as
  `str_starts_with($host, 'app.test')` while the URL built from it
  (`scheme://HTTP_HOST` + path) named `evil.example`, and two `Host` fields
  reached PHP as `app.test, evil.example`. A host is a non-empty name of letters,
  digits, `-._~!$&'()*+;=` and `%XX` escapes, an IPv4 address or a bracketed IPv6
  address; the port has at most 5 digits.
- **Security:** `Pam\Http\Client::request()`, `get()` and `post()` take `connectTo:`, a list of IP
  addresses to connect to instead of resolving the URL host (DNS pinning, as curl's
  `CURLOPT_RESOLVE`). They are tried in order, each with an even share of the time left, so an
  address that never answers does not take the whole timeout. A caller that checked a destination,
  such as a webhook limited to public addresses, connects to what it checked, so a DNS answer that
  changes in between (DNS rebinding) cannot move the request. TLS still verifies the certificate
  against the URL host, which also stays the SNI name and the `Host` header. A name, an address
  with a port or an empty list throws `InvalidArgumentException` before connecting, and a redirect
  to another host is not followed: the 3xx response is returned, so the server that was checked
  cannot send the request to an address that was not.
- **Security:** `Pam\Http\Client` no longer sends credentials to another origin when it follows a
  redirect. It used to compare only the host and drop only `Authorization`, so `Cookie` and
  `Proxy-Authorization` went to a redirect's other host, and all three went to the same host on
  another port or over plain `http` after an `https` redirect (the class of curl CVE-2022-27776
  and Guzzle CVE-2022-31042/31043). The client now compares the origin (scheme, lowercase host,
  effective port) and, when it changes, drops `Authorization`, `Proxy-Authorization`, `Cookie`
  and a `Host` the caller set, in any case of the name. A 303, or a 301/302 after a `POST`, also
  drops the `Content-*` and `Transfer-Encoding` headers of the discarded body. This covers
  Nimbus' `Http` client on PAM (`PamTransport`), which follows up to 5 redirects by default.
- **Security:** on macOS, a connection the application's boot opened on the fd number of a TCP or
  UDP socket the process inherited (one its supervisor passed, closed by the boot) is no longer taken
  for the inherited socket. macOS's `fstat()` gives those sockets no device nor inode, so the boot
  snapshot named them by their fd number only, and the `PAM_WORKERS` cluster and the post-boot
  zygote let every worker share that connection, which Linux already prevented. Such a socket is
  now named by its family, type and local and peer addresses: the cluster closes the connection
  before forking, and `pam start --workers` boots the application in each worker. A stdout or stderr
  that is such a socket is recognized the same way.
- **Security:** the macOS `pam` builds its static nghttp2 1.43.0 from Ubuntu's
  `1.43.0-1ubuntu0.5` source package with its security patches, as the Linux
  builds already do. A malformed HTTP/2 frame sequence no longer aborts the
  process on an assertion (CVE-2026-27135), and the library's own limits for
  stream resets (CVE-2023-44487) and CONTINUATION frames (CVE-2024-28182)
  apply on macOS too. `THIRD-PARTY-NOTICES` names that revision, as does the
  Linux x86_64 archive's, which links Ubuntu's `libnghttp2-dev`.
- **Security:** a release fails when the PHP of a Linux runtime is behind the PHP the release pins
  (`PHP_VERSION` in `c/tools/build-static-php.sh`). The linux-aarch64 runtime ships the
  packages.sury.org `libphp` of the day, which can lag a PHP security release; it used to publish
  with the previous PHP under notes that named the new one. Pull requests get a warning. See
  `docs/php-version-policy.md`.
- **Security:** `pam start` keeps the loopback port of the task pool
  (`--task-workers`) and of each `--pool` for the whole life of the server. The
  master reserved the port, released it and let the first worker bind it after the
  application booted, and released it again while the only worker of the address
  waited for its restart (`--restart-backoff`). In either window another local user
  could bind the port and receive the task token with every task (whose answer the
  Octane task dispatcher unserializes) or the pool's requests. The master now hands
  its reserved socket to the first worker that claims the address, and holds the
  port with a bound socket that does not listen while no worker serves it, so
  connections are still refused as before.
- **Security:** the Linux x86_64 engine (`libexec/pam-engine`, the process that
  serves HTTP) is a position-independent executable with full RELRO, so ASLR
  moves its code and its GOT is read-only once it runs; 2.2.29 to 2.2.34
  linked it at a fixed address with lazy binding. The aarch64 `lib/libgd.so.3`
  is linked with `-z now` too, and packaging refuses an engine, `libphp.so` or
  source-built library without this hardening. Each command starts about 1 ms
  later.
- **Security:** an exception from `Pam\Http\Client` (refused connection, timeout, TLS, cancellation)
  no longer carries the URL, the request headers or the body in its trace arguments: a token in the
  path or the query and an `Authorization` header used to reach error reporters (Sentry, Flare) and
  debug pages that read `getTrace()`. The same `#[\SensitiveParameter]` now covers the data given to
  `Pam\Async\write()`, the context options of `Pam\Async\connect()`, the response head and body the
  client parses, the passwords and tokens of `Pam\Redis\Client`, `Pam\WS\RedisStreamsAdapter` and
  `Pam\WS\NatsAdapter` (and its `CONNECT` frame), and the DSN and password of
  `Pam\Database\IsolatedPdoPool`.
- **Security:** an exception a handler creates no longer carries the incoming request in the trace
  arguments of the runtime frames that dispatched it: the `Authorization` and `Cookie` headers, the
  query string, the body and the prebuilt `$_SERVER` of an HTTP request (native server, embedders'
  `Runtime::beginHttpDispatch()` and PSR-15 dispatch), and the payload of a WebSocket event. Error
  reporters that export frame arguments (Sentry's `vars`) sent them out. `#[\SensitiveParameter]`
  also covers the headers, query and body given to `Pam\Http\Request`, the headers and body of a
  `Pam\Http\ClientResponse`, and the header values, cookie value and JSON data given to
  `Pam\Http\Response`. `Request::json()`, `ClientResponse::json()` and `Response::json()` throw
  their `JsonException` from their own frame, so `json_decode()`'s and `json_encode()`'s frame no
  longer shows the body; the message and code are unchanged.
- **Security:** a project from `pam init --template web` sends a strict
  `Content-Security-Policy` (`SecurityHeadersMiddleware::DEFAULT_CSP`: scripts,
  styles and form targets from its own origin, no framing, no plugins) on its
  login, registration and password reset pages. It sent none, so the first
  unescaped value written in a view could run a script. The layout's styles
  moved from an inline `<style>` to `resources/css/app.css`, served at
  `/app.css` with an `ETag`, so the policy needs no `'unsafe-inline'`. A test
  in the new project (`tests/Feature/ContentSecurityPolicyTest.php`) fails if
  the header goes away or a view gains inline code.
- **Security:** a worker no longer hands ext/session's `SID` constant from one request to the next.
  PHP defines `SID` on the first `session_start()` and keeps it until the end of the PHP request,
  which a PAM worker never reaches between requests, so with `session.use_only_cookies=0` a page
  that printed `SID` without starting a session showed the previous client's session ID (the
  analogue of FrankenPHP's GHSA-6ch7-hcgm-ch56). The runtime empties `SID` after each request and
  gives a suspended request its own value back when it resumes.
- **Security:** without OPcache, parsing query strings and form bodies no longer grows a worker's
  memory for good. `parse_str()` interns the variable names, and the request's interned strings
  are only freed when the PHP request ends, so every unique key stayed in memory (8 MiB per
  100,000 keys; the analogue of FrankenPHP's GHSA-m453-c8jm-qhv7). The runtime now parses them
  with PHP's own rules (`arg_separator.input`, `max_input_vars`, `max_input_nesting_level`, the
  input filter) without interning the names. OPcache is on by default, and its own handler already
  avoided this; `opcache.enable=0` and engines built without OPcache were affected.
- Two `pam` started at the same instant on one port no longer both serve it,
  or both fail: with `PAM_WORKERS=N` or `pam start`, both could pass the
  free-port check before either listened, then split the connections; a
  single pam could see both `listen()` calls fail at once (`SO_REUSEADDR`), so
  neither served. A per-user lock on the address, taken before the check or
  the bind, lets one serve and stops the other with `PAM-E008` (exit 70). It
  is released when the pam exits, `kill -9` included, and a single pam
  releases it with its listener when it starts draining, so a pam started
  meanwhile serves (Linux: an abstract unix socket
  `@pam/listen/<uid>/<host>:<port>`; macOS: `flock(2)` in the user's temporary
  directory).
- **Fixed:** outside a request (`pam script.php`, boot code), `File::read()` of
  a directory returned `""` with a PHP notice instead of throwing, and a missing
  file or directory in `File::read()`/`File::write()` printed a PHP warning
  before the `RuntimeException`. The blocking fallback now fails like the
  native operation inside a request: a `RuntimeException` ("cannot read
  <path>: Is a directory", "cannot inspect <path>: No such file or directory",
  "cannot write <path>: …"), and no notice or warning.
- **Changed:** `pam start` takes the first argument that is not an option as
  the script wherever it comes, so `pam start --workers 2 app.php` serves
  `app.php`. Before, a script after an option was silently passed to
  `index.php` as `$argv[1]` (or failed with PAM-E001 when there was no
  `index.php`). A second script-like argument before `--`, as in
  `pam start a.php --workers 2 b.php`, now stops with PAM-E004 and the hint
  `pam start <script.php> [options] -- [args]`: arguments for the script go
  after `--`, as `pam start --help` shows.
- **Changed:** the HTTP access log (`accessLog`, and the 5xx lines logged
  without it) writes `[FILTERED]` in place of the values of the query
  parameters `token`, `access_token`, `refresh_token`, `id_token`, `jwt`,
  `code`, `state`, `password`, `secret`, `client_secret`, `api_key`, `apikey`,
  `key`, `signature`, `sig`, `X-Amz-Signature`, `X-Amz-Security-Token` and
  `X-Amz-Credential` (case-insensitive, after percent-decoding, PHP array keys
  included, each name read the way PHP reads it). Until 2.2.39 the target was logged with its raw query string,
  OAuth codes and reset tokens included. The new `accessLogRedactQuery` server
  option takes a list of names (replacing the default list), `true` (log the
  path only) or `false` (log the query as received).
- `pam init` writes an `AGENTS.md` ([agents.md](https://agents.md/)) and a one-line `CLAUDE.md`
  that imports it in every new project (each app of a product workspace has its own), so a code
  agent learns how the project runs before it writes code: the `pam` commands of the template
  (`pam dev`, `pam test`, `pam format`, `pam lint`, the generators, `pam artisan` on Laravel,
  `pam desktop`/`pam mobile`), where routes, screens, tests and migrations live, and the runtime
  rules (worker-lifetime state, PHP through the `pam` CLI and never a bare `php`). The Laravel
  skeleton ships its own `AGENTS.md` and `CLAUDE.md` (Laravel Boost's setup, which installs PHP and
  runs `php` and `composer`); they stay, after the PAM guide and a line that maps those commands to
  `pam`. `c/cli/tests/agent-guides-test.php` fails when one of these guides cites a command that
  `pam help` does not know or a script the project does not have, and it runs every
  `pam make:* <name>` example of the guides in a copy of the project.
- **Fixed:** `pam start --workers N` (and the default worker count) reports an application whose
  boot fails once and stops, with exit code 70. When the boot threw or hit a fatal error in the
  post-boot zygote, the zygote fell back to pre-boot forking and every worker booted the application
  again: N + 1 copies of the same stack trace, interleaved, before PAM-E004. Now the zygote tells
  the master that the application failed (a message of its own, apart from the fallback), and the
  master starts no worker. A reload (`SIGHUP`) whose boot fails keeps the running generation, as
  before, without booting the new one in every worker. The pre-boot fallback stays for its other
  reasons: connections or pipes left open by the boot, a `beforeFork` hook that fails, a script that
  starts no server, more than one thread, runtime pools. An application that can only boot inside a
  worker sets `PAM_PREFORK_BOOT=engine`.
- **Fixed:** PAM-E004 for a worker that exits with PHP's 255 before readiness (`--workers 1`, and
  the `PAM_WORKERS` cluster) says the application failed while booting, and its Fix line points to
  the error printed above instead of `pam doctor`, which cannot show it.
- CLI: a package's `bin` command (`extra.pam.commands.*.bin`, such as `pam mobile`, `pam ios:*`
  and `pam desktop`) gets the host's PHP configuration back, as the docs say. It received
  `PHP_INI_SCAN_DIR=""`, and an empty scan directory turns `conf.d` off: a system `php`, Composer
  or phpstan the tool started loaded 22 modules instead of 61 on Ubuntu (no `pdo_mysql`,
  `mbstring`, `curl`, `intl`). Now `PHPRC` and `PHP_INI_SCAN_DIR` are what the user had before
  the `pam` launcher pinned PAM's (it saves them as `PAM_HOST_PHPRC` and
  `PAM_HOST_PHP_INI_SCAN_DIR`), or absent. `script` commands keep PAM's own `php.ini` and
  `conf.d`.
- **Fixed:** the JSON records that the C runtime writes itself (`php_request_timeout`
  and `php_request_timeout_ignored` from the watchdog, `runtime_internal_error` and
  `trusted_proxies_wildcard` from the edge) are written with one `write(2)` of at most
  4096 bytes, like the PHP runtime's records since 2.2.33. `fprintf` sent them to the
  unbuffered stderr in 128-byte pieces, so under load the lines of other workers
  landed inside the timeout record of a stuck worker and a log collector lost it. A
  record that would not fit keeps its fields, cuts its message on a character and
  adds `"truncated": true`.
- **Fixed:** an HTTP handler's output buffers survive the async waits of the
  request. An `ob_start()` opened before `Pam\Async\delay()`, `Pam\Http\Client`
  or another Pam operation is still open afterwards, at the same level and with
  its callback. Before this fix, its contents were merged into the runtime's
  buffer and the next `ob_get_clean()` closed the runtime's buffer, so the
  client got an empty `200` and the body went to the worker log. While a
  request waits, its buffers leave the worker's output stack, so concurrent
  requests on the worker neither see nor close them.
- **Fixed:** output that an HTTP handler sends below its last buffer reaches
  the response body, as under PHP-FPM. This happens when Symfony's and Leaf's
  `Response::send()` end every buffer down to level 0 outside the `cli` SAPI.
  The worker used to print that output to its log and answer an empty `200`.
- **Fixed:** output buffers that an HTTP handler leaves open when it returns
  are flushed into the response body through their callbacks, as at the end
  of a PHP-FPM request. They used to be discarded, so the client got an empty
  `200`. A handler that throws still answers with the error body.
- **Fixed:** after a request sent output below its last buffer, later requests
  on the same worker no longer see the output as already sent.
  `ini_set('zlib.output_compression', …)` used to fail with "headers already
  sent" for the rest of the worker's life.
- `fclose(STDOUT)`, `fclose(STDERR)` and `fclose(STDIN)` in a script (`pam script.php`, `pam -r`)
  close fd 1, 2 or 0, as php-cli does. The constants were copies of the descriptors (what
  `php://stdout` opens outside the CLI SAPI), so a process reading the script's output saw EOF only
  when the script exited, and the next file opened did not take fd 1. A server keeps its standard
  descriptors: one the script closed gets `/dev/null` before the listeners open, and a request
  handler's `fclose(STDOUT)` closes only its copy, as before.
- **Fixed:** a `HEAD` response whose body the application emptied without declaring a length (Laravel
  through Symfony's `prepare()`, the Nimbus router) no longer carries `content-length: 0`, which is not
  the size of the `GET` body (RFC 9110 §8.6): it has no `content-length`, on HTTP/1.1, HTTP/2 and
  HTTP/3. A declared length and the length of a body PAM drops are kept as before. HTTP/3 now keeps
  the declared length too; it used to send `content-length: 0`.
- `Pam\Http\Client` refuses a header array with an int key before it connects: a list of curl-style
  lines (`['Authorization: Bearer t']`), a line appended with `$headers[] = '…'`, or a numeric name
  such as `['123' => 'x']`. The error is now "HTTP headers must be keyed by name, not a list of
  'Name: value' lines; numeric header names are not supported." instead of "HTTP header names must
  be strings.", raised after the connection was opened. A line sent as a header value could not be
  recognised by the cross-host redirect check, so numeric names stay unsupported in the client.
- **Fixed:** `pam init --starter` only applies to the templates that build a starter screen,
  `native-ui` and `product`. With any other template, `--starter` now fails with `PAM-E005`
  (`--starter applies to --template native-ui or product`). Before, it was dropped without a
  word, so `pam init app --template native --starter chat` exited 0 with the core Hello screen. An
  interactive `pam init --template native` no longer asks for a starter it does not build, and a
  `native` project's `pam.json` no longer records `native.starter`. The `pam.json` schema makes
  `native.starter` optional. `pam help init` shows `--template api` in its first example.
- The macOS release archives no longer carry the PAM Native SDK checkout's
  `.git` directory in `share/pam/native` (about 25 MB of every v2.2.38 macOS
  archive, downloaded by each install and self-update). Both packaging
  scripts now fail when the packaged SDK holds a `.git` entry or a `build`
  or `build-*` directory (`scripts/check-native-tree.sh`).
- `pam make:migration` also takes a snake_case name, as Laravel's does and as `pam help make` shows
  (`pam make:migration create_users_table`); it refused every name that was not PascalCase. A
  snake_case name is the migration's file name as typed (`add_2fa_to_users`).
- `pam init --template native` writes `"$schema": "vendor/pushinbr/pam-native/packages/native/resources/pam-native.schema.json"`
  in `pam-native.json`, where `pushinbr/pam-native` ships the schema. The path it wrote,
  `vendor/pushinbr/pam-native/resources/...`, never existed, so editors found no schema for
  completion and validation of the manifest. Existing projects can change the line by hand.
- **Fixed:** the test that `pam init --template native` and `--template native-ui`
  generate mounts the first screen (`tests/HelloTest.php`, the same pattern as
  the `product` template). It used to check only that `pam-native.json` and
  `index.php` exist, so a screen with an unknown component tag, a missing event
  handler or a `p-model` without its state passed `pam lint`, `pam test` and
  `pam mobile prepare`, and failed only on the device or in `pam dev`. Now
  `pam test` fails with the error and the line of `src/Hello.pam`. Existing
  projects can copy the file from a new `pam init`.
- A Nimbus application without `pam.json` (`composer create-project pushinbr/nimbus-skeleton`) is
  recognised as a PAM API project: `pam make:*`, `pam lint`, `pam format`, `pam info`,
  `pam commands`, `pam clean` and `pam test` answered that they must run inside a PAM project.
- A header with a numeric name, such as `123` (a valid HTTP token), no longer turns the response
  into a 500. PHP stores such a name as an int array key, and the runtime passed it to
  `strtolower()` under strict types: a PSR-15 response with `withHeader('123', …)` failed with a
  `TypeError`, as did a Laravel response with that header.
- **Added:** head sampling with OpenTelemetry's `OTEL_TRACES_SAMPLER` and
  `OTEL_TRACES_SAMPLER_ARG` (`always_on`, `always_off`, `traceidratio` and
  `parentbased_` with each of them; `parentbased_always_on` by default). The decision sets
  the sampled flag of the `traceparent` PHP receives and whether the server span is
  exported; `traceidratio` uses the specification's threshold on the trace id's 56 low bits.
  The runtime used to ignore both variables, export every server span and hand PHP a sampled
  `traceparent`, so `OTEL_TRACES_SAMPLER=parentbased_traceidratio` with a ratio of `0.1`
  still traced every request. An unknown sampler or an invalid ratio is reported on stderr
  (`otel_traces_sampler_invalid`) and falls back to the specification's default. Reserved
  flags of an incoming `traceparent` are no longer passed on.
- **Fixed:** the install's `bin/php` answers the PHP CLI flags that IDEs and
  tools use to detect and check the interpreter: `-v`, `-m`, `-i`, `--ini`,
  `-l` (one or more files, or stdin) and their long forms, with the PHP CLI's
  output and exit codes (`-l` exits 255 on a syntax error and, like the PHP
  CLI, opens only local files without an `include_path` search; it also
  honours `open_basedir`; a directory is reported as a file it cannot open,
  where the PHP CLI says it has no syntax errors). PhpStorm's CLI interpreter and VS Code's
  `php.validate` work with it. They failed with `PAM-E001 cannot open -v`
  before. `bin/php --version` prints the PHP version line (`PHP 8.5.x (cli)
  …`); `pam --version` still prints the PAM version, and `pam -v`, `-m`, `-i`,
  `--ini` and `-l` answer like `bin/php`.
- **Fixed:** `pam -r` reports an uncaught exception, an uncaught `Error` (such
  as a call to an undefined function) and a parse error like `php -r` does:
  `PHP Fatal error:  Uncaught …` or `PHP Parse error: …` through the error
  handler, and exit status 255. Before, the first two printed nothing and
  exited 0, and a parse error exited 70 without a message, so a failing
  `pam -r` step in CI or a deploy script passed as a success.
- **Fixed:** `pam -r` passes script arguments as `php -r` does. The `--` that
  separates the code from its arguments no longer reaches `$argv` (and
  `$argc`), and `$argv[0]` is `Standard input code` instead of
  `<cwd>/Command line code`, so a tool that runs `php -r '…' -- args` through
  the `bin/php` launcher no longer gets its arguments shifted by one. In the
  same way, `pam -f script.php -- args` drops that `--`, and `pam -- args` runs
  the script read from stdin with `args`. Composer autoload for `-r` code is
  still found from the current directory.
- **Fixed:** a script whose output can no longer be written (stdout is a
  closed pipe, as in `pam script.php | head -c1`) stops with exit status 255,
  as with the PHP CLI. It exited 0 when run from a file and 70 with `pam -r`.
  With `ignore_user_abort(true)` the script now goes on after the failed write
  instead of retrying it forever.
- **Fixed:** `pam start --php-extension opcache` (and `"opcache"` in
  `php_extensions` of `pam.toml`, as the process manager docs showed) no longer
  logs `PHP Warning: Failed loading Zend extension 'opcache'` at every worker
  boot and recycle. OPcache is part of the PHP 8.5 engine, so the name is
  accepted and nothing is loaded for it; OPcache stays on as before.
- **Fixed:** a `Pam\Task\ProcessPool` timeout now kills the whole process tree
  (`sh -c`, `npm run`, hooks) instead of only the direct child; before,
  `posix_setpgid()` ran after `exec` and always failed, and grandchildren
  outlived the timeout. `run()` on the request Fiber spawns through the
  runtime's native process operation (the one behind `Pam\Process\Command`):
  the child gets its own process group, the timeout signals the group, and
  processes the command leaves in it are killed when it exits, like
  `Command::run()`. Other callers (futures, CLI scripts) keep the child in the
  caller's process group, so Ctrl+C and a closed terminal still reach it; on
  timeout the pool signals the child and every descendant it finds (`/proc` on
  Linux, `ps` elsewhere), also the ones re-parented during the grace period.
  `maxOutputBytes`, the truncation flags and `terminationGrace` behave as
  before on both paths. The native process operation gains
  `terminationGraceMs`, `drainOverflow` and the `stdoutTruncated` /
  `stderrTruncated` result fields; `Command::run()` is unchanged.
- **Fixed:** trace ids and span ids in the runtime's `traceparent` come from `getrandom(2)`
  for every request. They used to be the clock, the worker pid and a request counter, so an
  OpenTelemetry ratio sampler on the trace id (`OTEL_TRACES_SAMPLER=traceidratio`, the
  Collector's `probabilistic_sampler`) kept no trace below a ratio of about 0.99, two replicas
  whose workers had the same pid could produce the same trace id, and `telemetryHeaders`
  showed the pid and request count. A new trace carries the flags `03` (sampled and random,
  W3C Trace Context level 2). An incoming `traceparent` with an all-zero trace id or parent
  id now starts a new trace instead of being continued.
- **Fixed:** `/ready` of the admin control plane no longer answers 503 for about
  100 ms when `--max-requests` recycles a worker. The master retired the old
  worker as soon as its replacement reported ready, a few milliseconds before the
  replacement published its own Ready state, and a health snapshot taken in
  between counted neither (`readyWorkers 0/1`, or 7 of 8). A load balancer or a
  Kubernetes readiness probe with a failure threshold of 1 could take the node out
  on a recycle. The replacement now takes over once it is counted as Ready; the old
  worker keeps serving until then.
- **Removed:** the unused internal `Pam\Internal\Runtime::dispatchHttp()` compatibility entry point,
  broken since the binary dispatch envelope; embedders use the suspend/resume protocol.
- `Pam\Http\Response::json()` keeps the status set before it: `->status(201)->json($data)` now
  answers 201, as `->status(201)->send($body)` already did. `json()` reset the status to 200
  unless it got one, so an error or creation answered with `status()` first went out as 200 with
  the error in the body. The second argument is now `?int $statusCode = null` and still wins when
  given (`->json($data, 201)`); `->json($data)` alone still answers 200. Code that called
  `status()` and then relied on `json()` resetting it to 200 must pass `200` explicitly.
- Fix: `pam self-update` and `pam self-update --check` without a version no longer fail when the
  anonymous GitHub API rate limit (60 requests an hour per IP) is used up, as on shared CI
  runners and office NAT. When the API fails or answers 403/429, the CLI reads the release tag
  from the redirect of `https://github.com/push-in/pam/releases/latest` (without following it);
  the release must still carry its signed update manifest. `GH_TOKEN` or `GITHUB_TOKEN`, when
  set, goes as a bearer token only to `https://api.github.com`; a mirror set in
  `PAM_RELEASE_API_URL` gets `PAM_RELEASE_API_TOKEN` instead. The token is passed to curl from a
  `0600` file, never in `argv` or the output. When neither lookup works, the error is the new
  `PAM-E009` (network), not `PAM-E005` (usage), and its fix says whether the rate limit was the
  cause and how to install a named release (`pam self-update vX.Y.Z`).
- Fix: on a build with every PHP extension built in (the Linux x86_64 release), `pam start
  --php-extension NAME` no longer loads a module from outside the install. PHP's `extension_dir`
  there was the distribution's `/usr/lib/php/20250925`, so a name that is not built in loaded the
  `php8.5-*` package of the machine, a module built for another PHP, right after `PAM-W001` said
  the option had no effect. Such names are no longer passed to PHP, and `PAM-W001` lists them as
  ignored. `extension_dir` now defaults to the install's `lib/php/extensions` on those builds;
  `php.ini`, a `PAM_PHP_INI_SCAN_DIR` file and `-d` still set it, and an `extension=` line of your
  own still loads what it names (give it an absolute path). Builds with shared modules (Linux
  aarch64) are unchanged.
- Runtime: a failed read or write on a stream (`Pam\Async\read()`/`write()`,
  `Pam\Stream`, `Pam\Http\Client`, `Pam\Task\ProcessPool`, the NATS adapter) no
  longer lets PHP's `fread()`/`fwrite()` notice through. Before, every write to a
  closed pipe or a refused connection logged `PHP Notice: fwrite(): … Broken pipe`
  next to the `RuntimeException`, and an application with an error handler that
  turns notices into `ErrorException` (Laravel, Symfony) got that instead of the
  `RuntimeException`, so `catch (\RuntimeException)` around `Pam\Http\Client`
  missed it and `ProcessPool::run()` threw when a child exited without reading
  its stdin. The exception now names the cause: `Unable to write to stream:
  Connection refused`.
- **Fixed:** `pam init --template web` turns Composer package discovery on (`new App()`), as the `api`
  template and the Nimbus skeleton do. With it off, the providers that
  nimbus-permission, nimbus-2fa, nimbus-audit and nimbus-broadcasting declare in
  `extra.pam.providers` never registered, and their README "Start here" failed with
  `Unable to resolve parameter $database`.

## 2.2.42 - 2026-12-18

2.2.41 was tagged but never released: its build stopped on the libcurl pin
below. 2.2.42 is the first release with everything in this section; install it
from 2.2.40 as usual (`pam self-update`).

- **Security:** PHP 8.5.14 and 8.4.29, the security releases of 2026-12-17, in place
  of 8.5.13 and 8.4.28: the static x86_64 engine (`c/tools/build-static-php.sh`) and
  the mobile and macOS runtime catalog (`runtime/catalog.json`), from which the
  release builds the Android runtimes and the macOS engine, and the iOS PHP runtime
  workflow publishes `runtime-ios-8.5.14-r1` and `runtime-ios-8.4.29-r1`. Both
  releases fix the same advisories, two of them in OPcache, which every PHP 8.5 engine
  of PAM turns on (the 8.4 mobile and macOS runtimes are built without OPcache):
  shared cache type confusion that can crash a worker (GHSA-846w-7xwm-8x7c,
  CVE-2026-150690) and, in the Linux engines, the only ones built with the JIT,
  JIT memory corruption after a process is terminated during a compilation
  (GHSA-72xx-jh52-448m, CVE-2026-150691). The others: `escapeshellarg()` and
  `escapeshellcmd()` bypass with legacy charsets (GHSA-8w5p-3fr7-83xp,
  CVE-2026-128988) and stale multibyte state that can hang ZTS requests
  (GHSA-m3cg-vcm6-v2vc, CVE-2026-150185), `mysqli`/PDO MySQL escaping bypass with
  gb18030 (GHSA-2pc2-jj6q-5rph, CVE-2026-151070) and mysqlnd over-reads in greeting
  and column definition packets (GHSA-588p-2r25-9crr, CVE-2026-151083), an unbounded
  loop in `DateTimeZone::getTransitions()` (GHSA-2cjx-4p9f-p5vq, CVE-2026-150739),
  session files handler path disclosure in strict mode (GHSA-8mvj-9vcm-2r68,
  CVE-2026-150728), SOAP WSDL schema references that crash PHP (GHSA-m3cq-rxj5-32q9,
  CVE-2026-151055; GHSA-2j6r-mvv5-p6pf, CVE-2026-151056), uninitialized memory from
  PDO Firebird BLOBs (GHSA-jh9v-8282-q3w8, CVE-2026-151112), temporary files left
  behind by aborted requests (GHSA-626f-5vcj-8h2p, CVE-2024-8928), and three in SAPIs
  PAM does not use (Apache module, PHP-FPM status page). The tarballs are pinned by
  SHA-256 and were checked against the release managers' keys in php.net's keyring.
  The aarch64 Linux bundle's `libphp.so` comes from packages.sury.org, which
  published 8.5.14 the same day (`8.5.14-1+debsuryorg22.04.1+1`).
- **Security:** the macOS release's PHP engine links OpenSSL 3.5.10 (was
  3.5.9, the version the Linux engine already ships) and libsodium 1.0.22 (was
  1.0.20). libsodium 1.0.21 fixed `crypto_core_ed25519_is_valid_point()`,
  which PHP exposes as `sodium_crypto_core_ed25519_is_valid_point()`. Both
  sources are pinned by SHA-256 and were checked against their maintainers'
  signatures.
- **Security:** the Linux engines use PCRE2 10.50 (was 10.49), which fixes
  out-of-bounds writes in the JIT (GHSA-46fg-xrp3-pq67, GHSA-xp6h-2mfg-88g9,
  GHSA-q9x7-hgmq-fm6m), in pattern compilation (GHSA-v3wh-xwxv-7vgr,
  GHSA-q7wc-m69v-h7mm, GHSA-x6g7-56qr-5xwv) and in the interpreter
  (GHSA-x6q9-rrjj-fq64). They are reached through a regular expression whose
  pattern comes from user input (`preg_*` with the default `pcre.jit=1`). The
  x86_64 engine links it statically; the aarch64 bundle now ships
  `libpcre2-8.so.0` built from the same source (`c/tools/build-pcre2.sh`, JIT
  on) instead of the build container's packages.sury.org one, which was still
  10.49. The tarball is pinned by SHA-256 and was checked against Nicholas
  Wilson's signing key listed in PCRE2's `SECURITY.md`. The macOS engine and
  the Android and iOS runtimes still use the PCRE2 that PHP bundles (10.44)
  until a later release builds them against 10.50; the two advisories that
  reach it without the JIT (GHSA-x6q9-rrjj-fq64, GHSA-x6g7-56qr-5xwv) need an
  application that passes a pattern from user input to `preg_*`.
- **Security:** the x86_64 engine's libcurl is built from Ubuntu's
  `7.81.0-1ubuntu1.32` source package (was `1ubuntu1.30`), published to
  jammy-security on 2026-12-17. It fixes a use-after-free of MIME headers
  after an easy handle is duplicated (CVE-2026-125700) and a netrc lookup
  that could return the password of a different login for the same host
  (CVE-2026-8926). The third fix in that revision (CVE-2026-111951) is in the
  curl command-line tool, which PAM does not ship. The `.debian.tar.xz` is
  pinned by the SHA-256 of jammy-security's signed Sources index, and the
  release still fails while jammy publishes a newer curl revision than the pin.

## 2.2.40 - 2026-12-17

- **Security:** a request's `Proxy` header no longer becomes
  `$_SERVER['HTTP_PROXY']` (httpoxy, CVE-2016-5385). Some HTTP clients and
  libraries read `HTTP_PROXY` as the operator's proxy setting, so a client
  could pick where the application's outgoing requests, and the credentials
  they carry, were sent. Guzzle before 7.19.1 and 8.8.1
  (GHSA-jxpx-53gf-mvvw) does this when `PHP_SAPI` is `cli`, which is the case
  for `pam artisan`, `pam start artisan` and Laravel Octane workers
  (`PAM_CLI_MODE`); update Guzzle as well. As in Apache, nginx and Go's CGI
  fixes, the header stays out of `$_SERVER`, in the native server and in the
  embedder entry points. `Pam\Http\Request::getHeader('proxy')`, Nimbus and
  PAM's PSR-7 requests still see it; Laravel and Symfony requests, built from
  `$_SERVER`, no longer see it either, as behind nginx or Apache with the
  httpoxy fix. The `HTTP_PROXY` environment variable (`getenv()`) is
  unchanged.
- **Fixed:** `pam self-update` updates the installation that runs it. An
  installation made with `PAM_INSTALL_DIR` and `PAM_BIN_DIR` (as in
  `docs/production.md`) and updated from a shell that no longer exported them
  got a second copy under `~/.local`, printed "PAM update complete", and its
  `pam` kept the old release, so `pam self-update --check` kept offering the same
  version. The update now passes the running release's directory and the `pam`
  link on `PATH` that runs it to the installer; exported variables still win. It
  fails before downloading when those directories are not writable, and fails
  instead of printing "complete" when the `pam` that ran it still runs the old
  release. Installations under a prefix updated by 2.2.39 or earlier: run the
  installer once with `PAM_INSTALL_DIR` and `PAM_BIN_DIR` to reach this release,
  and remove the stray `~/.local/share/pam/v*` copies and `~/.local/bin/pam` link.

## 2.2.39 - 2026-12-15

- **Security:** the OPcache file cache of one-shot runs is used only in a cache
  directory of the user running `pam` that nobody else can write, and with no
  directory above it, from `XDG_CACHE_HOME` or `HOME` (from `/` for root), that
  another user could swap. PHP loads cached opcodes without checking who wrote
  them, so a cache directory another user could write (a shared `HOME=/tmp`,
  `sudo -E pam` with a user's `HOME`) ran that user's code.
- **Security:** the Nimbus skeleton's `Dockerfile` and the Helm chart in `deploy/helm/nimbus`
  default to the current PAM release instead of 2.2.26, which lacked the security fixes
  of 2.2.27 to 2.2.38. `docker build .` without `--build-arg PAM_VERSION=…` installed 2.2.26, and
  the chart pulled the `nimbus-skeleton:2.2.26` image unless `image.tag` was set. CI now fails
  while either default differs from `PAMC_VERSION`, so the version pull request moves them with
  every release.
- **PAM Native:** the PHP 8.5 Android runtime is built without the OPcache JIT and without the
  huge-code-pages stub, on every ABI. The PAM Native host already turned the JIT off at startup, so
  it was dead code, and the stub's 2 MiB-aligned section padded every app's native library with
  zeros. OPcache stays on as the bytecode cache. An empty app's arm64 library goes from 9,708,368
  to 8,213,568 bytes, and to 7,605,696 bytes with the packed relocations of PAM Native 1.58.0.
  PHP behaviour does not change.
- **Fixed:** one-shot runs (`pam -r`, `pam script.php`, `pam artisan`) no longer
  die with `opcache.file_cache must be a full path of an accessible directory`
  (exit 254) when the cache directory cannot be created or written, as with a
  read-only `HOME` (`docker run --read-only`, the `nimbus-skeleton` image health
  check, systemd `ProtectHome=`); they run without the OPcache file cache.
  Affected 2.2.29 to 2.2.38.
- The Nimbus skeleton image sets `PAM_OPCACHE_FILE_CACHE=0`, so its `pam -r` health check works
  with a read-only root filesystem.

## 2.2.38 - 2026-12-14

- **Security:** the Linux x86_64 engine builds libssh2 (curl's SCP and SFTP) from Ubuntu's
  `1.11.1-1ubuntu0.26.04.4` source package, with its security patches, instead of the 1.11.1
  release 2.2.37 compiled as published. That release lacks the fixes of 2026, which upstream has
  only on its development branch: a server could overflow the client's heap before
  authentication (CVE-2026-55200, CVE-2026-66035, CVE-2026-66033 in AES-GCM on OpenSSL), and
  CVE-2026-55199, CVE-2026-66032, CVE-2025-15661, CVE-2026-58050, CVE-2026-58051 and
  CVE-2026-7598 cover SFTP, public key and user authentication parsing. PHP code that opens an
  `sftp://` or `scp://` URL with curl, or passes a user's URL to curl without restricting
  `CURLOPT_PROTOCOLS_STR`, was exposed to a hostile server. `curl_version()` still reports
  `libssh2/1.11.1`, and `THIRD-PARTY-NOTICES` names the Ubuntu revision. A release now also fails
  while Ubuntu 26.04 publishes a newer libssh2 revision than the build's.
- **Security:** a response from a PSR-15 handler follows the rules of `Pam\Http\Response`: a status
  outside 100-599, a header name that is not an HTTP token or a header value with CR, LF or NUL
  makes the request fail with 500 (logged as `Unhandled request exception`) instead of reaching the
  client. A PSR-7 implementation that does not validate header names let a name such as
  `"X-A\r\nSet-Cookie: ..."` add a header to the response (response splitting), a NUL in a value
  went out as it was and status 700 was written as `HTTP/1.1 700`. The HTTP/1.1, HTTP/2 and HTTP/3
  writers also drop any header whose name is not a token or whose value has CR, LF or NUL,
  whichever PHP code produced it.
- **Security:** a WebSocket client's invalid messages no longer flood the log. A message that is
  not JSON, not a JSON object, has no `event`, names an event with no handler, carries an
  acknowledgement id that is neither a string nor an integer, or is binary with no binary handler
  is the client's error: it gets the `error` event as before, and the log gets one `warning`
  (`Invalid WebSocket message`) instead of an `error` (`Unhandled WebSocket exception`). The event
  name in that line is cut to 128 bytes, where a 900 KB name made a 900 KB line. The 11th such
  message within 60 s closes the socket with 1008 (policy violation, reason `too many invalid
  messages`) and logs one more `warning`; nothing the client sends while the close completes is
  logged. Before, four unauthenticated sockets wrote 104 MB of `error` lines in 1.2 s, and a
  socket stayed open through any number of them. An exception thrown by the application's own
  handler is still an `error` line, and does not count.

## 2.2.37 - 2026-12-12

- Ecosystem: the catalog lists `pushinbr/pam-native-credentials` (Android Restore Credentials),
  so the ecosystem certification covers it. The 2.2.36 release build stopped because the plugin
  had a release and was not in the catalog yet.
- **Changed:** the Linux x86_64 engine builds libcurl (Ubuntu's 7.81.0 source package, the same
  release as before) and OpenLDAP's client (2.6.16) from source on its OpenSSL, with libssh2 and
  libpsl, instead of linking Ubuntu's archives. Those linked eight LGPL libraries into the
  Apache-2.0 engine (GnuTLS, Nettle, GMP, libtasn1, libssh, librtmp, libidn2 and libunistring),
  and with GnuTLS a second TLS stack. The only LGPL code the engine links is now PHP's own
  libbcmath and libmbfl, and `THIRD-PARTY-NOTICES` lists the libraries earlier releases linked,
  with their source packages. For PHP code: `curl_version()` reports `libssh2/1.11.1` for SCP and
  SFTP, and no longer `rtmp` nor IDN, so a host name outside ASCII must be passed in its ASCII form
  (`idn_to_ascii()`). Every other protocol and feature stays, NTLM and Kerberos included.
- A second `pam` on the port of one that is already serving stops with `PAM-E008`
  (exit 70), as in PAM 2.2.28, in `pam script.php`, `PAM_WORKERS=N` and
  `pam start`. From 2.2.29 to 2.2.35 it started without an error and the kernel
  split the connections between the two, because every listener had
  `SO_REUSEPORT`. A single-process server no longer sets `SO_REUSEPORT`, and a
  cluster checks the port with a bind without it before its workers listen. A
  busy port in `pam start` is now `PAM-E008` instead of `PAM-E004`.
- Security: the release build checks the Ubuntu source packages the x86_64 engine builds from
  (curl and libxslt) against jammy-security and jammy-updates, and a release cannot go out while
  Ubuntu has already shipped a newer revision of either, so a security fix in those packages no
  longer waits for someone to notice it.

## 2.2.36 - 2026-12-12

- Not published: superseded by 2.2.37, which ships these changes. The `v2.2.36` tag stays, but its
  release build stopped at the ecosystem inventory check and published no binaries.

## 2.2.35 - 2026-12-11

- Runtime: `pam start --workers N` on macOS no longer fails to boot, now and then, with
  `cannot adopt the listener … (reply: Protocol error)` and `PAM-E004 … exited before readiness`
  after the post-boot zygote fell back to pre-boot forking. The master sent a worker's first spawn
  command while the zygote was still booting; a zygote that falls back exits without reading it,
  and the worker channel left in flight there could take the channel of the next worker with it
  in the Darwin kernel, which then read end-of-file instead of its listener. The master now waits
  for the zygote to boot or fall back before the first spawn. A worker that still reads
  end-of-file there exits with status 75, and the master starts it again (twice per generation at
  most) instead of failing the boot or the reload.
- **Security:** the runtime rate limit (`rateLimitPerSecond`) keys an IPv6 client by its network, a /56 by
  default (`rateLimitIpv6Prefix`, 32 to 128; 128 keeps one bucket per address), so all the
  addresses of one customer network share a bucket as an IPv4 client does. IPv4 addresses written
  as IPv6 (`::ffff:a.b.c.d`, `64:ff9b::a.b.c.d`) count as the IPv4 client. When the table of
  65,536 clients per worker is full, the client seen least recently makes room for the new one.
  `$_SERVER['REMOTE_ADDR']` still has the full address. The idle sweep now visits only expired
  clients.
  Deployments where unrelated users share a /56 can set `rateLimitIpv6Prefix` to 64 or 128 (see
  `docs/production.md`). The limiter stays off by default.

## 2.2.34 - 2026-12-11

This release changes what the release archives contain. Both Linux targets build GD and its AVIF
codecs from pinned sources, which replaces Ubuntu jammy's libavif, libaom and dav1d (their CVE
fixes ship only through Ubuntu Pro) and drops libheif and its codecs. The Linux archives no longer
contain GPL code, and every archive, Linux and macOS, ships `THIRD-PARTY-NOTICES` with the
license text of each bundled component. PHP code sees no change except that
`imagetruecolortopalette()` can pick slightly different colors.

- **Security:** GD is built from source on both Linux targets: libgd from Ubuntu's 2.3.3-17ubuntu2
  source package (its patch series, CVE-2026-9672 included) without HEIF, and AVIF through
  libavif 1.4.2 with libaom 3.15.3 (encoder) and dav1d 1.5.5 (decoder), all pinned by SHA-256 in
  the new `c/tools/build-gd.sh`. jammy's libavif 0.9.3 (CVE-2025-48174, CVE-2025-48175), libaom
  3.3.0 (5 encoder CVEs) and dav1d 0.9.2 get fixes only through Ubuntu Pro. `lib/` ships one
  `libavif.so.16`, with the codecs inside and only libc and libm as dependencies, instead of
  `libavif.so.13`, `libaom.so.3`, `libdav1d.so.5`, `libgav1.so.0`, `libyuv.so.0` and 14
  `libabsl_*`. On x86_64, `pam` still loads it on the first AVIF call. On aarch64, the shared
  bundle replaces packages.sury.org's `libgd.so.3` with this one (same 250 exported symbols, so
  PHP's `gd.so` loads it unchanged) and so also drops libheif, libde265, libx265 and libnuma:
  11.5 MB of `lib/` become 7.8 MB.
- **Security:** the Linux x86_64 release no longer ships libheif and its codecs (`libheif.so.1`,
  `libde265.so.0`, `libx265.so.199`, `libnuma.so.1`; 17 MB of `lib/`). PHP has no HEIF function,
  so libgd's HEIF code was never linked into the static engine and nothing loaded them, but they
  sat in every installation with Ubuntu jammy's versions, whose security fixes (10 for libheif,
  14 for libde265) ship only through Ubuntu Pro. `c/src/static_lazy.c` drops its `heif_*`
  trampolines: should a PHP release start calling libgd's HEIF code, the link fails instead of
  `pam` aborting on a missing library. AVIF is unchanged (`imageavif()`,
  `imagecreatefromavif()`, `imagecreatefromstring()`).
- **Changed:** the Linux release archives no longer contain GPL code. The x86_64 engine linked
  libimagequant (GPL-3.0-or-later) through libgd, and the aarch64 `lib/` shipped
  `libimagequant.so.0`, `libtiff.so.5` and `libjbig.so.0` (jbigkit, GPL-2.0-or-later), inside an
  archive licensed as Apache-2.0. libgd is now built without libimagequant and without TIFF:
  `imagetruecolortopalette()` uses libgd's own quantizer, so palette images can pick slightly
  different colors than before, and nothing else changes for PHP code (ext/gd has no TIFF
  function, and `gd_info()` keeps the same keys). The x86_64 link also drops libtiff, jbigkit,
  libdeflate, libgomp, libgcrypt, libgpg-error and libkeyutils, which it listed but never used.
  The build now refuses a GPL or AGPL component, an LGPL one linked into the static engine
  unless `c/tools/third-party-static-lgpl.tsv` names it with its reason (PHP's own libbcmath
  and libmbfl are there), any SPDX term outside the reviewed allow list, and `NOASSERTION`
  unless `c/tools/third-party-noassertion.tsv` records what the package's copyright file says. `THIRD-PARTY-NOTICES`
  and `LICENSING.md` list the GPL components of the Linux archives up to 2.2.33 (libimagequant
  2.17.0, JBIG-KIT 2.1 and x265 3.5, as Ubuntu 22.04 built them), with their source packages.
- Every release archive (Linux and macOS) ships `THIRD-PARTY-NOTICES`, at its root and in
  `share/pam/`: each bundled component (PHP, OpenSSL, PCRE2, ICU, libcurl, the GD image chain,
  the Ubuntu libraries linked into the static engine or shipped in `lib/`, the compiler's runtime
  and the vendored nghttp2/nghttp3/ngtcp2) with its version, SPDX license expression and license
  text. PHP's section carries its `README.REDIST.BINS`, and the libraries PHP's source bundles
  under a license of their own (the Zend Engine, TSRM, timelib, Lexbor, uriparser, libmagic, IR,
  libavifinfo, Boost.Context's assembly, libbcmath and libmbfl) have sections of their own. PHP's license asks for its notice in every redistribution, and OpenSSL's, PCRE2's and the
  BSD-licensed libraries' licenses ask for their text next to the binary; until now the archive
  had only PAM's own `LICENSE`. The build writes the file from `c/tools/third-party.tsv` and
  fails on anything it uses that the list does not cover, or when git cannot list the vendored
  code. A development archive of `scripts/package-runtime.sh` (on a bundle from a distribution's
  PHP, whose GPL code the gate refuses) may lack the file; the release build requires it.
  `pam --version --verbose` prints the license and where the installed notices are;
  `pam --version` is unchanged.

## 2.2.33 - 2026-12-10

This release closes four security gaps in long-running workers: a Laravel application served by
`pam.php` no longer hands one visitor's Inertia shared props or cache event listeners to the next
request, an exception message that is not valid UTF-8 reaches the log instead of hiding the error,
and a worker whose PHP code hit the request deadline stops running PHP. `pam start` also stops PHP
code that keeps the thread past `requestTimeoutMs`, and the workers no longer interleave each
other's log records.

- `pam start`: the workers no longer lose each other's log records. PHP's embed SAPI wrote every
  `error_log()` line, and every JSON record of the runtime (`Pam\Observability\Telemetry::log()`,
  an unhandled exception, Nimbus' logs), with `fprintf()` on an unbuffered stderr, which goes out
  in 128-byte pieces; the workers share that stderr, so records written at the same time
  interleaved and a log collector dropped them: 10% of the records with 12 workers logging one
  300-byte line per request. Each line is now one `write(2)`. A runtime record is at most 4,095
  bytes with its newline counted out (`PIPE_BUF`, which a pipe from systemd or Docker keeps
  whole): a longer one keeps its fields, with the message and the context's strings cut on a
  character boundary, and `"truncated": true`.
- **Security:** an exception whose message is not valid UTF-8 (it often copies the request, as
  in `Failed to parse time string (…)`) reaches the log again. The runtime's log record threw
  `JsonException`, so the log showed only `HTTP dispatch protocol failure`, without the exception
  or the request ID, and anyone could hide an error from the logs with one invalid byte; with
  `exposeErrors`, the 500 page failed the same way. Those bytes now become U+FFFD.
- `pam start` and `pam script.php`: PHP code that keeps the PHP thread past `requestTimeoutMs`
  (a CPU loop, a retry loop around `usleep()`, a loop that opcache's JIT compiled) now stops
  there: it throws `Pam\Http\RequestTimedOut`, an `\Error`, so `catch (\Exception)` lets it
  through while the request's `finally` blocks and cleanups run (a framework's per-request
  state, a transaction's rollback). Code that swallows the exception and keeps the thread one
  second longer is stopped with the fatal error of `max_execution_time`. Such a loop used to keep
  running, burning CPU, until `--graceful-timeout` killed the worker, and the requests the worker
  held were reset with it, among them the next request of a keep-alive connection it had served.
  A long native call (one `sleep()`, blocking I/O) still ends only with the master's `SIGTERM`,
  and the code gets the exception when the call returns. An HTTP/2 or HTTP/3 request stopped this
  way gets a 504, whatever the application rendered from the exception.
- **Security:** once the timeout reached PHP code, the worker runs no more PHP, as after a
  bailout: the exception may have cut a cleanup short (a `finally` that had not yet cleared the
  signed-in user, a rollback after slow I/O), even when the application caught it and answered.
  The requests the worker holds get `503` with `Retry-After: 1` and the message `worker is
  restarting after a request timeout`, the worker drains, and the client retries on the
  replacement. Serving them on that engine could hand one client's request state to another.
- **Security:** a Laravel application served by `pam.php` that makes Inertia's response factory at
  boot (an `Inertia::share()` in a service provider) no longer hands one visitor's Inertia state to
  the next. Every request of the worker used that one factory: a prop that the page's middleware
  shares only with some visitors (a flash message, the signed-in user), or that a service made at
  boot shares through the factory it holds, reached the next request, whoever sent it; an
  `Inertia::scroll()` shared at boot, even inside an `Inertia::always()`, rendered the first
  visitor's data to everyone; and a
  middleware's `$withoutSsr` grew the SSR gateway's exclusions on every request. The factory and the
  gateway now go back to their boot state around every request, and Inertia's prop objects shared at
  boot, and the ones they hold, are fresh copies in each one; the props shared at boot stay
  (Laravel Octane flushes those too).
- **Security:** the Laravel bridge points the cache repositories at each request's event
  dispatcher, as it already did for database connections. A repository kept the dispatcher of
  the request that first used its store, so a cache listener that request registered with
  `Event::listen()` received the `CacheHit` and `KeyWritten` events, key and value, of every
  later request of the worker, whoever sent it, the session payload included with a cache
  session driver (CWE-200); and a listener a later request registered (`CacheHit`,
  `CacheMissed`, `KeyWritten`...) heard nothing, while the repository held that old request's
  dispatcher and container. Between requests they point at the root's dispatcher. A store
  configured with `'events' => false` stays without one.

## 2.2.32 - 2026-12-10

This release closes four security gaps: a Symfony application served by `pam` no longer renders
production errors for a terminal (CVE-2026-133762), `pam deploy:remote --init` generates
`APP_KEY` on the server, `pam composer` stops running a Composer older than 2.11.4 (2.2.34 on the
LTS line) without a warning, and the JSON Schemas name `pamphp.com` as their `$id`. `pam help`
and `--help` answer for every command, `pam mobile|desktop|sign` take a project path from
anywhere, the product template's Desktop app uses the workspace's design tokens, and the iOS and
macOS runtime builds ride out network errors.

- Build: the iOS and macOS PHP runtime builds (`runtime-builder/ios/build.sh`) ride out a network
  hiccup. Each source download retries for up to five minutes on any error, a DNS failure
  included, where `curl --retry 3` gave up after 7 s and twice delayed the 2.2.30 release on a
  macOS runner. OpenSSL and libsodium fall back to a second host of the same tarball (openssl.org,
  libsodium.org), and a download is kept only with its pinned SHA-256: a mismatch stops the
  build and never moves on to another host. `runtime-builder/ios/test-fetch.sh` checks this on
  Linux, against a local server.
- **Security:** `pam deploy:remote --init` generates the new `APP_KEY` on the server, from its own
  `/dev/urandom`, when it creates `ROOT/shared/.env`; the key no longer exists on the machine that
  runs the deploy. `--dry-run` shows the script the server runs, with `APP_KEY=<generated>`.
- **Security:** `pam composer` no longer runs a Composer older than 2.11.4 (2.2.34 on the 2.2 LTS
  line) without a word. Those are the current releases, out on 2026-12-09: 2.11.4 fixes 11 security
  issues (GHSA-9hpw-685q-356f among them), 2.2.34 ten of them. Older releases also miss earlier
  fixes such as GHSA-374h-4mh9-7rpm (2.11.3, 2.2.33) and CVE-2026-84361 (2.10.3, 2.2.30).
  `pam composer` used whatever it found first and never updated it: the copy it cached on first use
  stayed as it was, and Ubuntu's `composer` 2.9.5 on `PATH` is affected by eight advisories that
  Packagist lists. Now the cached copy updates itself with `composer self-update` (signature checked
  by Composer), an older `composer` on `PATH` is passed over for a verified download, and
  `PAM_COMPOSER`, an explicit choice, runs as set. Each case below the floor prints
  `! WARNING [PAM-W003]`, and offline the older copy still runs. `pam doctor` shows the Composer,
  its version and its source, and `pam doctor --json` reports them as `composer`;
  `pam doctor --validate` also takes reports without the field.
- **Security:** a Symfony application served by `pam` no longer handles HTTP requests in CLI mode.
  Every HTTP request's `$_SERVER` carries `APP_RUNTIME_MODE=web=1&worker=1`, as FrankenPHP's worker
  mode sets it, unless the application set the variable (its environment or the `$_ENV` of its
  `.env`). Without it, Symfony took the embed SAPI for the CLI, so FrameworkBundle rendered errors
  for a terminal: before 7.4.24 and 8.1.12, a production error response carried the whole exception,
  with its message, file and trace (CVE-2026-133762). The process environment does not get the
  variable, so `pam exec`, `pam <script>` and child processes stay in CLI mode. Use FrameworkBundle
  7.4.24 or 8.1.12 and later.
- `pam help <command>` answers for every command that `pam --help` lists. `heap`, `fibers`,
  `connections`, `trace`, `sign`, `production`, `desktop`, `mobile` and the `make:*` generators
  had no page and failed with `PAM-E005`, whose Fix line suggested the same command. A command of
  a family without a page of its own (`make:controller`, `production:certify`) shows the family's
  page. `pam <command> --help` (or `-h`) shows the same page for every command the CLI routes,
  outside a project too. It used to fail with "unknown option" or "cannot open --help", or ran the
  command: `pam ps --help` started the process manager. A project or package command (pam-native's
  `pam mobile --help`) still answers with its own help, `pam composer --help` is still Composer's,
  and `run` outside a project is still a script path. The e2e case `cli-help-every-command` fails
  when a listed command has no help or does not answer `--help`.
- `pam mobile`, `pam desktop` and `pam sign` outside a project no longer take their own name for
  a PHP script ("cannot open mobile"). Naming the project's directory runs its command from
  anywhere, as the pam-native docs write it (`pam mobile doctor path/to/app`). Without one, they
  answer `PAM-E005` with the package they need and the `pam init --template` that creates such
  a project; inside a project without the package, with `pam composer install` or
  `pam composer require`.
- **Security:** the JSON Schemas name `https://pamphp.com/schemas/<file>` as their `$id`: the CLI
  catalog schema (`pam catalog --compat-schema`), the schemas in `docs/schemas` and the four that
  `pam init --template product` writes to `packages/contracts/schema`. They named a `.dev` domain
  the project never registered, so whoever registered it would have controlled what an editor or
  validator that resolves `$id` fetched. A test in the repository now fails on that name outside the
  changelogs. Projects made with the product template can change the `$id` of their four schemas the
  same way; nothing reads it at run time.
- `pam init --template product`: the Desktop app takes its colors from the workspace's design
  tokens (`packages/contracts/design-tokens.json`), as the Native app already did. It had a
  palette of its own (accent `#2F6B55` on `#F6F6F3`), so one workspace painted Native and Desktop
  differently, and the cross-surface check of `docs/product-visual-evidence.md` failed on the
  Desktop capture in both modes. `packages/contracts/bin/theme-css.php --desktop` writes
  `apps/desktop/src/theme.css` (custom properties, the dark values under
  `prefers-color-scheme: dark`), `src/app.css` imports it, and `composer theme` in `apps/desktop`
  regenerates it; `packages/contracts/tests/contract.php` fails when it is out of date. The home
  screen shows the Server state in its tone (danger when offline) and the contract badge in the
  focus color, like the Native screen. An existing workspace keeps its files: copy
  `packages/contracts/bin/theme-css.php`, `packages/contracts/tests/contract.php`,
  `apps/desktop/src/theme.css`, `apps/desktop/src/app.css` and the home screen from a new one.

## 2.2.31 - 2026-12-09

This release stops a worker from serving PHP after a bailout: once a request left the engine
through `exit`, `die`, `dd()` or a fatal error, the next requests on that worker ran on what it
left behind, so a Laravel application served by `pam.php` could show one visitor's page to the
next or run their writes inside an open transaction. The Linux builds take PHP from
packages.sury.org and ship PCRE2 10.49 and libxslt with Ubuntu's security fixes, a busy port is
`PAM-E008` again, the scripts of new projects run with PAM alone, and the process manager's boot
unit follows `pam self-update`.

- **Security:** Linux builds take PHP and its libraries from packages.sury.org/php: the Launchpad
  PPA they used (`ppa:ondrej/php`) is frozen since 2026-11-20 and gets no new PHP release. The
  signing key is vendored and pinned by fingerprint (`15058500A0235D97F5D10063B188E2B695BD4743`),
  and the PHP versions stay 8.5.13 and 8.4.28. libgd moves from 2.3.3-13 to 2.3.3-17 (`ext/gd`, in
  the x86_64 engine and the aarch64 bundle), with the fixes for CVE-2026-9672, a use-after-free and
  a crash when rotating palette images (`imagerotate()`), an uninitialized field when reading XPM
  images, and AVIF memory leaks: `imageavif()` no longer leaks the encoded image (163 kB per call
  for a 256x256 image with 2.2.29, so a long-running worker grew with every AVIF it wrote).
- **Security:** the Linux aarch64 runtime bundles PCRE2 10.49 instead of 10.47. 10.49 fixes
  GHSA-r9hj-j2rw-4q3m / CVE-2026-103111, an out-of-bounds write when a pattern needs more of the
  growable JIT stack that `ext/pcre` uses than it holds. The 10.47 came from the PHP build that
  `setup-php` unpacks in the release container, outside apt; the build now installs PCRE2 from
  packages.sury.org by name.
- **Security:** the static Linux x86_64 engine (new in 2.2.29) compiled libxslt 1.1.34 from its
  upstream tarball, without the security fixes Ubuntu ships for that version, so an application
  that runs `XSLTProcessor` on an untrusted stylesheet or document was exposed to
  CVE-2021-30560, CVE-2023-40403, CVE-2024-55549, CVE-2025-24855 and CVE-2025-7424
  (use-after-free, type confusion and memory disclosure in the worker). libxslt is now built from
  Ubuntu jammy-security's source package `1.1.34-4ubuntu0.22.04.5`: upstream 1.1.34 with Ubuntu's
  patch series applied in order. `LIBXSLT_DOTTED_VERSION` still reads 1.1.34; the static SDK's
  `SOURCES` names the Ubuntu revision. PCRE2 goes from 10.47 to 10.49 (GHSA-r9hj-j2rw-4q3m /
  CVE-2026-103111, reachable from `ext/pcre` with its JIT), Oniguruma from 6.9.7.1 to 6.9.10 and
  libzip from 1.7.3 to 1.12.1.
  PAM 2.2.28 used Ubuntu's patched shared libxslt. Still open in libxslt 1.1.34: CVE-2025-11731
  (low, not yet fixed in jammy) and CVE-2025-10911 (no upstream fix).
- Build: the static Linux x86_64 engine is built only from upstream sources that match a pinned
  SHA-256 (PHP, PCRE2, Oniguruma, libxslt, libzip, OpenSSL), a cached file included.
  A missing or different hash stops `c/tools/build-static-php.sh` before anything is compiled;
  before, it compiled whatever the download or the source cache held. Each hash comes from the
  upstream's own publication or signature, from Ubuntu's signed Sources index (libxslt), or,
  where there is none, from a second download. A source can name fallback URLs. The
  static SDK lists what it was built from in `SOURCES`, with the Ubuntu package versions.
  `c/tools/test-static-php-sources.sh` checks the refusal without a compiler or the network.
- The static Linux x86_64 engine no longer builds in the PECL `timezonedb` extension: PHP uses
  the newer of its own timezone database and the extension's, and the pinned 2026.3 had fallen
  behind PHP 8.5.13's 2026.6, so it changed nothing. `timezone_version_get()` reports PHP's
  database, and `get_loaded_extensions()` has one entry less. The Linux aarch64 build keeps the
  extension, now at 2026.6.
- `pam script.php` and `PAM_WORKERS=N pam script.php` print `pam: serving <url>` only once they
  listen: one process after it opens its listener, the cluster when its first worker is ready (on
  macOS, once the shared listener opens). A wrapper or a deploy script that waits for that line
  no longer takes a server that did not start for a ready one. A busy port exits with
  `PAM-E008` (exit 70), `cannot listen on 127.0.0.1:8080: Address already in use (os error 98)`,
  as in 2.2.28; 2.2.29 printed the serving line first, then a plain error, and in the cluster
  one per worker and `PAM-E004`. The cluster reports `PAM-E008` when every worker failed to
  listen; a worker that exits before it is ready for another reason still stops it with
  `PAM-E004`.
- `PAM_WORKERS` clusters and the post-boot zygote close before forking only the sockets the
  application opened, as they already did for pipes and terminals, and leave listeners open.
  2.2.30 replaced every socket of the process: one its supervisor passed before the boot became
  a fresh unconnected socket in every worker, a listener the boot opened stopped listening, and
  on macOS every start printed `pam: cannot disconnect inherited socket … (connection to family
  32)` for the sockets the system library opens before `main`. What the project's Composer
  autoload opens (an autoload `files` entry with a global database client) counts as the
  application's: it is closed before forking, and by default the zygote lets each worker boot
  the application, as for a connection the script opens.
- `pam init --template api` and `--template web` write `bin/nimbus` and `bin/migrate` with
  `#!/usr/bin/env pam`, so `bin/nimbus list` and `bin/migrate` run with PAM alone, as the
  official installer sets it up. They used `#!/usr/bin/env php` and failed with
  `env: 'php': No such file or directory` on a machine without a system PHP.
- **Security:** in PSR mode (`Runtime::registerPsrHandler`), the request URI is built from its
  parts: the host and port come from the `Host` header alone, and the request target gives only
  the path and the query. The runtime used to concatenate `scheme://`, the `Host` header and the
  target, so `Host: app.test@evil.example` reached the application with `getUri()->getHost()` =
  `evil.example`, a `Host` ending in `#` or `?` moved the path out of `getPath()`, and a port
  above 65535 failed the request with 500. In 2.2.29 the target `@evil.example/x` changed the
  host as well; 2.2.30 already answers it with 400. A `Host` header that is not a valid
  `host[:port]` now falls back to `localhost`, as a missing one does. With
  `pushinbr/pam-http-psr` 1.0.1, a request for `//evil.example/x` also reaches the application
  with the path `/evil.example/x`.
- The Android runtime bundle (`pam-android-runtime.tar.gz`) carries only the runtimes that
  `runtime/catalog.json` lists. It used to archive all of `runtime/android`, so PHP 8.5.8-r1,
  committed there by mistake and replaced by a security release, shipped in every bundle
  (11.4 MB of the 49.0 MB download) and onto the disk of every app that installed it. The
  directory is gone from the repository, and built runtimes under `runtime/android` and
  `runtime/ios` are ignored.
- Process manager: `pam startup --print` and `--install` write a unit that runs the installer's
  `pam` link (`PAM_BIN_DIR`, by default `~/.local/bin/pam`) instead of the versioned path of the
  release that wrote it, so after `pam self-update` the daemon starts the new release at boot.
  Before, it kept starting the old one, and once the installer pruned that release (it keeps the
  two before the active one) `pamd.service` no longer started. `pam self-update` now ends with what
  to run when a `pamd` started by an earlier release is running (`pam daemon stop`, then
  `pam restart <app>`; the applications keep serving in between) or when the installed unit still
  names an earlier release (`pam startup --install`). It restarts nothing by itself.
- `PAM_IO_THREADS` set to anything but `0` prints `! WARNING [PAM-W002]` once at boot: the variable
  brought back separate I/O threads from 2.2.25 to 2.2.28, and the C core has none since 2.2.29, so
  it changed nothing and said nothing. `pam start` (and so `pam up`) and a script that starts a
  server, `PAM_WORKERS` clusters included, print it; the workers serve as before.
- **Security:** once PHP leaves the engine through a bailout (`exit`, `die`, `dd()`, a fatal error,
  the end of the memory), the worker runs no PHP for another request or event: the requests it
  still holds get 503 with `Retry-After: 1`, the client retries on the replacement, and the worker
  drains and exits. The request that left skipped its `finally` blocks, so what it had set up
  stayed in the engine: with a Laravel application served by `pam.php`, the next client on that
  worker got the previous client's page (the shared view factory kept its sections) or ran inside
  its open database transaction, whose rollback then took that client's writes too. A `Pam\WS`
  event handler that bailed out, or the cleanup of a cancelled request (its client left, or it
  ran out of time), did not even make the worker drain: every later request ran on that engine.

## 2.2.30 - 2026-12-09

This release fixes what 2.2.29 broke or left open. A Laravel application served by `pam.php` no
longer carries one visitor's state into the next request, `pam start --workers N` serves
applications that open a connection or start a helper process at boot, PHP extension isolation
says where it cannot isolate, the requests queued behind a stuck worker are served instead of
reset, and `pam build` on Linux x86_64 ships ICU's data again. As with 2.2.29, desktop
applications need `pushinbr/pam-desktop` 2.4.1 or later.

- `pam build` with the Linux x86_64 release (the static build) ships ICU's data
  (`share/pam/icu`, about 29 MB). The static engine keeps it apart from the binary and reads it
  from the bundle's own `share/pam/icu`; 2.2.29 left it out, so in the bundle intl was loaded but
  `NumberFormatter` and `IntlDateFormatter` threw `IntlException`, and the build reported
  nothing (2.2.28 shipped ICU with its shared libraries). For a bundle built by 2.2.29, copy
  `<installation>/share/pam/icu` to `<bundle>/share/pam/icu`. The other releases (Linux aarch64,
  macOS) have no `share/pam/icu` and build the same bundles as before.
- `pam start`: a request that blocks the PHP thread past `requestTimeoutMs` no longer resets the
  requests queued behind it. Its client still gets the 504, but the master then killed the
  worker at once and, counting that as a crash, closed the worker's listener for the restart
  backoff: every connection waiting in it got a reset (with one worker, every request sent during
  the block). The worker is now replaced make-before-break, as with `--max-requests`: the
  replacement takes over the listener and serves those requests, and the stuck worker gets
  `SIGTERM`, serves what it had accepted once PHP returns, and is killed only after
  `--graceful-timeout`. A worker that drains on its own (the request watchdog, an engine failure)
  also no longer takes that `SIGTERM` as a second, immediate-stop signal. A stuck worker also
  stops taking connections from its siblings at once: with keep-alive clients, the replacement
  used to hand it new ones, and a handler stuck in a CPU loop never served them. A slot keeps at
  most one stuck worker draining: when its replacement gets stuck too, the earlier one is killed
  at once, so a client that keeps a handler blocking cannot pile up processes. PAM 2.2.29 is
  affected; 2.2.28 served those requests.
- An idle HTTP/1.1 keep-alive connection whose next request arrived while the worker's loop was
  held up (a handler kept the PHP thread past `headerReadTimeoutMs`) gets that request served.
  The idle timeout used to close the connection when the loop came back, with the request unread,
  and the client got a reset.
- **Security:** PHP extension isolation tells the truth about builds that cannot isolate. The
  Linux x86_64 build links every PHP extension into `pam` (new in 2.2.29), and the macOS build
  into its `libphp`, so `--php-extension`, `--isolate-php-extensions` and the extension profile of
  `pam up` and `pam.toml` left every worker with all of them, `FFI`, `curl`, `soap` and `sockets`
  included, and said nothing. They also turned off the INI scan, so a `disable_functions`
  hardening in `PAM_PHP_INI_SCAN_DIR` was dropped too. On those builds `pam start` now prints
  `! WARNING [PAM-W001]` at boot and keeps the INI scan, `pam doctor` shows the warning, and
  `pam extensions` no longer recommends the arguments.
- PHP extension isolation works again on builds that load extensions as shared modules (Linux
  aarch64, a shared build from source): `pam start` loads each requested extension from the
  install's `lib/php/extensions` (`PAM_EXTENSION_DIR`) by path, as the `conf.d` files do. 2.2.29
  wrote `extension=<name>`, which PHP looked up in the directory its build was configured with
  (`/usr/lib/php/20250925` in the Linux aarch64 release), so isolated workers started without the
  requested extensions, or with a system PHP's copies when one was installed.
- **Security:** a helper process an application starts at boot and talks to over pipes or a
  pseudo-terminal (`proc_open`, also with its `pty` descriptors) is no longer shared by the workers
  of `pam start --workers N` (forked from the booted application by default since 2.2.29) or of the
  `PAM_WORKERS=N` cluster. Each worker wrote into and read from the same pipes, so a request could
  get the answer the helper gave to another request, from another client (2.2.28 booted every worker
  and never forked a `PAM_WORKERS` script). By default each worker now boots the application and
  starts its own helper. With `PAM_PREFORK_BOOT=app`, and in the `PAM_WORKERS=N` cluster, a pipe or
  pseudo-terminal the boot opened reads EOF and writes EPIPE in every worker instead; a helper that
  exits when its stdin closes ends when the workers fork, so start it in `Pam\Fork::afterFork()`,
  one per worker.
- A Laravel application served by `pam.php` with `SESSION_DRIVER=database`, the session driver of
  Laravel 11 and later and of `pam init --template laravel`, keeps its visitors' sessions again.
  Every request shares the session handler, and once a worker had written one session, the handler
  took every new session for an existing row: the `UPDATE` matched nothing, so no later visitor
  kept a session (no login, a 419 on every form). The session store now starts each request with
  that flag reset, as under Laravel Octane. `SESSION_DRIVER=cookie` lost every session too: the
  handler queued the session cookie on the cookie jar of the request that created the session
  store, and no later response sent it. The worker now creates one cookie jar at boot, as Octane
  does, and empties its queue after every request. `SESSION_DRIVER=file` was not affected.
  PAM 2.2.28 and 2.2.29 are affected.
- **Security:** a Laravel application served by `pam.php` rolls back a transaction that a request
  leaves open: one it returned before committing, or one an exception interrupted after
  `beginTransaction()`. Every request of the worker shares the connection, so the next
  requests, from any client, ran inside that transaction: they read its uncommitted rows, and
  their own commits only released savepoints, so what they wrote was lost when the worker
  stopped. The log gets a warning that names the connection, with no SQL and no value. When the
  rollback fails (the connection was lost, or an after-rollback callback threw), the failure goes
  to the application's exception handler and into the warning, the worker closes the
  connection, the next request reconnects, and the transaction's after-commit work never runs.
  The reset of the visitor's login, session and queued cookies does not depend on the rollback,
  and the worker also does it when a request arrives, as Laravel Octane does, so a request whose
  cleanup never ran leaves nothing to the next visitor. Applications with `pushinbr/pam-laravel`
  and its state guard on (the default) were not affected. PAM 2.2.28 and 2.2.29 are affected.
- **Security:** in a Laravel application served by `pam.php`, a query listener that a request
  registers (`Event::listen(QueryExecuted::class, …)`) no longer hears the SQL and bindings of
  the next requests, whoever sends them. Database connections kept the event dispatcher of the
  request that ended last; they now report to each request's own dispatcher, and between
  requests to the worker's. Listeners registered at boot (Telescope, Pulse) still hear every
  query. PAM 2.2.28 and 2.2.29 are affected.
- A Laravel application served by `pam.php` runs after-commit work after the commit again.
  Once a request had opened a database connection, the connection kept that request's
  transaction manager, and every later request asked a new one. Their after-commit events
  (`ShouldDispatchAfterCommit`) and jobs (`afterCommit()`) ran at once, inside the transaction,
  and also when it rolled back. The worker now creates the transaction manager at boot, as
  Laravel Octane does. Applications that open the connection at boot were not affected, such as
  those with `pushinbr/pam-laravel` and its query listener on (the default).
- **Security:** a Laravel application served by `pam.php` (the `laravel` template) no longer
  carries state from one request into the next through the application object. The request
  sandbox still bound `app` to the root application that every request is cloned from, so the
  `App` facade, `app('app')` and an injected `Application` reached the root: `App::instance()`
  and `App::setLocale()` in one request applied to every later request of that worker, whoever
  sent it. The sandbox is now the request's `app`, and every request starts the translator and
  Carbon in the configured locale. The session store also gets a new id after each request: a
  route without the session middleware read the previous visitor's session id. Applications
  served through Laravel Octane (`pushinbr/pam-octane`) were not affected.
- The Laravel bridge resets what Laravel Octane's request listeners reset. Livewire's
  per-request state no longer outlives a request, so every page with a component gets
  Livewire's script, not only the first one a worker serves. The authorization gate, the
  pipeline hub, the broadcast and notification managers, the database session handler and
  Socialite work with the request's application. Buffering log handlers, mailers, notification
  channels, Vite's preloaded assets, Scout engines, Socialite drivers and the Blade engine's
  compiled-view cache are reset after each request, so an edited view recompiles. With
  `route:cache`, the bridge no longer builds every route twice per request. A request without
  a `Host` header gets the port of its scheme, so `url()` no longer returns `http://:/path`.
- **Security:** an HTTP/1.1 request target that is not origin-form (`/path`), absolute-form
  (`http://host/path` or `https://host/path`) or `*` with `OPTIONS` is answered with 400, and an
  absolute-form target reaches PHP as its path and query with the `Host` header unchanged, as in
  2.2.28 (which also let `*` through with any method). 2.2.29 handed any target to
  PHP as it came: PSR mode and applications build the request URL as `scheme://Host` + target, so
  `GET @evil.example/x` with `Host: app.test` gave the URL the host `evil.example`
  (`.evil.example/x` gave `app.test.evil.example`, `:1234/x` another port) while the `Host`
  header an application checks stayed `app.test`. HTTP/2 and HTTP/3 already refused such a
  `:path`.
- **Security:** the path PHP routes on is the request target up to its `?`. It came from
  `parse_url()`, which reads `//host/path` as a network-path reference: `GET //evil.example/admin`
  was routed as `/admin` while `REQUEST_URI`, and any proxy in front that guards `/admin`, saw
  `//evil.example/admin`. Targets that `parse_url()` could not parse no longer become `/`.
- `pam start --workers N` serves applications that open a connection at boot again, a
  regression of 2.2.29. Since 2.2.29 the workers of every script are forked from the booted
  application (the post-boot zygote) by default, and a connection the boot opened (a PDO or socket
  client created at the top of the script) was swapped for an unconnected socket; most clients do
  not reconnect on their own, so every request that used it failed. Now, when the boot leaves a
  connected socket or a pipe open after the `Pam\Fork::beforeFork()` hooks, each worker boots the
  application itself, as in 2.2.28, and the log names the descriptor: `pam: post-boot zygote
  disabled (the application left 1 connection open after boot (fd 9: connection to
  127.0.0.1:3306); open it on first use, or reopen it in Pam\Fork::afterFork() and set
  PAM_PREFORK_BOOT=app); falling back to pre-boot forking` (a socket pair, such as `proc_open`'s
  `socket` descriptors, shows as `an unnamed unix socket`). Listeners, files, copies of stdin,
  stdout and stderr (a `php://stderr` stream opened at boot) and descriptors open before the boot
  do not count. With `PAM_PREFORK_BOOT=app`, and in the `PAM_WORKERS=N` cluster, PAM forks anyway
  and disconnects the socket as before; the log line no longer claims that workers reconnect on
  first use. A zygote that falls back no longer fails the start with `PAM-E004 cannot start worker
  1: the PHP zygote exited with exit status: 0` (or `closed its channel`) when the master reads its
  channel only after the zygote exited.
- **Security:** a request cancelled because its client disconnected no longer stays in the
  worker when its cleanup waits again (I/O in a `finally`, a `catch` or a destructor: a lock
  release, a session write, a rollback). The runtime threw its cancellation into the suspended
  Fiber once and then forgot the request, so the Fiber, its stack and the sockets of that
  cleanup stayed in the worker until it exited. Each aborted request could hold one Redis or
  database connection for good (with Nimbus sessions in Redis, 100 aborted requests left 75
  Redis connections open), enough to exhaust the server's connection limit. Every wait of
  the cleanup is now cancelled too, up to 64 times; a request whose code still waits after
  that is dropped and PHP force-closes its Fiber. I/O after a disconnect is best effort: what
  the cleanup already wrote reaches the server, the rest fails.
- `Pam\Http\RequestCancelled` is the exception the runtime throws into a request when its
  client disconnects (the internal `Pam\Internal\HttpRequestCancelled` extends it), so code
  can tell a client that left from a handler that failed without naming an internal class.
- **Security:** `PAM_WORKERS=N pam script.php` forks its workers with the care `pam start` gives
  its post-boot zygote. Right after the script, the `Pam\Fork` prepare hooks (`pam_before_fork()`)
  run and every socket the application left open is disconnected; each worker then reopens its
  inherited files and runs the forked hooks (`pam_on_fork()`). The workers used to share a
  connection the application opened at boot (a database, cache or broker client), so under
  concurrent requests one worker could read the reply to another worker's query. The hooks never
  ran in this mode, and the workers shared one WebSocket node id, so a WebSocket adapter dropped
  what sibling workers published. A failing hook stops the cluster with `PAM-E004`.
- `pam start --workers N` no longer loses output lines when stdout and stderr go to a file
  opened without `O_APPEND` (`pam start app.php > app.log 2>&1`, systemd `StandardOutput=file:`),
  a regression of 2.2.29. Each worker reopened every inherited file, including the copies of
  fd 1 and 2 behind PHP's `STDOUT`/`STDERR` constants and `php://stdout`/`php://stderr`, and
  wrote from its own offset over the lines of the master and of its siblings: with 4 workers
  and one line per request, 112 of 401 lines were left. The process output now keeps its
  shared offset, in `pam start` and in `PAM_WORKERS=N`.
- With a WebSocket adapter (Redis Streams, NATS), every worker that holds a WebSocket session
  drains it every `websocketAdapterPollMs` milliseconds (100 by default; `0`, or 10 and up;
  `0` keeps the previous behavior). What other workers and nodes publish used to reach an
  idle worker's sockets only at its next WebSocket event or heartbeat, up to
  `websocketHeartbeatMs` (15 s) later. A broadcast from another worker to an idle socket took
  11 s at the median and 15 s at p99 (20 broadcasts, `pam start --workers 2`); it now takes
  97 ms and 101 ms. Without an adapter nothing changes and no timer runs.
- A failing WebSocket adapter (Redis or NATS down) is logged and then skipped for a pause that
  grows from 1 s to 30 s. It no longer fails the event that drained it, whose handler then did
  not run and whose client got `error`, and a worker no longer goes through the adapter's
  reconnect attempts at every event while it is down. An adapter message that this runtime
  did not publish is skipped instead of failing the drain.
- Publishing to a failing WebSocket adapter no longer fails the `emit()` that sent it. The event
  had already reached the sockets of the worker, yet the exception answered the HTTP request
  that emitted with 500 (a client that retries delivers it twice) and failed the WebSocket event.
  The failure is logged and publishing pauses from 1 s to 30 s, like the drain. Events sent
  meanwhile reach only that worker's sockets, and the `WebSocket adapter publish recovered`
  line counts them. A `LogicException` from the adapter (a channel or payload it refuses, such
  as a channel over the built-in adapters' 512 bytes) still fails that emit, now before any
  socket gets the event, and pauses nothing.
- WebSocket emits made while PHP serves an HTTP request reach the sockets:
  `Server::to($room)->emit()`, `Server::emit()`, `Socket::emit()` and `Socket::close()` from a
  controller, a job run in the request or nimbus-broadcasting's `PamSocketBroadcaster`. They
  used to wait in the worker until its next WebSocket event, which discarded them, so an event
  broadcast from a controller never arrived. The commands are applied to the sockets of the
  worker that served the request once its PHP call returns, also after the request awaited.
  With more than one worker, the sockets of the other workers receive them through the
  WebSocket adapter (Redis Streams or NATS), as before.
- An emit whose data JSON cannot encode (invalid UTF-8, `INF`, a resource) throws a
  `JsonException` from that `emit()`. In a WebSocket handler the event then answers with its
  `error` event, and the messages emitted before it are still sent. The event's whole batch
  used to fail after the handler returned (`PHP Fatal error: Uncaught JsonException` from
  `dispatchWs()`): the client got none of its messages, not even `error`, and the event's
  cleanup was skipped.
- **Security:** WebSocket session ids are random (`socket-` and 32 hex digits from the kernel
  CSPRNG) instead of the sequential `socket-1`, `socket-2`... An application that joins ids to
  rooms or authorizes them can no longer be handed a guessed id of another client. Resumed
  sessions keep their id.
- macOS: shared tables (`Pam\Shared\Table`, and Nimbus's `SharedTableRateLimitStore` and
  `SharedTableMetricStore` built on it) no longer lose updates when workers or threads write
  the same stripe at once. A stripe's lock was recorded under a Darwin thread id, which is no
  pid, so `kill()` reported its live holder as dead and a waiter took the lock over after about
  a millisecond, entering the critical section together with the holder. On macOS the lock is
  now recorded under the process id. Linux is unchanged.
- A PAM Native app fresh from `pam init` (`native`, `native-ui` and the `apps/native` of
  `product`) passes `pam format --check`: once the packages are installed, `pam init` runs
  `pam format src`. The starter's `src/Hello.pam` is assembled from template parts and the
  application name, and the formatter wraps its `p-screen` tag by length, so the six
  `native-ui` starters and the `product` app failed the check with any name. A formatter that
  exits non-zero prints a warning and keeps the project. After `pam init --no-install`, the
  `Next` line reads `pam composer install && pam format src && pam dev .`, and the `product`
  README lists `pam format src` in `apps/native`. `pam lint` of these apps also needs
  `pushinbr/pam-native` 1.55.1, whose `pam format` without a path checks the project's sources.
- **Security:** the mobile runtime catalog (`runtime/catalog.json`) moves to PHP 8.5.13 and 8.4.28,
  the security releases of 2026-11-19, in place of 8.5.12 and 8.4.27. The release builds the
  Android runtimes from it, and the iOS PHP runtime workflow publishes `runtime-ios-8.5.13-r1`
  and `runtime-ios-8.4.28-r1`. PAM Native picks them up through `PAM_RUNTIME_RELEASE_TAG`.
- `scripts/check-php-runtime-releases.py` compares the catalog with php.net's releases and exits 1
  when a channel is behind, with the new tarball's SHA-256 in its report (`--markdown`).
- `PAM_WORKERS=N pam script.php` stops with `PAM-E004` and exit 70 when a worker exits before
  it is ready, for example because it cannot listen on a port another program holds. The
  supervisor used to fork the worker again every 50 ms for as long as it ran (about 20 PHP
  forks a second per worker) and never exited. Workers report readiness once their listener
  is up; a worker that was ready and then exits is still replaced, as before.
- When an application started by the process manager (`pam up`, and `pam octane:start`
  through it) exits before it is ready, the remediation of the `PAM-E005` error names the
  application's error log instead of `pam --help`.
- The e2e harness takes free ports from 20000 to 31999, below the Linux and macOS ephemeral
  ranges, as `tests/contracts` does: an outgoing connection could hold a port in that range
  without listening on it, so the server's bind failed.

## 2.2.29 - 2026-12-09

PAM stays on the 2.2.x line. This release carries the C runtime that was briefly tagged
3.0.0 on 2026-12-05; that tag is withdrawn and 2.2.29 replaces it. The command line,
`pam.json`, the PHP APIs and the HTTP behaviour are those of 2.2.28.

A project fresh from `pam init` passes its own `pam lint`, `pam test` and
`pam release --check` with the `web`, `laravel` and `desktop` templates, as with `raw` and
`api`. The `product` template passes `pam lint` and `pam test`; its release check still stops
at the formatter of the native app. Following the `Next` line that `pam init` prints, with or
without `--no-install`, gives a working application.

- **Behaviour change:** without runner arguments, `pam test` runs the `test` script of
  `composer.json` when the project declares one, the convention of `composer test`, through
  `pam composer run-script test` without Composer's 300-second timeout. In a Laravel project
  this runs `artisan config:clear` and `artisan test`. With runner arguments
  (`pam test --filter UserTest`), `--pest` or `--phpunit`, it still runs Pest or PHPUnit
  directly, as before: Composer would append the arguments to every command of a list script.
  A script that calls `pam test` gets the runner. The `desktop` template, which tests with
  `php tests/HomeScreenTest.php`, used to fail with `PAM-E005 no test runner found`.
- At the root of a product workspace, `pam test` runs the tests of `apps/server`,
  `apps/native` and `apps/desktop`, then the contract test, as `pam release --check` does. It
  used to fail with `no composer.json found`.
- The `product` template's server test uses `Nimbus\Testing\TestClient`. It imported
  `Pam\Testing\TestClient`, which no package provides, and failed with two errors.
- The `web` template and the `product` template's server test pass Pint with the default
  preset of the generated project (style only).
- The `web` template's first sign-up works: `pam init` runs `bin/migrate` after installing the
  packages. Registration and login used to answer HTTP 500 (`no such table: users`) until the
  database was migrated by hand.
- After `pam init --no-install`, the `Next` line lists the steps left, so that it can be pasted
  as is: `pam composer install &&` for every template with `composer.json`, plus
  `pam exec bin/migrate` for `web` and `pam composer run-script post-create-project-cmd`
  (application key, SQLite database, migrations) for `laravel`. Following it used to stop at
  `Class "Nimbus\App" not found`.
- Generated texts and scripts no longer need `php` on `PATH`, which the PAM installer does not
  provide: the `product` README runs `pam packages/contracts/tests/contract.php`, the
  `desktop` test script and the product's native `theme` script use Composer's `@php`, and
  the usage lines of `bin/migrate` and `bin/nimbus` say `pam exec`.
- `pam deploy:remote --init` forces production values in the `shared/.env` it creates from
  `.env.example`: `APP_ENV=production`, `APP_DEBUG=false` (added when the file has `APP_`
  variables, like `APP_KEY`), `LOG_LEVEL=info` instead of `debug`, and
  `SESSION_SECURE_COOKIE=true` whether or not the line exists. The server prints what was
  forced. A server that already has `shared/.env` keeps it, so check `APP_DEBUG` there.
- The `api` template's `.gitignore` also ignores `/.env`, as the `web` template does.
- A request sent as `application/json` whose body is not valid JSON reaches the application.
  Its parsed body is `null` (`$_POST` is empty, as in PSR-7), the raw body is kept and
  `Request::json()` still throws, so the application answers it: Nimbus `Input`, `FormRequest`
  and the account routes answer 422. It used to end in HTTP 500 before the application ran.
- The `laravel` template keeps the key order and layout of Laravel's `composer.json` when it
  adds the `pam:dev` and `pam:start` scripts. Sorting the keys reordered `require`, which made
  the lock's content-hash stale, so `pam lint` (`composer validate --strict`) failed and every
  `composer install` warned that the lock file was out of date.

### C runtime (first tagged as 3.0.0 on 2026-12-05, withdrawn)

PAM is C and PHP only. The Rust implementation (the `pam` crate, `Cargo.*`, `build.rs`,
`deny.toml`, `fuzz/` and every `.rs` file) is removed; building, testing and releasing PAM needs
a C compiler, the PHP Embed SDK and Composer, and no Rust toolchain. The release archive layout is
new (see below); the command line, `pam.json`, the PHP
APIs and the HTTP behaviour stay those of 2.2.28 (CLI parity harness `c/tools/cli-parity.py`:
2,951 argument lists, no difference in stdout, stderr, exit code or written files besides 23
reworded `pam doctor` texts).

- The runtime is the C core in `c/src` with the PHP Embed SAPI: HTTP/1.1, HTTP/2 (TLS and h2c),
  HTTP/3, TLS, WebSocket, the cluster supervisor, the admin plane, the ingress and the process
  manager. The CLI is PHP (`c/cli`) running inside it; the hot tooling commands are answered in
  C. Against Rust 2.2.27 it is faster on every measured row (HTTP/1.1 1.03x to 1.98x, HTTP/3
  1.35x to 1.73x, TLS up to 2.59x, WebSocket 1.22x to 1.30x, Laravel 1.05x to 1.08x, tooling
  2.5x to 13.7x, `pam start` reload 3.68x) and uses 1.3x to 1.8x less memory; see
  `docs/benchmarks-rustless.md`.
- **Release archive layout:** on Linux x86_64, `bin/pam` is a ~1 MB C front, PHP is linked into
  `libexec/pam-engine` (static PHP 8.5 with PGO and LTO) and ICU's data is
  `share/pam/icu`; there is no `lib/libphp.so` in that archive any more. Linux aarch64 keeps the
  shared layout (`lib/libphp.so`), macOS ships `bin/pam` with `lib/libphp.dylib`. `bin/pam-run`
  and `bin/php` stay the entry points.
- HTTP/3 ships on every target: OpenSSL 3.5 is linked statically (a private copy on Linux
  aarch64, the PHP SDK's on macOS).
- **Behaviour change:** an h2c request on the ingress (`--ingress-address`) is proxied to the
  pool over HTTP/2. The Rust ingress answered every h2c stream with 503.
- The 2.2.28 fixes are part of the C runtime and CLI: bundled PHP configuration in `pam build`,
  probes run from `/`, `sources` for `pam format` and `pam lint`, `pam dev` stops its runtime on
  `SIGTERM`/`SIGHUP` (and with `PR_SET_PDEATHSIG` on Linux), task workers in `desiredWorkers`,
  `bin/pam-run` in `pam startup` units, the symlinked `pam start` entry resolved per generation
  and CORS preflights passed to the application unless `corsOrigins` is set.
- The bundled PAM Native SDK is 1.55.0 (the C engine): the Android runtime bundle carries the
  PHP runtimes only and every app compiles the engine with CMake; `pam init` reads a local
  SDK's version from `Protocol::SDK_VERSION`.
- CI: `release-build.yml` builds, tests and packages the release matrix (linux-x86_64,
  linux-aarch64, macos-arm64, macos-x86_64, unit tests and the full e2e suite on each, and an
  HTTP/1.1, h2 and HTTP/3 smoke of each archive). `release.yml` calls it on the tag and attests
  the archives in its own job (the attestations keep `release.yml` as signer workflow);
  `platform-validation.yml` calls it on pull requests and installs every archive on a clean
  runner, without attesting or publishing anything.
- `compat/laravel-smoke` locks Laravel 13.45 (`laravel/framework` advisories below 13.44.1).
- Nimbus 0.8.1 adds generic extension points: `App::aliasMiddleware()` (route middleware
  `name:a,b`), `ArcanoManager::observe()` with `Database\EntityObserver` (entities written by
  `entityManager()`), and `AuthRoutes(extensions: [...])`. New packages on top of them, all 0.8.0:
  `pushinbr/nimbus-permission` (roles, permissions, teams, Gate hook, `role:`/`permission:`
  middleware), `pushinbr/nimbus-2fa` (TOTP, recovery codes, passkeys, login challenge) and
  `pushinbr/nimbus-audit` (activity log of entity changes). `pushinbr/nimbus-full` 0.8.1 requires
  them. See `docs/nimbus/permissoes.md`, `dois-fatores.md` and `auditoria.md`.

## 2.2.28 - 2026-12-02

Runtime fixes found while documenting PAM 2.2.27.

- `pam build` bundles the PHP configuration of the PAM that runs it: `etc/php.ini`, the
  `conf.d` files that load the shared extensions, `lib/php/extensions/` and, in an installed
  distribution, its private libraries. The bundle's `bin/pam-run` exports `PHPRC`,
  `PHP_INI_SCAN_DIR` and `PAM_EXTENSION_DIR` for those copies, and `manifest.json` records
  `phpIni`, `phpIniScanDirs` and `phpExtensionDir`. A bundle of the `api` template used to stop
  at Composer's platform check (`PAM-E007`) because `pdo` and `tokenizer` were missing.
- `pam extensions` and `pam doctor` work inside a project directory. Their PHP probes run
  without the project's extensions, and `pam -r` from the project preloaded its autoloader,
  whose platform check aborted them (`PAM-E005` for `pam extensions`, a failed PHP CLI
  comparison in `pam doctor`). The probes now run from `/`.
- `pam format` and `pam lint` check the project's own sources: `sources` in `pam.json` (new,
  optional), else the existing PSR-4 directories of `composer.json`, else `src/` or `app/`.
  They used to pass `src/`, which the API and web templates do not have.
- `pam dev` stops its PHP runtime on `SIGTERM` and `SIGHUP` as it does on Ctrl+C, and on Linux
  the runtime gets `SIGTERM` when the supervisor dies without stopping it. A `SIGTERM` used to
  leave the runtime orphaned on its port.
- The cluster control plane counts task workers in `desiredWorkers`, so `/ready` answers 200
  once the HTTP and task workers are up. With `--task-workers` it used to answer 503 forever.
- `pam startup --print` and `--install` write a unit that runs the distribution's `bin/pam-run`
  launcher instead of `bin/pam`, so the daemon loads the distribution's `php.ini` and shared
  extensions under systemd.
- `pam start` keeps the entry path as given (absolute, symlinks unresolved), so the workers of
  each generation resolve it again: a `SIGHUP` after a deploy switched a `current` symlink boots
  the new release instead of the one resolved at start.
- The API template's `tests/TestCase.php` passes `pam lint` (Pint `concat_space`).
- Code scanning: the system time zone helper copies the zone name with a bounded `memcpy`
  instead of `strcpy` (CodeQL `cpp/unbounded-write`; the length was already checked); the
  Composer mirror workflows map each package's deploy key to an explicit `secrets.NAME` instead
  of `secrets[matrix.deploySecret]`, which exposed every secret to the runner
  (`actions/excessive-secrets-exposure`), and `scripts/package-release.sh validate` checks the
  mapping covers `packages/packages.json`; CodeQL skips `tests/` through
  `.github/codeql/codeql-config.yml` (`rust/log-injection` on test output).
- **Behaviour change:** a CORS preflight (`OPTIONS` with `Origin` and
  `Access-Control-Request-Method`) reaches the application unless `corsOrigins` is configured,
  so application middleware such as Nimbus `CorsMiddleware` answers it. With `corsOrigins` the
  transport still answers it with `204` as before. It used to answer every preflight, without
  CORS headers when `corsOrigins` was empty.
- iOS runtime: the cross-compiled PHP 8.5 slices had OPcache linked but no
  shared memory model (Autoconf cannot run the SHM probes in a cross build), so
  OPcache refused to start on devices and the Simulator. The builder now
  declares `mmap(MAP_ANON)` (supported by iOS) and verifies every slice has
  OPcache SHM and the file cache and no JIT.
- `pam init` writes `pam.json` with `"$schema": "https://pamphp.com/schemas/pam.schema.json"`
  (was the old `push-in.github.io/pam-docs` URL); the schema `$id` matches.
- pam-contracts 1.2.0 is recorded in `packages/contracts/CHANGELOG.md` (transport contracts,
  published from the `push-in/pam-contracts` mirror).
- Nimbus 0.8, lean core: `pushinbr/nimbus` keeps the base framework and extension points; the
  optional integrations moved to twelve packages with the same namespaces
  (`pushinbr/nimbus-admin`, `-broadcasting`, `-notifications-push`, `-notifications-webhook`,
  `-openapi`, `-otel`, `-profiler`, `-redis`, `-sentry`, `-socialite`, `-tenancy`, `-view`, all
  0.8.0) plus the metapackage `pushinbr/nimbus-full`. See `docs/nimbus/core-enxuto.md` and
  `packages/nimbus/UPGRADE.md`.
- `pam init` requires `pushinbr/nimbus` `^0.8`; the web template also requires
  `pushinbr/nimbus-view` `^0.8`. The local path repository offers every Nimbus package.
- `pam views:check` runs `vendor/pushinbr/nimbus-view/bin/nimbus-views` (Nimbus 0.8) and falls back
  to the checker of `pushinbr/nimbus` 0.3 to 0.7.
- `pushinbr/nimbus-rector` 0.2.0: `vendor/bin/nimbus-packages` lists and adds the Nimbus packages
  an application uses, and `NimbusSetList::NIMBUS_08` rewrites the calls that moved.
- `pushinbr/nimbus-skeleton` 0.5.0 requires `pushinbr/nimbus` `^0.8`, `pushinbr/nimbus-otel` and
  `pushinbr/nimbus-sentry`.
- CI: `scripts/nimbus-boundary-check.php` fails when the Nimbus core references a package or a
  package references one it does not require or suggest; every `nimbus-*` package is tested,
  analysed at PHPStan max and audited in `PHP packages`.

## 2.2.27 - 2026-11-24

- `pam init` requires `pushinbr/arcano` `^0.2.9` and `pushinbr/nimbus` `^0.7`.

- `pam init --template api` writes `bootstrap/app.php` (builds and returns the `Nimbus\App`
  without listening) and `bin/nimbus`; `index.php` and `tests/TestCase.php` require the bootstrap,
  so `bin/nimbus tinker` opens a shell over the same application. The api and web templates add
  `psy/psysh` to `require-dev`, and the web template also gets `bin/nimbus`.
- New package `packages/nimbus-rector` (`pushinbr/nimbus-rector`): Rector set
  `NimbusSetList::LARAVEL_TO_NIMBUS` for the mechanical part of a Laravel to Nimbus port, split to
  `push-in/nimbus-rector` by the independent package release (`v0.1.0`) (#224).
- Nimbus: Laravel parity gaps found porting a real Laravel application (#213 to #223), see
  `packages/nimbus/CHANGELOG.md`.
- CI: `Nimbus backward compatibility` runs `roave/backward-compatibility-check` against the newest
  tag of `push-in/nimbus`; `Nimbus Rector` runs the rule fixtures.
- `pam_draining()` tells PHP that its worker started draining (SIGTERM, reload, `--max-requests`
  recycle or a wedged request), so application readiness endpoints answer 503 while in-flight
  requests finish. Nimbus `HealthEndpoints` uses it for `/ready`.
- New cluster tests: SIGTERM finishes an in-flight request and exits 0; three reloads under load
  without client retries drop no request.
- Official Nimbus skeleton image (`ghcr.io/push-in/nimbus-skeleton`, amd64 and arm64, built on
  each release) and a Helm chart in `deploy/helm/nimbus` with probes, preStop, HPA and PDB.

Security hardening, second part (audit of 2026-11-20).

- A dispatch protocol error (empty, duplicate or unknown request id, malformed resume payload) now
  answers `500` instead of throwing past the C boundary, and only a real bailout of the engine
  (fatal error, `memory_limit`, `exit`) marks the worker as failed and recycles it.
- **Behaviour change:** request headers with `_` in the name stay out of `$_SERVER`, so
  `X-Forwarded_For` can no longer overwrite the `HTTP_X_FORWARDED_FOR` a proxy set (as nginx's
  `underscores_in_headers off`). They are still in the request's header list.
- The `$_SERVER` key cache holds a fixed list of common header names instead of the first 64 names
  the process sees, which a client could fill with invented names right after boot.
- **Behaviour change:** in server mode `display_errors` is off and `log_errors` on unless
  `exposeErrors` is set; without a php.ini PHP used to print warnings, with file paths, into
  responses. `expose_php` defaults to off.
- `maxConnections` (default: the open file limit minus 256 descriptors kept for PHP) bounds the
  connections a worker serves; past it the worker stops accepting until one closes, instead of
  running out of descriptors.
- The inline watchdog finds the connection of a wedged request by connection id instead of peer
  address, which two connections can share.
- The Fiber stack pool only reuses stacks whose guard page the kernel applied, so a foreign
  `MAP_STACK` mapping of the same size can never reach a Fiber without a guard.
  `PAM_FIBER_STACK_POOL_SCRUB=1` zeroes and releases pooled stacks.
- Multipart bodies stop with `400` past PHP's `max_multipart_body_parts` (default `max_input_vars` +
  `max_file_uploads`): thousands of empty file inputs no longer each cost a `$_FILES` entry.
- `url` 2.5.9 (RUSTSEC-2026-0592).
- The `Dockerfile` pins its base images by digest and PHP by package version.
- CI: `cargo deny`, `composer audit`, six fuzz targets (HTTP request path, multipart, C header
  reader, dispatch envelope, page cache policy, shared table) and ASan + UBSan integration tests on
  every PR; CodeQL for C/C++, Rust and workflows; an advisory throughput gate against the base
  branch; a nightly RSS soak and Valgrind run. See `docs/security-checklist.md`.
- Native Postgres client for PHP (`pam_pg_connect`, `pam_pg_execute`, `pam_pg_transaction`, ...;
  `native/pam_pg_php.inc`, `src/pg_client.rs`): a blocking client on the worker thread over the
  `postgres-protocol` codec. Extended protocol only with bound parameters, statements prepared once
  per session (named, closed with their PHP statement), text results converted like pdo_pgsql,
  SCRAM-SHA-256/MD5, TLS through rustls (`sslmode` up to `verify-full`), sessions unusable in a
  forked child. Used by Nimbus's opt-in `DB_DRIVER=pam-pg`.
- HTTP/2 tuning on the direct path: `http2MaxConcurrentStreams` (256), `http2StreamWindowBytes`
  (1 MiB) and `http2ConnectionWindowBytes` (4 MiB), applied to h2c and TLS ALPN `h2` connections.

## 2.2.26 - 2026-11-21

Security hardening. `pam init` requires `pushinbr/arcano` `^0.2.8` and `pushinbr/nimbus` `^0.6`.

- The client's `X-Request-Id` is only a correlation label (response header, access log,
  `$_SERVER['PAM_REQUEST_ID']`); the dispatch key is always generated by the worker. Two in-flight
  requests with the same `X-Request-Id` no longer fail the second one, cancel the first and recycle
  the worker.
- **Behaviour change:** behind a trusted proxy the client address is the rightmost
  `X-Forwarded-For` entry that is not a trusted proxy, not the leftmost entry (which the client
  controls). Entries must be IP addresses; anything else stops at the last trusted hop.
  `trustedProxies` accepts CIDR ranges (`10.0.0.0/8`), and `PAM_TRUSTED_PROXIES` (comma separated)
  adds to it without changing code. `*` still trusts every peer and logs a warning at boot. This
  feeds `$_SERVER['REMOTE_ADDR']` and `rateLimitPerSecond`.
- Request bodies held by PHP are bounded per worker: `maxInflightBodyBytes` (default a quarter of
  `memory_limit`, 0 for none; `PAM_MAX_INFLIGHT_BODY_BYTES` overrides it). A request over the budget
  waits up to `requestTimeoutMs` and then gets `503` with `Retry-After`. Every request of a worker
  shares one `memory_limit`; 30 suspended 2 MiB POSTs used to exhaust 48M and recycle the worker
  with every request in flight. `php://input` reads the body PHP already holds instead of a copy.
- `rateLimitPerSecond` sweeps idle clients at most once per second instead of scanning every client
  on every request, and tracks at most 65,536 clients per worker; past that a new client is limited
  until buckets expire.
- **Behaviour change:** a worker's `metricsPath` (`/metrics`) answers only loopback peers by default,
  and not a loopback request carrying `X-Forwarded-For`, `Forwarded` or `X-Real-IP` (a reverse proxy
  on the same host, PAM's own ingress included).
  `metricsToken` / `PAM_METRICS_TOKEN` requires `Authorization: Bearer <token>` from any peer;
  `metricsPublic` / `PAM_METRICS_PUBLIC=1` restores the open endpoint. Other peers reach the
  application's own route.
- **Behaviour change:** a `/ws` upgrade from another site's page (`Origin` not listed and not the
  request's host) gets `403`, so a page elsewhere cannot open a socket with the user's cookies.
  `websocketOrigins` / `PAM_WEBSOCKET_ORIGINS` lists allowed origins (`*` for any); when empty,
  `corsOrigins` is used. Clients without `Origin` (not browsers) are unaffected.
- `quinn-udp` 0.5.16 (RUSTSEC-2026-0538: the HTTP/3 receive loop could spin after a truncated
  datagram).
- The `pam init` web template builds `PasswordResets` with `SessionRevocations` and gives it to the
  `SessionAuthenticator`, so a password reset signs the user's sessions out (Nimbus now requires
  `revoke:` or `afterReset:`).
- `$_SERVER['SERVER_PROTOCOL']` is built without PHP's `snprintf("%.*s")`, which ran `strlen()`
  past the unterminated protocol string on every request (found by AddressSanitizer).
- Sanitizer builds: `PAM_NATIVE_CFLAGS` adds flags to the C shim, and `-Zsanitizer=...` builds leave
  out the fiber stack pool, whose `mmap` interposition conflicts with the sanitizer. Example:
  `RUSTFLAGS=-Zsanitizer=address PAM_NATIVE_CFLAGS="-fsanitize=address,undefined"
  cargo +nightly test --target x86_64-unknown-linux-gnu --test server` (with `USE_ZEND_ALLOC=0`).
- `SECURITY.md` covers PAM 2.2.x, Nimbus and Arcano, with response times and the hardening defaults.

## 2.2.25 - 2026-11-19

HTTP/1 runs on the PHP worker thread. Nimbus on PAM, 16 workers against Postgres, against Laravel
with FrankenPHP: `/ping` 23.2x, `/me` 15.5x, `/products/{id}` 13.6x, `POST /products` 12.9x, a
numbered page 10.0x.

- Plain HTTP/1 connections are served on the PHP thread by default, with no hop to an I/O thread.
  `PAM_IO_THREADS=1..16` restores the previous mode; TLS keeps it. Streamed responses and SSE flush
  each chunk before PHP runs again.
- Request deadlines still answer 504 and recycle the worker, through a watchdog thread instead of a
  timer per request.
- `$_SERVER` and header keys are interned once per process.

## 2.2.24 - 2026-11-19

Lower fixed cost per HTTP request. Nimbus on PAM, 16 workers against Postgres: `/ping` 76k to 139k
req/s, `/products/{id}` 41k to 59k, `/me` 42k to 62k, `POST /products` 31k to 46k, a numbered page
20k to 28k; 10.6x to 19x Laravel with FrankenPHP except the page (9.5x, bound by Postgres).

- The extension builds `$_SERVER`, headers and the request context in C instead of a JSON envelope
  (the JSON entry is still accepted), and encodes the HTTP response in C with the same bytes.
- Fiber C stacks are pooled (up to 8 per worker, memory only, no Fiber or PHP state is reused); set
  `PAM_FIBER_STACK_POOL=0` to turn it off. One I/O thread per worker by default (`PAM_IO_THREADS`).
- Every route except `/ws` skips the axum router; server state is shared in one `Arc`.
- `DateTimeInterface::format(DATE_ATOM)` runs in C (`PAM_FAST_DATE_FORMAT=0` turns it off) and
  `pam_native_utc_datetime()` builds a UTC date from a database value without the parser.
- `pam init` requires `pushinbr/arcano` `^0.2.6` (page and count in one statement).
- Fixed: `function_exists()` or `is_callable()` with a literal `pam_native_*` name in an app file
  crashed the worker with SIGSEGV at compile time.

## 2.2.23 - 2026-11-18

PAM Native 1.53.9 and PAM Native UI 2.2: app theme tokens, and the Product template on UI 2.

- `pam init --template native-ui` and `--template product` require
  `pushinbr/pam-native` `^1.53.9` and `pushinbr/pam-native-ui` `^2.2`. 1.53.9
  compiles an app's theme tokens (`pam-native.json` `"theme": {"tokens":
  "src/theme.css"}`) into every component library at build time, in light and
  dark. `pam dev` on Android no longer takes the adb server down: every adb
  call names the device, the reverse mapping is never rebound or taken from
  another session, and when the session ends the app stops before its own
  mapping is removed. adb 37 aborts on a connection to a removed mapping and
  drops every device, including phones on wireless debugging.
- Product template: the native app uses PAM Native UI 2. The contract's
  `design-tokens.json` generates `apps/native/src/theme.css` (`composer
  theme`), and the contract test fails if the file drifts. The screen called
  a method in a template expression (`{{ $this->snapshot()->headline }}`),
  which is a boot error, so the Product app never opened. The headline is now
  state, the server's readiness shows as a toned badge, and
  `apps/native/tests/HelloTest.php` renders the screen on the host.
- Android Product visual check: it runs on pull requests that touch the
  template. It uses the released toolchain and this checkout's template, with
  pixel geometry (PAM Native UI tools) and goldens
  (`tests/golden/product/android`) in light and dark. The weekly run had
  timed out since 2026-10-21: after the emulator shut down, `adb logcat`
  waited forever for it. The logs are now read while the emulator runs. Desktop Product visual
  check: bindgen loads the libclang that matches its LLVM 14 headers, and apt
  retries.

## 2.2.22 - 2026-11-18

PAM Native 1.53.5 and PAM Native UI 2.1 in `pam init --template native-ui`; iOS on a fresh Mac with no manual step.

- `pam init --template native-ui` requires `pushinbr/pam-native` `^1.53.5` and
  `pushinbr/pam-native-ui` `^2.1`: typed text reaches PHP before submit and
  presses, Back and the backdrop close sheets with their bound state, HTTP
  survives broken IPv6 (Happy Eyeballs), every edge lands on the pixel grid,
  and `pam mobile ios:*` uses the prebuilt, verified iOS engine of the
  project's own pam-native version. 1.53.5 also keeps the confirm dialog at
  its width on Android, repaints iOS correctly after a runtime light/dark
  switch, and stops an upload cut short by a closing HTTP module from
  crashing the Android app.
- iOS PHP runtimes are published once per runtime id (the `iOS PHP runtime`
  workflow builds PamPhp.xcframework on GitHub's macOS runner into the
  immutable `runtime-ios-<id>` release with its `.sha256`), and
  `runtime/ios-runtimes.json` ships with PAM, pinning each URL and SHA-256.
  The macOS slot stays empty; pam-native 1.53.5 downloads, verifies and
  caches the runtime in `pam mobile ios:prepare`. The release preflight
  checks every pinned asset.
- macOS: PAM's PHP verifies HTTPS against `/etc/ssl/cert.pem`
  (`openssl.cafile` in `etc/php.ini`). Its static OpenSSL looked for CA
  certificates in the build directory, so `file_get_contents('https://…')`
  and the PAM Native launcher failed on a fresh Mac.

## 2.2.21 - 2026-11-17

- The Android runtime builder builds armeabi-v7a and x86 in `all`. PHP keeps
  64-bit integers on 32-bit Android (`PHP_INT_SIZE` 8, opcache JIT off), and
  release bundles carry the four ABIs and their PAM Native engines.

## 2.2.20 - 2026-11-17

Re-release of 2.2.19 (its tag was not published: the community first-run
gate still waited for the PAM Native UI 1.x starter text).

- The `native-ui` community first-run gate waits for the PAM Native UI 2
  starter ("Persistent PHP, native UI").

## 2.2.19 - 2026-11-17

PAM Native UI 2 in `pam init --template native-ui` (PAM Native 1.51.0).

- `pam init --template native-ui` requires `pushinbr/pam-native` `^1.51` and
  `pushinbr/pam-native-ui` `^2.0`. On 1.x no input value reached PHP: the
  `auth`, `ecommerce` and `chat` starters stopped at boot ("The model
  attribute is only valid on Input") and the others never saw what was typed.
  Every starter now binds its inputs with `p-model` and renders with
  `p-screen`, the tabs starter switches real panels, `pam-native.json` paints
  the theme colours before the first frame, and the Instrument Sans files are
  copied to `assets/fonts/` after install.
- The product workspace keeps PAM Native UI 1.x for its design-token themes.

## 2.2.18 - 2026-11-11

- The ecosystem inventory includes `pushinbr/pam-native-web` (the Samsung and
  LG TV compiler, tooling); the 2.2.17 release build stopped on it.
- `runtime-builder/ios/build.sh tvos` builds PHP and the PAM Native engine
  for Apple TV (tvOS 15+, device and simulator) into
  `runtime/tvos/<runtime>/` for `pam tvos:build`; `tvos-simulator` builds the
  simulator only (`PAM_TVOS_SIMULATOR_ARCHS=x86_64` for Intel Macs). tvOS has
  no processes: `fork`, `exec*` and `posix_spawn*` fail with `ENOTSUP`.

## 2.2.17 - 2026-11-11

Samsung and LG TVs for PAM Native (PAM Native 1.48.0).

- `pam add target tizen` and `pam add target webos` (also `samsung` and
  `lg`) add Samsung Tizen and LG webOS TVs to `pam-native.json`; those apps
  are compiled to static HTML/JS with `pushinbr/pam-native-web`, without a
  server (`pam mobile tizen:build`, `webos:build`).
- `pam test` runs PHPUnit 12 process-isolated tests (`#[RunInSeparateProcess]`,
  `processIsolation="true"`) with preserved global state. PAM preloads the
  Composer autoloader before the main script, so `get_included_files()` did not
  start with the main script as in php-cli; PHPUnit skips that first entry when
  it rebuilds a child process, and every isolated test re-required
  `vendor/bin/phpunit` and ran the runner again (a hang, a syntax error or a
  stray PAM error line instead of the test). The main script is now listed
  first.
- The shared-table and task functions (`Pam\Shared\Table`, task workers) are
  registered at engine startup as SAPI functions. Registered after the request
  had started, the executor's shutdown discarded them without freeing them,
  leaking 14 allocations per process and failing the valgrind shutdown gate.
- CI: the weekly fuzz job runs cargo-fuzz on a pinned nightly, and the
  runtime-tag Composer split no longer includes `pushinbr/pam-octane`, which
  ships from `push-in/pam-octane`.

## 2.2.16 - 2026-11-11

TV apps for PAM Native (PAM Native 1.47.0).

- `pam init --template native --platform android,ios,android-tv` (also
  `tv` and `all`, comma lists): the interactive prompt asks for the targets,
  and `pam-native.json` gets `targets` when Android TV is one of them.
- `pam add target <android|ios|android-tv>` and `pam remove target <name>`
  change the targets of an existing PAM Native app. Only the `targets` entry
  of `pam-native.json` is rewritten.
- The Android runtime builder builds `armeabi-v7a` when asked for it
  explicitly (not part of `all`). PAM Native does not ship 32-bit apps yet.

## 2.2.15 - 2026-11-11

Four changes for Laravel Octane on PAM: reloads and recycling without reset
connections (no `tcp_migrate_req` needed), the post-boot zygote, the edge page
cache and the Swoole-only Octane features (tables, task workers, ticks).

- Recycling and reloads no longer reset connections. The cluster master keeps
  every worker's listening socket and the next incarnation of the worker
  adopts it, so a listener with queued connections is never closed while the
  cluster runs. Before, closing a worker's `SO_REUSEPORT` listener reset the
  handshakes queued on it (and `tcp_migrate_req=1` could not help when the
  sibling it picked was closing too): 16 of 569k requests failed with a new
  connection per request at `--max-requests=500`, and keep-alive clients saw
  rare write errors during reloads. Now 0 of 7.8M requests in 60 runs, with
  and without `tcp_migrate_req`.
- Post-boot prefork zygote (`PAM_PREFORK_BOOT=app`, the default for
  `artisan pam:octane`): the zygote boots the application once and forks
  workers from the booted state. Workers are ready in a few milliseconds
  (spawn to ready p50 2-4 ms instead of 31-452 ms for Laravel 12) and share
  the booted memory (16 workers: 199 MB PSS instead of 317 MB). Sockets left
  open after boot are disconnected before the first fork, inherited files are
  reopened per worker, PRNG seeds and `max_execution_time` are reset per
  worker. `\Pam\Fork::beforeFork()`/`afterFork()` (`pam_before_fork()`,
  `pam_on_fork()`) let frameworks reset more. A zygote that cannot fork its
  booted state safely falls back to pre-boot forking with one log line.
- Edge page cache: opt-in (`responseCache: true`) full-page cache inside the
  Rust HTTP layer. Responses that opt in with `Cache-Control: public,
  s-maxage=N` are served without entering PHP. Requests with `Cookie` or
  `Authorization` and responses with `Set-Cookie`, `private`, `no-store`,
  `no-cache` or `Vary: *` are never cached; forwarded headers and every `Vary`
  header are part of the key. Byte-bounded LRU, precompressed brotli/gzip
  copies, ETag/304, single-flight misses, background stale-while-revalidate,
  and purge by tag, URL or all from PHP (`pam_cache_purge()`), the purge
  endpoint and `pam cache:purge`, propagated to every worker. HTTP/3 requests
  now use the response cache too, and stale-while-revalidate no longer makes
  the first request after expiry wait for PHP. A cached Blade page (Laravel
  12, 4 workers) is served at 309k req/s against 5k from PHP, with no
  measurable overhead on routes that are not cached; a 15-minute soak with
  reloads and `kill -9` served 120M requests with 0 non-2xx.
- Shared-memory tables (`Pam\Shared\Table`, `Swoole\Table` semantics): every
  worker of a cluster sees the same rows. The master hands out `memfd`
  segments, so rows survive `--max-requests` recycling, reloads and crashed
  workers and are freed when the master exits; memory is only committed as
  rows are written. Writes hold one of up to 256 lock stripes; a worker killed
  while holding one is detected and its interrupted write dropped, never seen
  torn. `PAM_SHARED_MEMORY_MAX_BYTES` caps the total.
- `--task-workers N|auto` (`pam start`, `pam up`, `octane:start`): workers that
  run tasks (`Pam\Shared\Tasks`, Octane's `concurrently()` and task dispatch)
  on a private, token-authenticated loopback pool, plus one tick per second.
  Off by default; a new task goes to an idle task worker first. Octane's own
  table and cache tests (35 of its 43 Swoole-only tests) run and pass on PAM;
  a 30-minute reload and recycling soak ran 7.6M requests with exact table
  increments.
- Connection balancing between zygote siblings no longer moves a connection to
  a worker of another pool.
- The post-boot zygote and the Swoole-parity features work together: the
  zygote gets the shared-memory and task environment, so Octane tables and the
  shared `octane` cache are attached while the application boots; the shared
  memory server runs on its own thread, so a table opened during boot no
  longer times out against a master waiting for the zygote; forked task
  workers serve tasks and get the 64 MiB task body limit. 6 of 8 Swoole-parity
  readiness checks failed with the four changes combined before this fix.
- Task requests whose connection is refused or reset during the handshake (a
  task worker closing its listener on reload or recycling, with
  `net.ipv4.tcp_migrate_req=0`) are retried for up to 1 s; nothing was sent,
  so a sibling or the replacement worker takes the task.
- After a fatal error (such as `memory_limit`) bails out of a request, PAM no
  longer calls back into the failed engine to cancel the dispatch, which
  logged a second fatal ("Couldn't execute method ...cancelHttpDispatch").
- After such a fatal, the worker's PHP shutdown starts from a clean response
  state, so Laravel/Collision's shutdown handling no longer adds a Whoops
  "http_response_code()" warning and uncaught fatal to the logs.
- pamd logs how each master it supervises ended (exit code or signal) and when
  it schedules a restart.

## 2.2.14 - 2026-11-10

Fixes found while preparing the Laravel Octane integration.

- A response sent with a raw `HTTP/` status line (Symfony's
  `Response::send()`, `header('HTTP/1.1 200 OK')`) no longer fails on PHP 8.5.
  PAM's end-of-request reset called `http_response_code()`, which PHP 8.5 warns
  about after a status line; Laravel's error handler turned the warning into a
  500 and a fatal that recycled the worker. The reset now clears the SAPI
  header bag, the status line and the response code natively, without warnings.
- Temporary upload files are deleted on every way a request can end. A worker
  that exits with a request stuck past its deadline (504) deletes its own
  uploads, a starting worker deletes the uploads of dead workers, and the
  master deletes the uploads of a worker it reaped after a crash or a kill.
  Files are named `php-pam-<pid namespace>-<pid>-<random>`; a client that
  disconnects mid-upload or during the request already cleaned up.
- Worker log lines are written with one `write(2)` each, so the startup lines
  of workers booting together no longer interleave on the console.
- `--max-requests` is a ceiling: the per-worker stagger now lowers limits (75%
  to 100% of the value) instead of raising them by up to 25%. A worker that
  reaches its limit still serves while its replacement boots, then drains;
  documented in `docs/production.md` and the pam-octane README.

## 2.2.13 - 2026-11-09

Laravel Octane readiness: every fix found by the PAM Octane readiness suite
(`packages/octane/readiness`), plus the three remaining production gaps.

- Zero-loss recycling. `--max-requests` is make-before-break: the worker asks
  the master for a replacement and keeps serving until the replacement is
  warm. Draining finishes in-flight and just-accepted requests with
  `Connection: close` instead of closing connections, the accept loop runs on
  the I/O threads and hands connections to live siblings, and the kernel queue
  is swept before the listener closes. 0 failed of 275k requests under `wrk`
  with `--max-requests=2000` and a reload every 4 s. Enable
  `net.ipv4.tcp_migrate_req=1` for the kernel side.
- A request blocked past `requestTimeoutMs` is answered `504 Gateway Timeout`
  instead of a dropped connection, and its worker is replaced safely.
- `multipart/form-data` uploads are streamed to temporary files like PHP's own
  SAPIs, with `upload_max_filesize`, `post_max_size`, `max_file_uploads` and
  `MAX_FILE_SIZE` applied, `is_uploaded_file()`/`move_uploaded_file()` support
  and cleanup at the end of the request. 1 GB uploads work with the default
  `memory_limit`.
- `SIGTERM` no longer kills workers instantly (PHP's signal handler re-raised
  it): reload, stop and recycle drain in-flight requests and run shutdown
  functions.
- A PHP engine fatal (`memory_limit`, bailout) recycles the worker instead of
  leaving it answering 500.
- Planned recycles no longer accumulate crash backoff, and small
  `--max-requests` limits are staggered.
- Requests reaching a worker whose slot is held by a stream wait for it
  instead of getting 503.
- `Response::streamOutput()` streams echoed output without tearing down output
  buffers (streamed responses poisoned non-PAM bridges).
- Multipart array fields (`files[]`, `a[b][c]`) follow PHP's rules.
- `pam artisan` runs with CLI identity again; `pam -`/`-f`/stdin execute scripts
  like php-cli; `pamd` no longer inherits the caller's pipes.

## 2.2.12 - 2026-11-09

Fixes from a clean-room first run on Ubuntu 22.04 and 24.04.

- Bundled libraries resolve through a `$ORIGIN` RUNPATH set with `patchelf`
  instead of `LD_LIBRARY_PATH`. The variable no longer leaks into child
  processes, so the system `curl` no longer loads PAM's libcurl and fails with
  `undefined symbol curl_global_trace` during `pam init` and `pam self-update`,
  and the bare `bin/pam` started by package commands finds libsodium. Packaging
  fails closed when a bundled library does not resolve without the variable.
- The Composer installer runs in a child `pam` process; starting PHP Embed twice
  in one process segfaulted on Ubuntu 22.04 (`pam init`, first run).
- `pam init --template desktop` creates a PAM Desktop 2 application
  (`pushinbr/pam-desktop` `^2.1`): it writes the Composer manifest with the
  `App\` autoload and scripts, installs it and runs `pam desktop init`.
- `pam init --template product` generates its Desktop surface as a PAM Desktop 2
  application too; the home screen reads the Server status through the shared
  contract. The PAM Desktop 1.x (Servo web view) scaffold is gone.
- A failed `pam init` removes the directory it created, so a retry does not
  stop at "directory is not empty".
- `date.timezone` defaults to the system zone (`TZ`, then the
  `/etc/localtime` link) instead of PHP's UTC fallback; php.ini and `-d` still
  override it.
- Docs: PAM Desktop 2 is released; the first run goes through the PAM CLI
  (`pam init --template desktop`, `pam desktop dev`), with notes for
  `~/.local/bin` on `PATH`, no `php` on `PATH`, tzdata and the GTK packages.

## 2.2.11 - 2026-11-08

- First published release of the 2.2.10 changes below; the `v2.2.10` tag was
  never released because the macOS build used Linux-only `getrandom(2)` for
  the runtime directory name. The name now comes from `/dev/urandom`, which
  both platforms provide, and the Linux-only prefork hook no longer trips
  `-D warnings` on macOS.
- Cluster integration tests allow slower shared CI runners to boot and
  replace workers instead of failing on timing alone.

## 2.2.10 - 2026-11-08

- Prefork workers (Linux, `--workers` > 1): a zygote starts the Zend Engine and
  OPcache/JIT once per generation and forks workers before any PHP code runs, so
  workers share one OPcache/JIT segment instead of one copy each. With 8 Laravel
  workers this cut last-level cache misses per request from ~1,160 to ~160,
  raised throughput ~10%, and lowered total RSS from ~840 MB to ~627 MB and PSS
  from ~535 MB to ~167 MB. If the zygote dies, its workers die with it and the
  master restarts them with `exec`, without sharing, until the next reload.
  `PAM_PREFORK=0` keeps the previous exec-per-worker model.
- Least-connections balancing between sibling workers for plain HTTP: a worker
  that accepts a connection while holding 2+ more than its least loaded sibling
  hands the socket over with `SCM_RIGHTS` (once per connection). Per-worker
  keep-alive connections went from 10-23 to 15-17 for 128 clients on 8 workers.
  Together with prefork, p99 went from 26-37 ms to 14-15 ms on the same workload.
  TLS connections are not balanced yet. `PAM_BALANCE=0` disables it.
  Hand-off hardening: only connected (non-listening) TCP sockets are served,
  rejected descriptors release the count the sender reserved, counters
  saturate at zero, and a draining worker unlinks its inbox and serves what is
  already queued instead of closing it with a reset.
- Forked workers are signalled through their zygote, which only signals PIDs
  it has not reaped (no `kill()` on a possibly recycled PID), and the zygote
  refuses to fork unless it is single-threaded.
- The master's runtime directory is created atomically with mode 0700 and a
  random name, and is verified (owner, mode, not a symlink) before use.
- The worker state publisher no longer polls every 5 ms: it sleeps until the
  state changes and coalesces Busy/Ready flips and metrics into at most one
  write per 100 ms, while readiness and draining are still published at once.
  Idle workers now perform no periodic wakeups and busy workers no longer write
  their state file on every request.
- Package commands of Composer path repositories installed as symlinks now
  load: each package's commands are bounded by the resolved package
  directory instead of the project root, so `pam desktop dev` and other
  package commands work in projects developed against a local framework
  checkout. A script that leaves its own package is still refused, and a
  package whose resolved directory is the filesystem root, the user's home
  or an ancestor of the project, or whose `install-path` is absolute, is
  refused. Packages that pointed a command at a script outside their own
  directory must move that script into the package.
- Security: updated dependencies with published advisories — h2 0.4.20,
  quinn-proto 0.11.19, rustls 0.23.46, rustls-webpki 0.103.16,
  webpki-roots 1.0.11, tokio 1.54.1 and chacha20 0.10.2 — and patch
  releases of the Symfony packages in the Composer compatibility fixtures.
  `cargo audit` and `composer audit` are clean again.
- PHP stream readiness registers descriptors through
  `AsyncFd::register_with_interest`, replacing the API tokio 1.54
  deprecates as unsound.
- The ecosystem catalog registers pam-native-contacts, -drawer, -i18n,
  -location, -notifications, -sensors, -toast and -webview, and drops the
  now private pam-native-media-editor, so the release inventory gate
  matches the public push-in plugin set (47 repositories).

## 2.2.9 - 2026-10-28

- First published release of the 2.2.8 changes below; the `v2.2.8` tag was
  never released because its ecosystem certification failed.
- The ecosystem catalog registers `pam-native-analytics` and
  `pam-native-lottie`, so the release inventory gate matches the public
  push-in plugin set (40 packages).

## 2.2.8 - 2026-10-26

- macOS runtime: the embedded PHP now ships the same working extension set as
  the Linux CLI where the macOS SDK provides the libraries: mbstring, iconv,
  openssl, zlib, curl, sqlite3/pdo_sqlite, libxml (dom, xml, xmlreader,
  xmlwriter, SimpleXML, xsl), fileinfo, posix, pcntl, sockets, bcmath,
  calendar, exif, ftp and the System V IPC extensions. Composer and Laravel
  refused to start on the previous macOS runtime (`iconv OR mbstring ... missing`).
- Composer bootstrap: the installer and its signature are downloaded by PAM
  with curl over TLS 1.2+, bounded in size, and verified before the embedded
  PHP runs the installer, so a runtime without `openssl` stream wrappers can
  still install Composer.
- `pam -n <script>` ignores php.ini like the PHP CLI (`php_ini_ignore` in the
  Embed SAPI, so the compiled-in prefix `php.ini`, `PHPRC` and the scan
  directory are all skipped while `-d` entries still apply); `pam doctor` no
  longer reports a bogus `cannot open -n` error when comparing with a host PHP
  CLI.
- Composer bootstrap files are named per process, so two concurrent
  `pam composer` runs cannot verify one process's signature against the
  other's installer.
- `install-macos.sh` is an explicit macOS entrypoint for the verified
  installer; the identity probe now allows 30 s wall-clock on slow or
  virtualized storage while keeping the 5 s CPU budget.
- CI and release builders are pinned to the certified PAM Native iOS parity
  commit, including its VS Code extension 0.1.1 assets. Compatibility locks
  update Symfony HttpFoundation to 8.1.9 and Livewire to 4.4.8, clearing the
  CVE-2026-108082 and GHSA-mhf7-xp6r-6qrc advisories.

## 2.2.7 - 2026-10-03

- Resolve released PAM Native and Native UI packages by default. Local Composer
  paths now require an explicit environment variable, and release candidates
  can use the full PAM Native repository as their package root.
- Dispatch Native package commands against the SDK installed by Composer when
  present, while preserving an explicitly configured SDK path.
- Require a fresh Android process and actual rendered text in the community
  first-run gate. Detect Native template and runtime exceptions before accepting
  screenshot evidence. Keep gate logs outside generated apps so a development
  watcher cannot reload itself from its own log writes, and stop the complete
  development process group between Core and UI starters. Launch the Laravel
  starter with its generated `pam.php` entrypoint.
- Refresh the Laravel compatibility lock to patched Laravel, CommonMark, and
  Flysystem releases after new security advisories.

## 2.2.6 - 2026-09-06

- Pass the default `src` target explicitly through `pam format --check` and
  the isolated formatter subprocess used by `pam lint`, preserving the
  zero-argument formatting contract after PHP lifecycle isolation.

## 2.2.5 - 2026-09-06

- Run formatter and Composer validation gates in isolated PAM child processes,
  preventing intermittent crashes when `pam lint` would initialize PHP Embed
  more than once in the same process.
- Update the Laravel compatibility fixture to patched CommonMark and Livewire
  releases after their newly published security advisories.

## 2.2.4 - 2026-08-26

- Generate every Native UI starter and the bounded product workspace against
  the public PAM Native UI 1.x `AppScreen` and Material `p-*` contracts,
  preventing clean Android launches from falling through to removed legacy
  component tags.
- Extend the clean-project regression assertions to reject legacy
  `PamUIProvider`, `Heading`, and `ButtonText` markup in newly generated apps.
- Always remove allowlisted regenerable build outputs after contextual
  `pam dev` exits, including failed sessions, while preserving source,
  dependencies, data, evidence and final `dist` deliverables.
- Require the runtime CI job to execute the same bounded cleanup under
  `if: always()` after validation completes.
- Apply mandatory cleanup to every runtime release builder, required release
  gate, and per-package ecosystem certification job after declared artifacts
  and evidence have been retained.
- Allow maintainers to re-run the exact CI and required-gate contracts manually
  when GitHub does not materialize a push or pull-request event.

## 2.2.3 - 2026-08-26

- Complete loader isolation for Composer binaries that re-enter through the
  packaged `php` launcher: keep PAM's private libraries only through Embed and
  extension initialization, then restore a clean host environment before
  package code starts curl, Gradle, git or other platform tools.

## 2.2.2 - 2026-08-26

- Isolate Composer package executables and their platform-tool descendants
  from PAM's private Linux and macOS dynamic-loader paths, preventing host
  tools such as curl, Gradle and git from loading incompatible bundled
  libraries during clean mobile first runs.
- Preserve the mandatory raw, HTTP, Laravel, mobile and Native UI clean-room
  release gate that detected the loader-boundary regression before release.

## 2.2.0 - 2026-08-25

- Generate Core and UI mobile applications against the stable PAM Native 1.x
  and PAM Native UI 1.x contracts while preserving independent Composer
  packages and optional capabilities.
- Make clean `pam init` plus `pam dev` journeys for raw, HTTP, Laravel, mobile
  and Native UI starters a mandatory release gate, including emulator launch,
  process, Logcat and screenshot evidence for Android products.
- Pin PAM Native 1.0, the official plugin capability contracts and PHP 8.5
  runtime inputs to immutable, CI-certified revisions.

## 2.1.0 - 2026-08-24

- Move request bodies into persistent PHP workers without an intermediate
  allocation or byte-for-byte copy on HTTP/1 and HTTP/3 hot paths.
- Use fat LTO and one codegen unit for public release builds.
- Add a dedicated profiling build with symbols plus reproducible PGO training
  and optional Linux x86_64 BOLT post-link optimization.
- Document evidence-driven profiling and the existing HTTP load, soak,
  startup, recovery, tail-latency, throughput, and memory gates.
- Bundle and generate projects against the canonical PAM Native 0.10 line and
  its matching PAM Native UI 0.10 compatibility contract.

## 2.0.20 - 2026-08-24

- Bundle the certified PAM Native 0.9.1 SDK and Android engines so Composer
  applications cannot combine the new PHP protocol with an older native host.
- Pin CI, visual, evidence, Android and iOS certification to the same immutable
  PAM Native 0.9.1 revision used by the runtime release.
- Generate Core and UI mobile projects against the compatible PAM Native 0.9
  and PAM Native UI 0.9 package lines.

## 2.0.19 - 2026-08-24

- Add the stable `pam production certify` release-readiness command.
- Register `pushinbr/pam-native-image` in the official ecosystem catalog.
- Delegate contextual `pam dev` sessions in Desktop projects to the
  Composer-provided Desktop host and infer the current project directory when
  no target is supplied.

## 2.0.15 - 2026-08-24

- Package the embedded `php` launcher as a regular executable script so the
  hardened public installer accepts runtime archives without weakening its
  special-file policy.

## 2.0.14 - 2026-08-24

- Run Composer lifecycle scripts through PAM's bundled PHP 8.5 runtime on
  Linux and macOS, preventing host-PHP ABI conflicts and platform-check
  failures when projects invoke `php` from Composer scripts.

## 2.0.13 - 2026-08-23

- Keep package command discovery scoped to the active project so a nested app
  without `vendor/` can run `pam composer install` instead of inheriting an
  ancestor workspace's commands.
- Make `pam start` and `pam serve` enter the native development flow when run
  inside a PAM Native project.
- Generate mobile projects against the public PAM Native 0.8.4 release without
  retaining an installation-specific Composer path repository.
- Give the imperative mobile starter an explicit full-screen palette so its
  text and button remain visible under dark Android system themes.

## 2.0.12 - 2026-08-23

- Simplify PAM Native project startup, generated public dependency resolution
  and the default visible Android starter experience.

## 2.0.11 - 2026-08-23

- Bundle PAM Native 0.8.2 so Android runtime installation resolves the
  independently versioned asset from the PAM stable release channel.

## 2.0.10 - 2026-08-23

- Generate official UI mobile projects against `pushinbr/pam-native-ui ^0.6`,
  the package line compatible with the bundled PAM Native 0.8 SDK.

## 2.0.9 - 2026-08-23

- Isolate Composer-provided executable commands from the embedded PHP ini so
  host-PHP shebangs cannot load extensions built for another module ABI.
- Expose the bundled PAM Native SDK automatically to contextual native commands.

## 2.0.8 - 2026-08-23

- Isolate the optional host-PHP inspection in `pam doctor` from PAM's bundled
  PHP 8.5 configuration, preventing cross-ABI extension warnings.
- Consume the certified PAM Native 0.8.1 engine for Android distributions.
- Generate mobile projects against the PAM Native 0.8 package line.

## 2.0.7 - 2026-08-22

- Generate new HTTP applications with the permanent
  `pushinbr/pam-http-testing` package family.
- Keep PHP 8.5 as the default generated application runtime and certify
  public Composer package installation on PHP 8.5.
- Retry transient Composer advisory-service failures while keeping dependency
  audits fail-closed after a bounded number of attempts.
- Avoid duplicate branch/PR Octane runs and serialize advisory audits to stay
  within the public security service's availability envelope.

## 2.0.6 - 2026-08-22

- Keep Linux clean-host extension certification fail-closed while recognizing
  the single deterministic timezone warning emitted before shared timezonedb
  can replace Debian PHP's system database.

## 2.0.5 - 2026-08-22

- Bundle the pinned IANA timezone database with Linux distributions so PAM's
  embedded PHP 8.5 remains warning-free on minimal hosts without system tzdata.

## 2.0.4 - 2026-08-22

- Preserve the canonical release tag across distribution-certification steps so
  signed evidence always carries a valid v-prefixed SemVer identity.
- Keep inline PHP source intact inside the isolated Linux certification shell.

## 2.0.3 - 2026-08-22

- Certify packaged extension inventories through PAM's supported inline PHP
  execution contract instead of treating PHP CLI `-m` as a PAM option.

## 2.0.2 - 2026-08-22

- Make Linux master-death certification distinguish exited zombie workers from
  live workers when container PID 1 delays reaping them.

## 2.0.1 - 2026-08-22

- Treat Linux zombie dashboard processes as stopped so containerized shutdown
  does not wait until the control-plane deadline.
- Record benchmark source identity from the explicit release environment when
  mounted CI checkouts cannot be queried safely by Git.

## 2.0.0 - 2026-08-21

- Add `pam support` for bounded, path-redacted and integrity-digested Doctor
  reports, with zero persistence by default and private create-once JSON output.
- Stop retaining the disposable release binary from ordinary CI pushes after its
  isolated bundle smoke test; distributable artifacts remain release-owned.
- Run all 26 ecosystem packages against their newest constraint-compatible
  dependency graph after a non-mutating preflight, validating committed locks
  instead of allowing stale locks to hide publication incompatibilities.
- Execute every ecosystem package on both supported PHP 8.4 and PHP 8.5 runtime
  lines before any PAM or PAM Native publication can proceed.
- Test both the newest and lowest dependency graphs permitted by every package,
  including exact Native-candidate provenance at both constraint boundaries.
- Disable Composer plugins/scripts during ecosystem resolution and fail each
  graph on security advisories or abandoned dependencies before tests execute.
- Publish a validated schema 1 compatibility artifact covering all 52
  package/PHP combinations and 104 dependency-graph executions for one PAM SHA.
- Record each package commit and SHA-256 fingerprints of both tested Composer
  locks so compatibility evidence can be reproduced at exact source boundaries.
- Record and enforce one exact Native candidate Git commit across every
  dependent package/PHP result emitted by a core tag certification.
- Bind every Native-dependent ecosystem job to the exact `pam-native-php` tag
  candidate and verify its resolved lock version before allowing publication.
- Bind manual Runtime releases and their 26-package compatibility matrix to the
  same explicitly selected immutable tag.
- Report the complete Runtime, Native and Desktop build footprint from
  `pam info` while retaining the legacy `.pam-native` JSON measurement.
- Clean only regenerable Android build/Gradle outputs and Xcode's canonical
  `.pam-native/ios/App/DerivedData` before Native development rebuilds without
  removing generated hosts, sources or evidence.
- Add bounded, non-blocking OTLP/HTTP JSON server-span export with W3C parent
  lineage, HTTPS enforcement, controlled retries, redacted attributes and
  Prometheus delivery counters.
- Add reproducible OTLP interoperability certification against a signed,
  digest-pinned official OpenTelemetry Collector with bounded, tamper-evident
  CI artifacts.
- Refresh the PAM Desktop starter with the cross-surface run-green identity,
  truthful bridge lifecycle states, WCAG contrast gates, high-contrast and
  forced-color support, and a 375 px responsive visual contract.

## 1.0.3 - 2026-08-11

- Add the optional `pushinbr/pam-octane` bridge for Laravel Octane 2.19+ on
  Laravel 12 and 13, preserving Octane's worker lifecycle over PAM's native
  Rust/Tokio HTTP transport.
- Add supervised `pam octane:start`, `octane:status`, `octane:reload` and
  `octane:stop` commands with independent route-aware worker pools.
- Add bounded public response caching, authenticated tag invalidation,
  stale-while-revalidate and bounded route metrics for Octane workloads.
- Add cooperative HTTP/Redis I/O, isolated bounded PDO execution and protocol
  fuzzing contracts used by persistent Laravel workers.
- Add a PHP 8.4 × Laravel 12/13 package matrix, native end-to-end smoke,
  public-release installation smoke and reproducible benchmark/soak gates.
- Add PAM Octane publication metadata, community templates, security guidance,
  release checklist and private vulnerability reporting instructions.
- Updated `pam init --template desktop` to the PAM Desktop 1.2
  convention-first API with `#[Desktop]`, typed method commands, listeners,
  dependency injection, explicit permissions, and typed named windows.
- Updated new desktop projects to `pushinbr/pam-desktop:^1.2` and protocol 6.

## 1.0.2 - 2026-08-10

- Make fresh API projects immediately pass `pam format --check`, `pam lint`,
  and `pam test` by installing Pint and emitting formatter-clean PHP.
- Add complete Composer publication metadata to generated applications and an
  explicit escape hatch for public-install tests run from source checkouts.
- Publish checksum-verified PHP 8.4/8.5 Android runtimes and prebuilt native
  engines; `pam doctor --fix` installs them without requiring Rust locally.

## 1.0.1

- Publish the official Composer packages under the organization-owned
  `pushinbr/*` namespace so fresh public installs work from Packagist.
- Isolate Intel macOS runtime packaging from iOS simulator cross-builds.

All notable changes are documented here. The project follows Semantic Versioning
after the first stable release.

## 1.0.0 - 2026-08-10

- Adopted the Apache License 2.0 across the PAM runtime, native SDK,
  Composer packages, examples, and publication metadata. PAM may now be used,
  modified, forked, and distributed for any purpose, including commercially,
  subject to the Apache-2.0 terms.
- Updated the `pam init --template desktop` starter to protocol 5 and
  `pam/desktop` 0.5, including a polished signed-update status surface.
- Documented cross-platform DMG/MSIX packaging, feed signing, automatic updates
  and rollback while keeping the public workflow under `pam desktop`.
- Added the interactive PAM launcher and contextual project lifecycle: init,
  doctor/fix, development, generators, packages, quality, build, signing,
  packaging, and release gates.
- Added application and Composer-package CLI extension, stable JSON discovery,
  embedded Composer/Artisan execution, and generated command documentation.
- Added the `.pam` formatter and LSP with managed VS Code, Neovim, and Helix
  integration.
- Certified PAM Native Android end to end on APIs 26 and 36, including the PHP
  Embed runtime, emulator execution, and signed APK/AAB production artifacts.
- Added the generated UIKit/Xcode host, iOS PHP 8.4 and 8.5 XCFrameworks,
  simulator execution, IPA export tooling, and extension targets for Share,
  Health, Media, Widgets, App Intents, and Live Activities.
- Published the six first-party server Composer packages under coherent `^1.0`
  constraints and added release gates that reject version/tag drift.
- Reorganized the public documentation around installing PAM first and using
  one contextual command surface across the ecosystem.

## 0.1.1 - 2026-07-23

- Rebuilt official x86_64 and ARM64 runtimes on a glibc 2.35 baseline.
- Bundled the non-system shared-library closure required by PHP Embed and the
  curated extension set, removing accidental host-library dependencies.
- Added a portable release validation path and deterministic non-interactive
  toolchain installation for private repositories.
- Restricted the supported Laravel matrix to Laravel 12 and 13.

## 0.1.0 - 2026-07-23

- Official Linux archives now ship an isolated PHP Embed runtime, curated common
  extensions and private INI configuration; installed users do not need system
  PHP, Composer or Rust.
- Added validated, least-privilege Composer package releases from the monorepo to
  six read-only distribution mirrors, with isolated histories and immutable tags.
- Added a rootless, checksum-verifying installer for release bundles that include
  PAM's private PHP Embed runtime, removing PHP/Rust toolchains from end-user setup.
- Made signal watchers robust to inherited blocked signal masks while restoring the
  previous handler, mask and asynchronous-dispatch mode during cleanup.
- Renamed the project and every public prefix to **Pam — PHP, Always in Memory**.
- Added `pam composer`, including a verified first-run Composer download executed
  by Pam's own Embed SAPI without requiring a system PHP CLI.
- Added interactive and non-interactive `pam init` presets for raw Pam, Pam API,
  API + Socket, Laravel, and Laravel + Socket, with automatic dependency install.
- Added the binary-owned `Pam\Laravel` persistent host, request-container
  sandboxes, framework state resetters, streamed/binary response conversion, a
  locked Laravel 13 compatibility contract, and an RSS isolation soak.
- Added first-class `pam artisan` with CLI SAPI identity, standard streams,
  arguments, exit codes, queue workers and scheduler compatibility.
- Expanded the Laravel contract to framework 12/13, SQLite/MySQL/PostgreSQL,
  Redis, database queues, Sanctum, Scout, Livewire, Inertia, Reverb and active
  Telescope/Pulse persistence; Horizon and Socialite run on their supported
  Laravel 12 package matrix.
- Rewired request sandboxes across Events, Eloquent, database connections,
  Bus/Pipeline, validation/translation, notifications, broadcasting, hashing,
  views and routing, with executable request-scoped injection and locale
  isolation contracts.
- Added provider-safe bootstrap requests, normalized Embed uploads, persistent
  manager warmup, session-store cleanup and automatic preparation of hardened
  Laravel storage paths.
- Removed PHP CLI and system Composer as mandatory `pam doctor` dependencies;
  platform/autoload validation now runs in Embed and CLI parity is an optional
  diagnostic when a CLI installation exists.
- Enforced one Laravel request or Socket callback per worker to prevent unsafe
  interleaving through process-global managers and facades; scale remains
  process-based through the supervised worker cluster.
- Added incremental Laravel `StreamedResponse`/`BinaryFileResponse` delivery with
  native backpressure, async callback support, disconnect cancellation, `Range`
  and `HEAD` preservation, and post-stream kernel termination.
- Added `maxResponseBytes` and `maxResponseChunkBytes` transport boundaries for
  buffered and streaming responses; over-limit streams now fail the body transport.
- Hardened worker supervision for overlapping PHP executions by retaining the
  oldest active deadline, and made aggregate metrics publish a coalesced final
  idle snapshot after traffic stops.
- Added Laravel-aware `pam dev` hot reload and a reproducible, no-benchmark-theater
  comparison protocol for Pam, FrankenPHP, and Swoole.
- Split application features into optional Composer packages, now published as
  `pushinbr/pam-api`, `pushinbr/pam-socket`, `pushinbr/pam-psr-bridge`,
  `pushinbr/pam-testing`, `pushinbr/pam-core-api`, and `pushinbr/pam-skeleton`.
- Added parameter routing, a precompiled middleware pipeline, bounded rate-limit
  state, safe Composer provider discovery, and in-memory application tests.
- Added a typed Zend-to-Tokio suspend/resume protocol with concurrent request
  Fibers, request deadlines, cancellation guards, and isolated HTTP state.
- Added native stream readiness, DNS, filesystem, process and signal operations,
  plus bounded streams, incremental HTTP/SSE and a secure HTTP client.
- Added request scopes with deterministic cleanup, sampled leak detection, native
  ABI capability discovery, diagnostics, tracing, profiling and live `pam top`.
- Added `pam build` self-contained bundles with a PHP ABI library, checksummed
  manifest, relocatable ELF lookup, and strict project/symlink boundaries.
- Expanded the locked Composer contract with Illuminate 13, Symfony HttpKernel 8,
  Slim 4, Amp, Revolt, ReactPHP, Guzzle 8, Monolog and OpenTelemetry.
- Added master/worker readiness, watchdog enforcement, restart backoff, and safe
  generational reload.
- Added a master control plane for liveness, startup, readiness, and aggregate
  Prometheus metrics.
- Added bounded request cleanup, Fiber cancellation, periodic allocator cache
  release, and an RSS soak test.
- Hardened ProcessPool limits, termination, WebSocket resume tokens, and Redis/NATS
  adapters.
- Added container, systemd, CI, audit, compatibility, and production guidance.
- Fixed successful PHP programs that explicitly call `exit(0)` (including
  PHPUnit and Pest) being reported as failures by the Embed boundary.
