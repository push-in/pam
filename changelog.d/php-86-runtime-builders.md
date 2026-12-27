- **Runtime builders:** the Android and iOS PHP runtime builders and the macOS embed SDK build accept
  PHP 8.6 sources. PHP 8.6 refuses Libtool's old `--with-pic` and, with `--enable-embed`,
  `--disable-cli`; 8.4 and 8.5 builds keep the same switches and output. PHP 8.5 stays the only
  shipped series.
