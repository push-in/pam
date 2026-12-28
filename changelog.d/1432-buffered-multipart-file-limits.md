- **Fixed:** a multipart body sent by `PUT`, `PATCH` or HTTP/2 now applies
  `upload_max_filesize` (`UPLOAD_ERR_INI_SIZE`) and the `MAX_FILE_SIZE` field
  (`UPLOAD_ERR_FORM_SIZE`), as a `POST` already did: a file over the limit is
  not written and has no `tmp_name`, `type` or size. `MAX_FILE_SIZE` is read
  the way PHP reads it in every method: its name in any case, and its leading
  digits (`"2x"` is 2; a negative value refuses any file with data).
