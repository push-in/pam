- The `THIRD-PARTY-NOTICES` of the PHP builds from source (the Android and iOS
  runtimes and the static desktop build) keeps only the blocks of PHP's
  `README.REDIST.BINS` for code the build compiled. The Android runtime no
  longer lists PHP's bundled PCRE2 10.44 (it links the separately listed
  PCRE2), libgd, libmagic, libmbfl, libbcmath or the mbstring Unicode tables,
  which it does not contain. A block the list in
  `c/tools/php-redist-blocks.tsv` does not name, and a distribution's PHP,
  keep the whole text.
