# Serving a framework front controller

`pam_handle_requests()` lets a framework runtime (a `symfony/runtime` runner,
a Leaf or CodeIgniter bridge, your own front controller) serve HTTP from a
long-lived PAM worker without knowing the address, the worker count or how
PAM recycles workers. It is the PAM counterpart of FrankenPHP's worker
function, with one difference: the entrypoint registers a handler once and
PAM's C loop calls it for every request, so the entrypoint never loops.

```php
<?php
// public/index.php
require __DIR__.'/../vendor/autoload.php';

$app = new App();          // boot once per worker

pam_handle_requests(static function () use ($app): void {
    $app->handle($_SERVER, $_GET, $_POST, $_COOKIE, $_FILES);  // echo + header()
}, ['maxRequests' => 500]);
```

```sh
pam start public/index.php --workers 4 --listen 0.0.0.0:8080
```

## Contract

```php
function pam_handle_requests(callable $handler, array $options = []): void
```

- **The handler is native.** PAM fills `$_SERVER`, `$_GET`, `$_POST`,
  `$_COOKIE`, `$_FILES` and `php://input` for each request, and
  `http_response_code()`, `header()`, `setcookie()` and the output become the
  response, as under PHP-FPM. The handler receives the
  `Pam\Http\Response` transport as its only argument and may ignore it.
- **One request at a time.** A worker serves the next request only after the
  handler has returned, as a PHP-FPM child or a FrankenPHP worker thread does,
  even while the handler waits on PAM (a `Pam\Async` call, for example). A
  framework's kernel, container and request stack hold the state of the
  request being served, and a second one must not start in the middle of it.
  Requests wait in PAM's queue meanwhile; scale with `--workers`.
- **Call it once, from the entrypoint.** After it the entrypoint may return
  or `exit()` (`vendor/autoload_runtime.php` does `exit($runner->run())`): the
  worker keeps serving. A second call, or a call made while a request is being
  served, throws `\LogicException`.
- **Address.** Under `pam start` the server listens on `--listen IP:PORT`.
  Without the flag, it reads `PAM_HOST` and `PAM_PORT` from the environment,
  and falls back to `127.0.0.1:3000`. `--listen` overrides both variables for
  the workers, so code that reads `PAM_PORT` itself agrees with it. An invalid
  `PAM_PORT` throws `\InvalidArgumentException`.
- **Options.** `maxRequests` (int, default `0` = no limit of its own) starts
  the worker's PHP over after that many requests, as FrankenPHP runs its
  worker script again: the PHP request of the worker ends (statics, objects,
  the connections they hold and every directive the application changed go
  with it), a new one starts in the same process, and the entrypoint runs
  again. The listener and the open connections stay; requests that arrive
  meanwhile wait and are served after it, so none is lost. It costs about
  0.3 ms plus the entrypoint's own boot, against the fork and copy-on-write
  of a new process. The limit is staggered per worker as `--max-requests` is.
  `--max-requests`, when lower, replaces the worker process instead (the old
  one serves until its replacement is ready). If the entrypoint fails or does
  not call `pam_handle_requests()` with the same options again, no request
  runs on that PHP: the worker answers the requests it holds with 503 and
  `Retry-After`, as after a fatal error, and is replaced.
  `PAM_RESTART_IN_PLACE=0` makes `maxRequests` replace the process too. Any other key, or a value that is not an int of `0` or more, throws
  `\ValueError`.
- **Detection.** `pam start` sets `PAM_WORKER=1` in the environment of its
  workers and of the post-boot zygote, before the entrypoint runs. A runtime
  checks `getenv('PAM_WORKER') === '1'` (as `symfony/runtime` checks
  `FRANKENPHP_WORKER`) before it hands its front controller to PAM. `pam
  <script>` removes the variable, so a command a worker starts
  (`pam bin/console`) does not see it.

## Outside `pam start`

`pam server.php` and `pam dev server.php` serve `pam_handle_requests()` too, on
the same address, in one process. `PAM_WORKER` is not set there, and
`maxRequests` is ignored: no supervisor would start a replacement.

## Older form

`Pam\Http\Server::createNative($handler)->listen($port, $host)` keeps working
and runs the same handler. Its port is now optional: `listen()` without a port
uses the address above. A port given in code always wins.
