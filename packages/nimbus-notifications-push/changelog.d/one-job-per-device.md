### Fixed

- `sendLater()` queues one job per device: `PushChannel` implements Nimbus's new
  `SplitsDeliveries`, so the package needs the Nimbus release that adds it. With one job for
  all of a user's devices, a 503 or 429 from one device retried the job and pushed the
  notification again to the devices that already had it, and `onInvalidToken` ran again for
  the same token (push-in/pam-team#777). A device that keeps failing now reaches the dead
  letter alone. Jobs queued before the upgrade, with every device in one payload, are still
  delivered to all of them.
