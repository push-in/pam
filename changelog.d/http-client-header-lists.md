- **Security:** `Pam\Http\Client` refuses a list of curl-style header lines
  (`['Authorization: Bearer t']`) with "HTTP headers must be keyed by name, not a list of
  'Name: value' lines." before it connects. Since numeric header names are accepted, such a list
  went out as `0: Authorization: Bearer t`, a header the cross-host redirect check did not
  recognise, so the credential followed a redirect to another host (CWE-200). A line appended to a
  keyed array (`$headers[] = '…'`) is refused the same way; a numeric name such as `['123' => 'x']`
  is still sent.
