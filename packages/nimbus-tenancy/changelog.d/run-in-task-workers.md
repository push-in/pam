### Changed

- Requires `pushinbr/nimbus` 0.8.22, whose task-worker tick runs outside the request scope:
  `ArcanoTenancy::run()` works in queued jobs under `pam start --task-workers` too, where it
  threw `LogicException: A Nimbus container scope is already active.` for every job
  (push-in/pam-team#1097).
