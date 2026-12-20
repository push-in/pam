# AGENTS.md

A PAM web application: Nimbus with sessions, CSRF protection, server-rendered views, translations, a database and login, registration and password reset screens.

## Commands

- `pam composer install`, then `pam exec bin/migrate`: install the dependencies and create the database tables.
- `pam dev index.php`: serve on http://127.0.0.1:3000 and reload on changes (`PAM_PORT` sets the port).
- `pam test`: run the PHPUnit suite inside PAM.
- `pam views:check`: compile every view and report errors.
- `pam format` and `pam lint`: format the code and run the static checks.
- `pam make:controller Name`, `pam make:view name`, `pam make:migration create_things_table`: generators (`pam help make:controller` lists all of them).
- `pam start index.php`: the production cluster.

## Layout

- `routes.php`: every route, registered on `$router`; protected pages use the `App\Middleware\Authenticate` middleware.
- `app/`: controllers, middleware, models, the user provider (`app/Auth/Users.php`) and `app/Providers/AppServiceProvider.php` (`App\` namespace).
- `resources/views/`: the `.nim.php` views. `lang/en` and `lang/pt_BR` hold the translations.
- `database/`: migrations, factories and seeders; `bin/migrate` runs the migrations.
- `bootstrap/app.php`: builds and returns the `Nimbus\App`. `tests/` boots it the same way.
- `.env`: the local settings, with a generated `APP_KEY`; it is not committed.

Forms that change state post with the CSRF token, as the starter forms do.

__RUNTIME__
