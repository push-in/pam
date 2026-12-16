# Changelog

All notable changes to `pushinbr/nimbus-notifications-push` are documented here. The package follows the
minor version of `pushinbr/nimbus` it is built for (see
[VERSIONING.md](https://github.com/push-in/pam/blob/main/packages/nimbus/docs/VERSIONING.md)).

## 0.8.1 - 2026-12-16

### Fixed

- `sendLater()` queues one job per device: `PushChannel` implements Nimbus's new
  `SplitsDeliveries`, so the package needs the Nimbus release that adds it. With one job for
  all of a user's devices, a 503 or 429 from one device retried the job and pushed the
  notification again to the devices that already had it, and `onInvalidToken` ran again for
  the same token (push-in/pam-team#777). A device that keeps failing now reaches the dead
  letter alone. Jobs queued before the upgrade, with every device in one payload, are still
  delivered to all of them.
- The README's "Start here" imports what it uses (`NotificationSender`, `PushChannel` and `FcmProvider`). Copied as it was, it
  stopped every worker at boot with `Class "…" not found`.

## 0.8.0 - 2026-12-02

First release as a separate package. The code shipped inside `pushinbr/nimbus`
up to 0.7.0; namespaces and class names are unchanged.

### Moved

- `Nimbus\Notifications\Push` (and `Notification::toPush()`, now duck-typed by the channel) from `pushinbr/nimbus`.
