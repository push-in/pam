- **Fixed:** `$_FILES` and the PSR uploaded files now use the base name PHP
  registers for a multipart file field, as `$_POST` already did: leading
  spaces are dropped and `.` and spaces become `_`, so `name="user.avatar"`
  is `$_FILES['user_avatar']`. A file input left empty (`filename=""`) has an
  empty `type`, as does an upload that failed (other than a partial one). In
  a `PUT`, `PATCH` or HTTP/2 body, an empty input is registered with
  `UPLOAD_ERR_NO_FILE` instead of as an empty upload, and a file part without
  `Content-Type` has an empty `type` instead of `application/octet-stream`.
