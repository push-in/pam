### Fixed

- The tick of a PAM task worker (`pam start --task-workers`) no longer runs inside the request
  scope that `App::handle()` opens for every other request, so a job can open a container
  scope of its own: `ArcanoTenancy::run()` of nimbus-tenancy threw `LogicException: A Nimbus
  container scope is already active.` for every job there (push-in/pam-team#1097). A job now
  resolves `Request`, `Response` and other request-scoped entries under task workers as it
  already did in a standalone `Background::run()` worker: it cannot.
- Jobs end like requests: Arcano's identity map was never emptied between jobs, so a job got
  the entities the job before it loaded (in a standalone `Background::run()` worker, for its
  whole life). `ArcanoServiceProvider` now runs `ArcanoManager::releaseCurrentRequest()`, as
  `ArcanoLifecycleMiddleware` does after a request, after every job and every scheduler task:
  the identity map is emptied, a transaction the job left open is rolled back and the
  connection goes back to the pool.
