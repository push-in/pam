### Security

- The application sends `Content-Security-Policy: SecurityHeadersMiddleware::DEFAULT_CSP` (scripts,
  styles and form targets from its own origin, no framing, no plugins). It sent none: the policy is
  off by default in `SecurityHeadersMiddleware`, and the skeleton did not turn it on.
