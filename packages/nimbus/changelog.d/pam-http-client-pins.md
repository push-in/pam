### Security

- `PamHttpClient` connects to a request's `resolve` addresses (the PAM client's `connectTo`, PAM
  2.2.42 and later), as `CurlHttpClient` does, instead of resolving the host again
  (push-in/pam-team#447). On an older runtime it hands such a request to its fallback client, or
  without one resolves the host as before. `PamHttpClient::pinsAddresses()` tells whether the
  runtime can pin.
