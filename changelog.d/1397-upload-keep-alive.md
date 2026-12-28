- **Fixed:** after a `multipart/form-data` request, the next request on the same
  keep-alive connection was not answered when its head was shorter than the
  upload's: the parser resumed the head search where the upload's head ended,
  so the connection sat silent until the 10 s header read timeout closed it.
  Browsers reuse the connection, so the first request after every form upload
  (a list refresh, the next page) waited 10 s before the browser retried it.
  The upload path now resets the read state like any other request.
