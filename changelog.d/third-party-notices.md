- Every release archive (Linux and macOS) ships `THIRD-PARTY-NOTICES`, at its root and in
  `share/pam/`: each bundled component (PHP, OpenSSL, PCRE2, ICU, libcurl, the GD image chain,
  the Ubuntu libraries linked into the static engine or shipped in `lib/`, the compiler's runtime
  and the vendored nghttp2/nghttp3/ngtcp2) with its version, SPDX license expression and license
  text. PHP's section carries its `README.REDIST.BINS`, and the libraries PHP's source bundles
  under a license of their own (the Zend Engine, TSRM, timelib, Lexbor, uriparser, libmagic, IR,
  libavifinfo, Boost.Context's assembly, libbcmath and libmbfl) have sections of their own. PHP's license asks for its notice in every redistribution, and OpenSSL's, PCRE2's and the
  BSD-licensed libraries' licenses ask for their text next to the binary; until now the archive
  had only PAM's own `LICENSE`. The build writes the file from `c/tools/third-party.tsv` and
  fails on anything it uses that the list does not cover, or when git cannot list the vendored
  code. A development archive of `scripts/package-runtime.sh` (on a bundle from a distribution's
  PHP, whose GPL code the gate refuses) may lack the file; the release build requires it.
  `pam --version --verbose` prints the license and where the installed notices are;
  `pam --version` is unchanged.
