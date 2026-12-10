# AGENTS.md

A Laravel application served by PAM's Laravel host (`pam.php`): the application boots once per worker and serves many requests, as with Octane.

## Commands

- `pam composer install` and `pam composer require <vendor/package>`.
- `pam dev pam.php`: serve on http://127.0.0.1:3000 and reload on changes.
- `pam artisan <command>`: Artisan, e.g. `pam artisan migrate` or `pam artisan make:controller Name`.
- `pam test`: run the test suite inside PAM.
- `pam start pam.php`: the production cluster.

## Layout

The usual Laravel layout (`app/`, `routes/web.php`, `routes/api.php`, `config/`, `database/`, `resources/`, `tests/`), plus:

- `pam.php`: the PAM entry point; pass it to `pam dev` and `pam start`.
- `pam.json`: the project manifest.

Because the application stays in memory, do not keep request data in singletons, static properties or service-provider state: resolve request-bound services per request.

__RUNTIME__
