- **Fixed:** an HTTP handler's output buffers survive the async waits of the
  request. An `ob_start()` opened before `Pam\Async\delay()`, `Pam\Http\Client`
  or another Pam operation is still open afterwards, at the same level and with
  its callback. Before this fix, its contents were merged into the runtime's
  buffer and the next `ob_get_clean()` closed the runtime's buffer, so the
  client got an empty `200` and the body went to the worker log. While a
  request waits, its buffers leave the worker's output stack, so concurrent
  requests on the worker neither see nor close them.
- **Fixed:** output that an HTTP handler sends below its last buffer reaches
  the response body, as under PHP-FPM. This happens when Symfony's and Leaf's
  `Response::send()` end every buffer down to level 0 outside the `cli` SAPI.
  The worker used to print that output to its log and answer an empty `200`.
