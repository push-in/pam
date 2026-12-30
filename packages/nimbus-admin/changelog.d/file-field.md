### Added

- `AdminField::file($name, $disk)` and `AdminField::image($name, $disk)` (push-in/pam-team#1444):
  uploads kept on a `Nimbus\Storage` disk (the default disk when `$disk` is null), with
  `accept(list<string>)`, `maxBytes(int)` (10 MiB by default) and `directory(string)`. The
  column holds the path on the disk. The server names the file (random, with the extension of
  the type read from the content by `UploadedFile`); the client's name and `Content-Type`
  never decide the path or the type. `image` takes PNG, JPEG, WebP and GIF unless `accept()`
  says otherwise (no SVG). A file over the limit, of a type the field does not take, or cut
  short by `upload_max_filesize` is a 422 on the field. Saving without a file, or with the
  path the record already has, keeps it; `null` clears it (a validation error when the field
  is `required()`); any other path from the client is ignored. A replaced or cleared file is
  deleted after the record is saved, and the new file is deleted when the save fails. `GET
  /meta` describes the fields with `file: {accept, maxBytes}` (`null` on other fields), items
  of a resource with file fields carry `files: {field: {url, name}}` with a temporary URL of
  the disk (15 minutes; the public URL on a disk without temporary URLs), and the Vue app
  shows a file input with a preview, a thumbnail or link in the list, and sends the form as
  `multipart/form-data` when a file is chosen. An edit with a file goes to the new
  `POST /api/resources/{resource}/{id}/update` (saved like `PUT`), so PAM streams the upload
  and a file over the limit is a 422 on the field when editing too, not the runtime 413 a
  buffered `PUT` body over the listener limit gets. A file field on a panel without
  `StorageServiceProvider`, or on `pushinbr/nimbus` before 0.8.22, fails `GET /meta` with a
  `LogicException`.
- `AdminPanel::allowImagesFrom(...$origins)`: origins the panel's CSP lets images load from,
  for thumbnails on a disk in another domain (an S3 bucket).

### Changed

- The panel's CSP allows `blob:` images (`img-src 'self' data: blob:`), for the preview of a
  picked image before it is uploaded.
