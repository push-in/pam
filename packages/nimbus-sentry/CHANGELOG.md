# Changelog

All notable changes to `pushinbr/nimbus-sentry` are documented here. The package follows the
minor version of `pushinbr/nimbus` it is built for (see
[VERSIONING.md](https://github.com/push-in/pam/blob/main/packages/nimbus/docs/VERSIONING.md)).

## 0.8.3 - 2026-12-23

### Security

- Events no longer carry the arguments of the stack frames (CWE-532). PAM's runtime keeps
  them in exception traces (`zend.exception_ignore_args` is off), and the SDK sends them as
  frame variables whatever `send_default_pii` says, so a token, a password or an outgoing
  `Authorization` header passed to a function on the stack of a reported error reached
  Sentry. Every event now goes out without them. An application that sets the SDK's
  `data_collection` option itself (sentry/sentry 4.40 and later) keeps its choice.

## 0.8.2 - 2026-12-16

### Fixed

- The README's "Start here" imports what it uses (`SentryReporter`). Copied as it was, it
  stopped every worker at boot with `Class "…" not found`.

## 0.8.1 - 2026-12-10

### Security

- One Sentry scope per request, also for requests in flight at the same time in a worker. The scope used to be
  restored only when the worker had no request in flight, so while a request waited on I/O (an `Http::` call
  suspends its Fiber), a request that failed next to it was reported with its user, tags and breadcrumbs: one
  user's data in another user's error. `SentryReporter` now installs a hub (`RequestScopedHub`, internal) that
  gives each request a copy of the worker's scope, found by the request's Fiber and inherited by the Fibers it
  starts with `Pam\Async\async()`, and drops it when the request finishes. Two reporters on one app share the
  request's hub (the second one used to report after the first had reset the scope).
- Scope written during a request by code outside the request's Fiber (a `new \Fiber` of its own, a Revolt or Amp
  event loop callback) goes to the worker's scope. It reaches no request: every request starts from the worker's
  scope as boot left it (taken when the first request starts), and the worker's scope goes back to that state
  whenever no request is in flight, as in 0.8.0.
- `sentry/sentry` outside 4.x is declared as a conflict: the hub implements the 4.x `HubInterface`.

## 0.8.0 - 2026-12-02

First release as a separate package. The code shipped inside `pushinbr/nimbus`
up to 0.7.0; namespaces and class names are unchanged.

### Moved

- `Nimbus\Sentry` from `pushinbr/nimbus`.
