- `Pam\Async\FiberContextBag`, `Pam\WS\OutboundMessageKind`, `Pam\WS\OutboundTarget`,
  `Pam\Observability\SpanStatus`, `Pam\Laravel\RequestFactory`, `Pam\Laravel\ResponseFactory`
  and `Pam\Laravel\Sandbox` are marked `@internal`: they are plumbing of the runtime and of
  `Pam\Laravel\Application`, not API to build on. Nothing changes in how they behave.
