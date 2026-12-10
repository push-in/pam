- `Pam\Http\Response::json()` keeps the status set before it: `->status(201)->json($data)` now
  answers 201, as `->status(201)->send($body)` already did. `json()` reset the status to 200
  unless it got one, so an error or creation answered with `status()` first went out as 200 with
  the error in the body. The second argument is now `?int $statusCode = null` and still wins when
  given (`->json($data, 201)`); `->json($data)` alone still answers 200. Code that called
  `status()` and then relied on `json()` resetting it to 200 must pass `200` explicitly.
