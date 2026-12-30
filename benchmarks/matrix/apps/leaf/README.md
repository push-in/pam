# Leaf

A Leaf 5.2 application ([`app.php`](app.php)): `app()` routes, `response()` helpers, [leafs/session](https://github.com/leafsphp/session) with PHP's file handler in `sessions/`, and a [Bare UI](https://github.com/leafsphp/bareui) view for `/fortunes`.

| Server | Entry | How it runs |
|---|---|---|
| pam | [`pam.php`](pam.php) | [pam-leaf](https://github.com/push-in/pam-leaf): the worker script `vendor/bin/pam-leaf start` gives `pam start`, which boots the app once and drives it with `App::handleWorkerRequest()` |
| frankenphp | [`worker.php`](worker.php) | Leaf's own worker mode: `app()->run()` runs its `frankenphp_handle_request()` loop |
| fpm | [`public/index.php`](public/index.php) | the app on every request |

[`server.env`](server.env) sets `LEAF_WORKER=1` for every server. Leaf reads it once, when Composer's autoloader loads its functions, and PAM loads that autoloader before `pam.php` runs; FrankenPHP announces itself with `FRANKENPHP_WORKER`, and Leaf ignores `LEAF_WORKER` under PHP-FPM.

No Leaf release has the worker-runtime API pam-leaf needs yet, so `setup.sh` applies two patches to `vendor/` for every server (PHP-FPM and FrankenPHP run the same patched code):

- [`patches/leaf-worker-runtimes.patch`](patches/leaf-worker-runtimes.patch): leafsphp/leaf#344 (`src/` from v5.2.0 to the pull request's head), which adds `App::handleWorkerRequest()` and `App::finishWorkerRequest()` and makes FrankenPHP's loop use them;
- [`patches/leaf-session-worker-reset.patch`](patches/leaf-session-worker-reset.patch): the leafs/session change pam-leaf's tests use (a session closed with `close()` opens again on the visitor's next request in the same worker).

The PHP-FPM build needs no extension beyond `pdo` and `pdo_pgsql`.
