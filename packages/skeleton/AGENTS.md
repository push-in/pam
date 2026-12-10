# AGENTS.md

A Nimbus API application on the PAM runtime (`pushinbr/nimbus-skeleton`): Nimbus, the Arcano ORM, a products slice with controller, request, DTO, service, repository and resource, health checks and a production `Dockerfile`.

## Commands

- `pam composer install`: install the dependencies (`pam composer require <vendor/package>` adds one).
- `pam composer migrate` and `pam composer seed`: run the migrations and the seeders (`DB_CONNECTION` and `DB_DATABASE` choose the database).
- `pam dev index.php` (or `pam composer dev`): serve on http://127.0.0.1:3000 and reload on changes (`PAM_PORT` sets the port).
- `pam test`: run the PHPUnit suite inside PAM.
- `pam format` and `pam lint`: format the code and run the static checks.
- `pam make:controller Name`, `pam make:service Name`, `pam make:repository Name`, `pam make:migration create_things_table`: generators (`pam help make:controller` lists all of them).
- `pam bin/nimbus tinker`: an interactive shell over the application.

## Layout

- `routes.php`: every route, registered on `$router`.
- `app/`: `Controllers/` stay thin; `Requests/` validate into typed `Data/` DTOs; `Services/` own the use cases; `Repositories/` isolate Arcano persistence; `Resources/` shape the JSON; `Models/` are Arcano `#[Entity]` classes (`App\` namespace).
- `bootstrap/app.php`: builds and returns the `Nimbus\App`.
- `database/`: migrations, factories and seeders; `bin/migrate` runs them.
- `tests/ApplicationTest.php`: in-memory tests with `RefreshDatabase` on SQLite.

To add an endpoint: a route in `routes.php`, a controller method that calls a service, and a test in `tests/`; then `pam test`.

## How PAM runs this code

PAM keeps PHP in memory: each worker boots the application once and then serves many requests from it.

- Statics, globals, singletons and closures captured at boot live as long as the worker and are shared by every request it serves. Keep request data (the current user, the request body, per-request caches) in local variables or request scope, never in a static or a global.
- Run PHP through the `pam` CLI. It carries its own PHP, extensions and Composer, so a system `php` or `composer` is not needed and may not match: use `pam composer …`, `pam <script.php>` and `pam exec <script.php>`. In `composer.json` scripts, call `pam …` or `@php`, never a bare `php`.
- `pam help <command>` explains any command. `pam doctor` checks the project and the runtime.

Docs: https://pamphp.com/ (index for agents: https://pamphp.com/llms.txt).
