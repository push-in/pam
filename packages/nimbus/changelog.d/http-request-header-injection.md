### Security

- `HttpRequest` refuses a method that is not an RFC 9110 token, a URL with a control character, a
  header name that is not a token and a header value with CR, LF or NUL
  (`InvalidArgumentException`). `CurlHttpClient` writes headers as given, so a line break in a value
  (a webhook event or a header built from outside data) added a header, or a body, the caller never
  set; `PamHttpClient` already refused CR and LF but sent NUL.

### Fixed

- `Notification::type()` of an anonymous class stops at the NUL of its name: it no longer carries
  the path of the file that declares it into the database channel or the webhook `Nimbus-Event`.
