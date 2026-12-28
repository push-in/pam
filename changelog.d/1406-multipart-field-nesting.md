- **Security:** a multipart file field whose name nests deeper than
  `max_input_nesting_level` is dropped from `$_FILES` and the PSR-7 uploaded
  files, together with what its base name held, as PHP does; building them no
  longer costs memory and time that grow with the square of the nesting. A
  buffered multipart body (PUT, PATCH, HTTP/2) now also skips files beyond
  `max_file_uploads` and stops after `max_multipart_body_parts` parts, like a
  streamed POST.
