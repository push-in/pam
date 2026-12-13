- A header with a numeric name, such as `123` (a valid HTTP token), no longer turns the response
  into a 500. PHP stores such a name as an int array key, and the runtime passed it to
  `strtolower()` under strict types: a PSR-15 response with `withHeader('123', …)` failed with a
  `TypeError`, as did a Laravel response with that header. `Pam\Http\Client` sends such a header
  instead of rejecting it with "HTTP header names must be strings.".
