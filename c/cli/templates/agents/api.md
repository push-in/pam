# AGENTS.md

A PAM API project: Nimbus (routing, container, middleware, testing) and the Arcano ORM, served by the PAM runtime.

## Commands

- `pam composer install`: install the dependencies (`pam composer require <vendor/package>` adds one).
- `pam dev index.php`: serve on http://127.0.0.1:3000 and reload on changes (`PAM_PORT` sets the port).
- `pam test`: run the PHPUnit suite inside PAM (`pam test --filter Name` runs part of it).
- `pam format` and `pam lint`: format the code and run the static checks.
- `pam make:controller Name`, `pam make:test Name`, `pam make:migration create_things_table`: generators (`pam help make:controller` lists all of them).
- `pam start index.php`: the production cluster.

## Layout

- `routes.php`: every route, registered on `$router`, e.g. `$router->get('api/ping', [PingController::class, 'show']);`.
- `app/Controllers/`: controllers (`App\` namespace). A method takes `(Request $request, Response $response): Response` from `Pam\Http` and returns `$response->json([...])`.
- `bootstrap/app.php`: builds and returns the `Nimbus\App` (providers, middleware, bindings). `index.php`, the tests and `bin/nimbus` all load it.
- `tests/`: PHPUnit tests extending `Tests\TestCase`; requests run in memory, e.g. `$this->getJson('/api/ping')->assertOk()->assertJsonPath('message', 'pong');`.
- `database/`: migrations, factories and seeders.
- `pam.json`: the project manifest.

To add an endpoint: a route in `routes.php`, a controller method in `app/Controllers/`, and a test in `tests/`; then `pam test`.

__RUNTIME__
