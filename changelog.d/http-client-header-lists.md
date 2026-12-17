- `Pam\Http\Client` refuses a header array with an int key before it connects: a list of curl-style
  lines (`['Authorization: Bearer t']`), a line appended with `$headers[] = '…'`, or a numeric name
  such as `['123' => 'x']`. The error is now "HTTP headers must be keyed by name, not a list of
  'Name: value' lines; numeric header names are not supported." instead of "HTTP header names must
  be strings.", raised after the connection was opened. A line sent as a header value could not be
  recognised by the cross-host redirect check, so numeric names stay unsupported in the client.
