# AGENTS.md

A raw PAM HTTP service: one `index.php`, no framework and no Composer dependency. `Pam\Http\Server` and the other `Pam\…` runtime classes are built into PAM.

## Commands

- `pam dev index.php`: serve on http://127.0.0.1:3000 and reload on changes (`PAM_PORT` sets the port).
- `pam start index.php`: the production cluster (`--workers N`).
- `pam composer init`: add Composer when the service needs packages, then `pam composer require <vendor/package>`.

## Layout

- `index.php`: the whole application. `Server::create()` gets one handler `(Request $request, Response $response): Response`; route on `$request->path` and answer with `$response->json(…)` or `$response->send(…)`.
- `pam.json`: the project manifest.
- `.env.example`: the variables the service reads.

__RUNTIME__
