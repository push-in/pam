### Security

- `WebhookMessage::event()` refuses an event with CR, LF or NUL (`InvalidArgumentException`): the
  event goes out in the `Nimbus-Event` header, and with `CurlHttpClient` a line break in it added a
  header the signature does not cover. A queued payload whose event or header the request refuses
  is now a permanent delivery failure (dead letter) on every transport, instead of a header
  injection on curl and an uncaught exception on the PAM client.
