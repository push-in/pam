# PAM examples

These small scripts show two ways to run PHP with PAM. Run the commands from the repository root unless a command changes directory.

## Hello World

`hello.php` prints one line and needs no Composer dependencies.

```bash
pam examples/hello.php
```

Expected output:

```text
Hello World from PAM!
```

## HTTP and Socket server

`server.php` starts a Nimbus HTTP app and a PAM Socket server. It serves:

- `GET /api/v1/ping`, with an optional `search` query value.
- `POST /api/v1/echo`, which returns the JSON body it receives.

The script loads `compat/composer-smoke/vendor/autoload.php`, so install that example's Composer dependencies first:

```bash
cd compat/composer-smoke
pam composer install
cd ../..
pam examples/server.php
```

The server reads these environment variables:

| Variable | Required | Default | Purpose |
|---|---|---|---|
| `PAM_PORT` | No | `3000` | HTTP port passed to `$app->listen()`. |
| `PAM_WS_RESUME_SECRET` | No | unset | Enables the Socket server's websocket resume secret when set to a non-empty value. Use a local secret; do not commit it. |

For example:

```bash
PAM_PORT=3000 pam examples/server.php
```

In another terminal, call the routes:

```bash
curl http://localhost:3000/api/v1/ping
curl 'http://localhost:3000/api/v1/ping?search=invoice'
curl -X POST http://localhost:3000/api/v1/echo \
  -H 'Content-Type: application/json' \
  -d '{"message":"hello"}'
```

The ping response contains `status`, `message` and the current `search` value. The echo response contains the decoded JSON body under `received`.

When a Socket client connects, the server emits a `welcome` event with an English message, the connection's `sessionId` and its `resumeToken`. It joins the `lobby` room, broadcasts incoming `chat_message` events, and prints a line when a socket disconnects.
