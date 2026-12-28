### Added

- First release (push-in/pam-team#1381). `McpServer` serves a Model Context Protocol server on
  the official `mcp/sdk` (^0.10): `mount()` adds the Streamable HTTP endpoint (GET, POST, DELETE)
  behind the container's `Authenticator` (401 before the SDK without a principal; CORS preflight
  without a token), and `mcp:stdio` (`pam bin/nimbus mcp:stdio`) serves the same tools over stdio.
- Tools, resources and prompts are discovered from SDK attributes (`#[McpTool]`, ...) and built
  by the Nimbus container. The SDK server is built once per worker; discovery results and MCP
  sessions live in the Nimbus cache (`nimbus-mcp:` prefix), shared by every worker with
  `RedisCacheStore`.
- A session only serves the principal that opened it, and the request scope (`Request`,
  `Principal`, `AuthContext`) reaches the fiber the SDK runs each handler in. The SDK's fiber
  scheduler is set, so a handler can wait on PAM's asynchronous I/O (Redis, database, HTTP
  client) there, and discovery is loaded when the server is built.
- With several workers and sessions in a `MemoryStore`, each worker logs a warning when it builds the server.
- `allowedHosts` and `allowedOrigins` configure the SDK's DNS rebinding and CORS protection
  (default: localhost only). A `Host` header that is not one host name or address gets `400`,
  and the SDK sees the request's own scheme.
