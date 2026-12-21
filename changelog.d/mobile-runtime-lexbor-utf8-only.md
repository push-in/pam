- **Performance:** the Android, iOS and tvOS PHP runtime builders compile
  php-src's bundled lexbor with its Unicode encodings only
  (`LXB_ENCODING_UTF8_ONLY`, `runtime-builder/lexbor/`), so ~1 MB of tables
  for 36 legacy encodings (Big5, GB18030, Shift_JIS, windows-125x...) no
  longer reaches every app. The mobile runtimes have no `ext/dom`, and
  `ext/uri` parses and serializes URLs in UTF-8 only, so its behaviour does
  not change. The builders refuse the flag together with `ext/dom` and check
  `libphp.a` with `nm`. Apps get it with the next runtime revision; the
  macOS, desktop and server runtimes keep every encoding.
