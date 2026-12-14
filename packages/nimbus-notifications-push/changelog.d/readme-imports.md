### Fixed

- The README's "Start here" imports what it uses (`NotificationSender`, `PushChannel` and `FcmProvider`). Copied as it was, it
  stopped every worker at boot with `Class "…" not found`.
