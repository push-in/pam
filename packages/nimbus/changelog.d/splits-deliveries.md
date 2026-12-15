### Added

- `SplitsDeliveries`: a notification channel whose payload holds independent deliveries splits
  it, and `Notifier::sendLater()` queues one `SendNotificationJob` per part, so a retry or a dead
  letter repeats only the part that failed (push-in/pam-team#777). `send()` still delivers the
  whole payload.
