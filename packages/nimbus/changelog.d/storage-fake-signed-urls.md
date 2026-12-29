### Fixed

- A disk faked with `Nimbus\Testing\Storage::fake()` in an application that serves the storage
  routes signs download and upload URLs as the real local disk does, and those URLs reach the
  fake (push-in/pam-team#1478). `temporaryUrl()` on it threw
  `League\Flysystem\UnableToGenerateTemporaryUrl` ("No generator was configured"), so a handler
  that answers with a download link worked under `pam start` and answered 500 in its test.
  Without the storage routes, both methods still throw as before.
- `Nimbus\Testing\TestResponse::body()` returns what the client receives for a streamed
  response too, its chunks joined; it was an empty string, so `assertSee()` and `json()` never
  matched a streamed body (a storage download, `Response::stream()`).

### Added

- `StorageManager::registerLocal(string $name, string $root)` registers a local disk at run
  time, replacing a disk of that name, with the signed URLs of the storage routes like a
  configured local disk.
