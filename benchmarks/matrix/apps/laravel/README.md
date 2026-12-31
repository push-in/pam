# Laravel (Octane)

`laravel/laravel` (Laravel 13.50) with Laravel Octane 2.28, in production mode: the values of [`server.env`](server.env) (`APP_ENV=production`, file sessions, a fixed benchmark key), an authoritative class map, and config, routes and views cached by `php artisan optimize` (`setup.sh`). The skeleton's tests, database, front-end files and agent guides are left out.

[`routes/bench.php`](routes/bench.php) holds the routes that need no session, outside the `web` middleware group, as API routes would be (no cookies, and no CSRF check on `/upload`); `/fortunes` renders a Blade view. `/session` is in [`routes/web.php`](routes/web.php), with the `web` group's encrypted cookies and session.

| Server | Entry | How it runs |
|---|---|---|
| pam | [`pam.php`](pam.php) | [pam-octane](https://github.com/push-in/pam-octane): the worker script `php artisan octane:start --server=pam` gives `pam start`, Octane's own `Worker` behind PAM's transport |
| frankenphp | [`worker.php`](worker.php) | Octane's FrankenPHP worker (`vendor/laravel/octane/bin/frankenphp-worker.php`, through the stub Octane publishes) |
| fpm | [`public/index.php`](public/index.php) | the skeleton's front controller, Laravel booted on every request |
| swoole | [`swoole.php`](swoole.php) | Octane's Swoole server, started by Octane's own `StartSwooleCommand` (`octane:start --server=swoole`) with Octane's default Swoole options, `--task-workers=0` and `--max-requests=1000000000` |

Both Octane servers get the environment Octane's start commands give them, from [`server.pam.env`](server.pam.env) (`LARAVEL_OCTANE`, `PAM_OCTANE_STREAM_REQUESTS`, as `octane:start --server=pam` sets them) and [`server.frankenphp.env`](server.frankenphp.env) (`LARAVEL_OCTANE`, `MAX_REQUESTS`, as `octane:frankenphp` sets them). Worker recycling is off on both, as in `benchmarks/octane`: Octane's FrankenPHP worker restarts after `MAX_REQUESTS` requests (Octane's `--max-requests` default is 500), so it is set to 10⁹, and `pam start` runs with no limit. `/_runtime` adds `octane` (`LARAVEL_OCTANE` in `$_SERVER`, where Laravel looks for it), `octane_env` (in the process environment) and `max_requests`, so the `.env` of a run shows them. Under `pam start`, `$_SERVER` holds only the request's values, so `octane` is `false` there while `octane_env` is `true`.

Under Swoole, Octane starts `vendor/laravel/octane/bin/swoole-server` in a child PHP and sets `LARAVEL_OCTANE` itself; the child reads the matrix's php.ini through `PHPRC`. The only change to Octane's command is its "Server running" banner, printed as plain text: Octane renders it with Termwind, which needs ext-dom, and a minimal PHP build has none. Octane's parent process stays up next to Swoole's master, manager and workers, polling the server's output, as it does in production.

The PHP-FPM build needs `openssl` (Laravel encrypts its cookies): `PHP_FPM_EXTENSIONS="pdo.so pdo_pgsql.so intl.so openssl.so"`.
