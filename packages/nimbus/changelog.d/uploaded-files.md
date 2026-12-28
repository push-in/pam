### Added

- Uploaded files (push-in/pam-team#1388): `FormData::file($request, 'avatar')` and
  `FormData::files($request)` return `Nimbus\Http\UploadedFile`s, read from the temporary files
  PAM's server streams a multipart body to (`$_FILES`) or from the file parts of a raw body (the
  test client, another server; up to 8 MiB, like the fields, and with PHP's
  `max_file_uploads`, `max_multipart_body_parts` and `max_input_nesting_level` limits). `photos[]` gives a list and
  `doc[front]` a map. `UploadedFile` has the client's name, media type and size, `isValid()` and
  `error`, `mediaType()` read from the content with `finfo` (a `.png` holding HTML is
  `text/html`), `contents()`, `stream()` and `store($disk, $directory)`, which writes under a
  random name with the extension of the detected type and returns the path; the client's name
  never reaches the path. `RequestData::file()` (dot notation) and `hasFile()` cover Laravel's
  `$request->file()`/`hasFile()`. `UploadedFile::fromContents()` builds one for tests.
