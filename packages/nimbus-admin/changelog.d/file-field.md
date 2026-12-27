### Added

- `AdminField::file($field, $disk)` (push-in/pam-team#1388): a file on a Nimbus storage disk with
  its path in the column, with `image()` (PNG, JPEG, GIF, WebP and AVIF, never SVG; a thumbnail
  in the list), `accept(...$types)`, `maxSize($bytes)` (10 MB by default) and `keepOnDelete()`.
  The form sends multipart/form-data (create `POST /resources/{resource}`, edit the new
  `POST /resources/{resource}/{id}`). The type is read from the content
  (`Nimbus\Http\UploadedFile::mediaType()`), so a PNG-named HTML file is a 422, and so is a file
  over the limit. The file is stored under `{resource}/{field}/` with a generated name; the
  client's name never reaches the path. Replacing it deletes the old file once the record is
  saved, a failed save deletes the new one, deleting the record (single or bulk) deletes its file,
  and a nullable field can be cleared (`{field}__remove=1`). The list and the record link to the
  disk's public URL, or to a 10-minute signed URL on a disk without one. `GET /meta` describes the
  field with `file: {image, accept, maxSize}` (null for the other fields). Needs
  `pushinbr/nimbus` 0.8.22 or later and `league/flysystem`.
