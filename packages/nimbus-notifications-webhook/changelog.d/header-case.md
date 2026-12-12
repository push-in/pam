### Fixed

- An application header (`WebhookMessage::header()`) that names one of the channel's headers in
  another case no longer goes out next to it: `content-type` or `nimbus-signature` reached the
  receiver twice (a receiver that joins repeated fields then refused the true signature), and
  `Content-Length` replaced curl's, so the receiver read part of the body. Header names are compared
  without case (RFC 9110); the channel's headers and the transport's (`Content-Length`, `Host`,
  `Transfer-Encoding`, `Connection`) win, and setting a header again in another case replaces it.
