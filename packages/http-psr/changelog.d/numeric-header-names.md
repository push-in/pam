- `new Request()`, `new ServerRequest()` and `new Response()` accept a header array with a numeric
  name such as `123`, a valid token that PHP stores as an int key, including the array
  `getHeaders()` returns. They threw a `TypeError` instead.
