# pushinbr/nimbus-mcp

[Model Context Protocol](https://modelcontextprotocol.io) server for
[Nimbus](https://github.com/push-in/pam/tree/main/packages/nimbus) applications. AI agents and
IDEs call your tools and read your resources over Streamable HTTP (a Nimbus route behind your
authentication) or stdio (local clients).

This package is a thin adapter over the official PHP SDK, [`mcp/sdk`](https://github.com/modelcontextprotocol/php-sdk):
the protocol, attribute discovery (`#[McpTool]`, `#[McpResource]`, `#[McpResourceTemplate]`,
`#[McpPrompt]`) and the transports are the SDK's. Nimbus supplies the route, the container that
builds your handlers, the cache that holds MCP sessions, and authentication.

## Start here

Install PAM first (`curl -fsSL https://pamphp.com/install | sh`), then add the package to a
Nimbus application:

```bash
pam composer require pushinbr/nimbus-mcp
```

Requires PHP 8.4 and `pushinbr/nimbus` 0.8.21 or newer.

## Quick start

```php
// app/Mcp/Catalog.php: handlers are built by the Nimbus container (constructor injection).
final class Catalog
{
    #[\Mcp\Server\Capability\Attribute\McpTool(name: 'product_price')]
    public function price(string $sku): int { return Product::findOrFail($sku)->price; }
}

// bootstrap/app.php: mount() needs the Nimbus Authenticator your API already binds.
$app->container()->instance(\Nimbus\Auth\Authenticator::class, new \Nimbus\Auth\BearerTokenAuthenticator($tokens));
$mcp = new \Nimbus\Mcp\McpServer('shop', '1.0.0', basePath: dirname(__DIR__), discover: ['app/Mcp'],
    allowedHosts: ['api.example.com']);
$app->container()->instance(\Nimbus\Mcp\McpServer::class, $mcp); // for `mcp:stdio`
$mcp->mount($app, '/mcp');                                       // POST/GET/DELETE /mcp, behind auth()
```

Serve it with one worker (`pam start --workers 1`) or bind a shared cache first: MCP sessions live
in the Nimbus cache, and with the default `MemoryStore` the other workers answer `404` to a
session they did not open (see [How it works](#how-it-works)).

`mount()` puts the endpoint behind the container's `Authenticator` (`auth()`, see
[authentication](https://github.com/push-in/pam/blob/main/docs/nimbus/autenticacao.md)); without
one bound, `listen()` stops with a `LogicException`. A request without a
valid token ends with `401` (`application/problem+json`) before it reaches the SDK. Pass
middleware after the path to run them first (`$mcp->mount($app, '/mcp', true, 'throttle:60,1')`),
or `authenticated: false` for a public endpoint. A public endpoint needs a `throttle` middleware:
every `initialize` opens a session that the cache keeps for `sessionTtl` (1 hour by default).
CORS preflight (`OPTIONS`) needs no token.

Locally, `pam bin/nimbus mcp:stdio` serves the same tools over stdio (requires `symfony/console`).
For Claude Desktop:

```json
{ "mcpServers": { "shop": { "command": "pam", "args": ["bin/nimbus", "mcp:stdio"], "cwd": "/path/to/app" } } }
```

## How it works

- **Built once per worker.** The SDK server (registry, discovery, handlers) is built on the first
  request and reused by the persistent PAM worker; `builds()` reports how many times (1).
  Discovery results are also cached in the Nimbus cache, so other workers skip the scan.
- **Sessions in the Nimbus cache.** MCP sessions are stored through the `Nimbus\Cache\Repository`
  bound in the container (else `Cache::repository()`), under the `nimbus-mcp:` prefix. With
  `RedisCacheStore` (`pushinbr/nimbus-redis`) every worker and server shares them; with the default
  `MemoryStore` they belong to one worker, so run one worker or use Redis; with several workers
  and a `MemoryStore`, each worker logs a warning when it builds the server (PAM 2.2.45 or newer).
- **Asynchronous I/O in handlers.** The SDK runs every handler in a fiber of its own; this package
  sets the SDK's fiber scheduler so PAM's asynchronous I/O (Redis, database, HTTP client,
  `Pam\Async\delay()`) waits there without failing the request or blocking the worker's other
  requests. Discovery is loaded when the server is built, in the request fiber.
- **Sessions belong to their user.** The authenticated `Principal` is passed to the SDK, which
  refuses a session to any principal other than the one that opened it.
- **Per-request isolation.** Each HTTP request gets its own SDK transport; nothing about a request
  or session is kept in the `McpServer` object.
- **Host allow-list.** The SDK's DNS rebinding protection only answers the hosts in
  `allowedHosts` (default: `localhost`, `127.0.0.1`, `[::1]`); set your public host name in
  production, or every request gets `403`. Browser origins go in `allowedOrigins`. A request
  whose `Host` header is not one host name or address (with an optional port) gets `400`.
  Same-origin pages are compared with the request's own scheme; behind a proxy that terminates
  TLS, the worker sees `http`, so list your `https://` origin in `allowedOrigins`.

### Permissions per tool

Tool arguments come from the MCP client, so the user is read from the container. The request
scope (`Request`, `Principal`, `AuthContext`) is carried into the fiber the SDK runs each handler
in, so a handler built with the container sees the user of the current request:

```php
final class Orders
{
    public function __construct(private readonly \Nimbus\Container\Container $container) {}

    #[McpTool(name: 'refund_order')]
    public function refund(string $order): string
    {
        $user = $this->container->get(\Nimbus\Auth\Principal::class);
        $user->can('orders.refund') || throw new \Mcp\Server\Exception\ToolCallException('Not allowed.');
        // ...
    }
}
```

Over stdio there is no HTTP request and no `Principal` (`$container->has(Principal::class)` is
false): a handler that needs a user should check and refuse, since `get()` throws and the client
gets `Error while executing tool`.

### Extra SDK configuration

`configure` receives the SDK `Builder` before it builds, for tools registered by hand, prompts,
instructions or a logger. Keep the request-scope fiber context and the fiber scheduler this
package installs: replacing them with `setFiberContext()` or `setFiberScheduler()` hides the
request and the user from handlers, or fails every handler that waits on I/O.

```php
new McpServer('shop', '1.0.0', configure: static function (\Mcp\Server\Builder $builder): void {
    $builder->addTool([Catalog::class, 'price'], name: 'product_price')->setInstructions('...');
});
```

## Not included

- An OAuth 2.1 authorization server for remote MCP clients: authenticate with Nimbus tokens.
- An MCP client or an LLM SDK.

## Evaluated packages

Checked on 2026-12-27 (Packagist, GitHub, `composer audit`: no advisories).

| Package | License | Why | Notes |
| --- | --- | --- | --- |
| `mcp/sdk` ^0.10 | Apache-2.0 | The official MCP SDK (PHP Foundation with the Symfony team): protocol, discovery, transports, sessions | 0.10.0 on 2026-11-10, monthly releases since July 2026, ~2.8M downloads/month. `^0.10` excludes GHSA-7m52-jw36-44r3 (SSE client, fixed in 0.7.1) and GHSA-f4rf-6ghj-mhr6 (OAuth middleware, fixed in 0.9.0). |
| `symfony/finder` ^7.4 \|\| ^8.0 | MIT | Required by the SDK's attribute discovery | Symfony component. |
| `php-http/discovery` ^1.20 | MIT | Already required by the SDK; this package registers PAM's PSR-17 factory with it, because the SDK builds its handshake middleware through discovery | It is also a Composer plugin, which this package does not need: leave it denied in `allow-plugins`. |
| `opis/json-schema` ^2.6, `symfony/uid` ^7.4 \|\| ^8.0 | Apache-2.0, MIT | Already required by the SDK; listed only to raise the floors | The SDK allows opis/json-schema 2.4 and symfony/uid 5.4, which emit deprecations on PHP 8.4 and 8.5 (implicit nullable parameters, `SplObjectStorage::contains()`); the lowest-dependency CI run fails on them. |
| `psr/container` ^2.0, `psr/simple-cache` ^3.0 | MIT | Interfaces of the container and cache adapters | PHP-FIG. |
| `pushinbr/pam-http-psr` ^1.0.2 | Apache-2.0 | PAM's own PSR-7/PSR-17 implementation for the request and response conversion | Same monorepo. 1.0.0 prints an empty-path URI with a trailing slash, so the SDK's same-origin check rejects every browser request; 1.0.2 also rejects CR/LF/NUL in the header values the bridge copies. |

Transitive dependencies of the SDK, all maintained with 2026 releases (except the stable PSR
interfaces) and MIT or Apache-2.0: `opis/json-schema`, `opis/string`, `opis/uri`,
`phpdocumentor/reflection-docblock`, `phpdocumentor/type-resolver`,
`phpdocumentor/reflection-common`, `phpstan/phpdoc-parser`, `symfony/uid`,
`symfony/deprecation-contracts`, `webmozart/assert`, `doctrine/deprecations`, and the PSR
clock, event-dispatcher, http-client, http-factory, http-message, http-server-handler,
http-server-middleware and log interfaces.

## Development

The package is developed in the [push-in/pam](https://github.com/push-in/pam) monorepo
(`packages/nimbus-mcp`); `push-in/nimbus-mcp` is a read-only split. Its tests share the runtime
stubs and fixtures of `packages/nimbus/tests`:

```bash
scripts/nimbus-package-test.sh nimbus-mcp
```

The suite drives the endpoint in process with the SDK's own client. To check it on the PAM
runtime over real HTTP, run `PAM_BINARY=/path/to/pam tests/e2e/run.sh` from
`packages/nimbus-mcp`.

## Documentation

- [MCP server guide](https://github.com/push-in/pam/blob/main/docs/nimbus/mcp.md) (Portuguese)
- [PHP SDK documentation](https://php.sdk.modelcontextprotocol.io/)

## License

Apache-2.0. See [LICENSE](LICENSE).
