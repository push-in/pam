# Symfony

A Symfony 8.2 application (`symfony/framework-bundle`, `symfony/twig-bundle`, attribute routes, PHP config) in production mode: `APP_ENV=prod` from `extra.runtime.env` in `composer.json`, no `.env` files, an authoritative class map and a warm cache (`setup.sh`). The routes are in [`src/Controller/BenchController.php`](src/Controller/BenchController.php); `/fortunes` renders a Twig template, `/session` uses Symfony's session with PHP's file handler in `var/sessions`.

| Server | Entry | How it runs |
|---|---|---|
| pam | [`pam.php`](pam.php) | `SYMFONY_PAM=package` (default): [pam-symfony-runtime](https://github.com/push-in/pam-symfony-runtime), the worker script `vendor/bin/pam-symfony start` gives `pam start`. `SYMFONY_PAM=runner`: symfony/runtime's own `PamWorkerRunner` (needs `SYMFONY_RUNTIME_SRC` and a pam with `pam_handle_requests()`) |
| frankenphp | [`worker.php`](worker.php) | the front controller as the worker script; symfony/runtime picks its `FrankenPhpWorkerRunner` with its defaults (the kernel is not reset between requests, the worker script restarts every 500 requests) |
| fpm | [`public/index.php`](public/index.php) | symfony/runtime's `HttpKernelRunner`, the kernel booted on every request |

`/_runtime` adds `runner`, the symfony/runtime runner class the worker serves with, so the `.env` of a run shows which one each server used.

To time symfony/runtime with the `PamWorkerRunner` (a symfony/symfony branch that has it), install its `Runtime` component for every server and switch PAM to it:

```sh
SYMFONY_RUNTIME_SRC=/path/to/symfony/src/Symfony/Component/Runtime SYMFONY_PAM=runner \
    PAM_BIN=/path/to/pam benchmarks/matrix/run.sh symfony all
```

`setup.sh` replaces `vendor/symfony/runtime` with that directory (tests left out) before the class map is built, so FrankenPHP and PHP-FPM run the same symfony/runtime code.

The PHP-FPM build needs no extension beyond `pdo` and `pdo_pgsql`.
