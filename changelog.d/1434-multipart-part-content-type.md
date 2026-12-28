- **Fixed:** the `type` of an uploaded file in `$_FILES` and the PSR-7
  `getClientMediaType()` keep the part's `Content-Type` up to the first `;`,
  as PHP does: `text/plain; charset=utf-8` is `text/plain`. Only the leading
  spaces of the value are dropped.
