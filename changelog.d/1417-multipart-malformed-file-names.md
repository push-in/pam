- **Fixed:** a multipart file field whose name PHP refuses to repair
  (brackets that do not balance, or anything but `[` after a `]`, as in
  `a[b]c[d]`, `a[b`, `a[[b]]` or `a[b][`) reached `$_FILES` and the PSR
  uploaded files under a rewritten name. Like PHP, the upload and every later
  file part of the body are now skipped, and the transport no longer stores
  them; text fields are unchanged. A file field whose name starts with `[`
  (`[a]`) is no longer registered, and, like a field nested deeper than
  `max_input_nesting_level`, it still counts against `max_file_uploads`.
