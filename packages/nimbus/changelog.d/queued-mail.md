### Added

- Queued mail (push-in/pam-team#1387): `Mailer::queue()` and `Mailer::later($delay)`, also on
  `to()` (`PendingMail`), push a `Nimbus\Mail\SendQueuedMail` job instead of talking to the
  transport in the request; the job worker sends it with the container's `Mailer`. The whole
  message travels as JSON (headers of every type, Bcc included, text and HTML bodies with their
  charsets, attachments with name, type, disposition, Content-ID and transfer encoding), never
  `serialize()`, and is rebuilt into the same `Email`. A message that cannot be queued (no
  recipient, no body, a `setBody()` part, an `Email` subclass, over the 64 KiB job limit) fails
  in the caller. `later()` takes seconds, a `DateInterval` or a `DateTimeInterface`. The
  `Mailer` gets the dispatcher as a new optional constructor argument, through
  `fromEnvironment(jobs:)` or `withJobs()`. Register `SendQueuedMail` in the `JobCodec`.
- `MailFake` records queued mail with its delay instead of sending it: `queued()`,
  `assertQueued()`, `assertNotQueued()` and `assertNothingQueued()`, also on the `Mail` facade.
