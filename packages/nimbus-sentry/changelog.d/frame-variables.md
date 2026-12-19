### Security

- Events no longer carry the arguments of the stack frames (CWE-532). PAM's runtime keeps
  them in exception traces (`zend.exception_ignore_args` is off), and the SDK sends them as
  frame variables whatever `send_default_pii` says, so a token, a password or an outgoing
  `Authorization` header passed to a function on the stack of a reported error reached
  Sentry. Every event now goes out without them. An application that sets the SDK's
  `data_collection` option itself (sentry/sentry 4.40 and later) keeps its choice.
