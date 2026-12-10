- **Changed:** the Linux release archives no longer contain GPL code. The x86_64 engine linked
  libimagequant (GPL-3.0-or-later) through libgd, and the aarch64 `lib/` shipped
  `libimagequant.so.0`, `libtiff.so.5` and `libjbig.so.0` (jbigkit, GPL-2.0-or-later), inside an
  archive licensed as Apache-2.0. libgd is now built without libimagequant and without TIFF:
  `imagetruecolortopalette()` uses libgd's own quantizer, so palette images can pick slightly
  different colors than before, and nothing else changes for PHP code (ext/gd has no TIFF
  function, and `gd_info()` keeps the same keys). The x86_64 link also drops libtiff, jbigkit,
  libdeflate, libgomp, libgcrypt, libgpg-error and libkeyutils, which it listed but never used.
  The build now refuses a GPL or AGPL component, an LGPL one linked into the static engine
  unless `c/tools/third-party-static-lgpl.tsv` names it with its reason (PHP's own libbcmath
  and libmbfl are there), any SPDX term outside the reviewed allow list, and `NOASSERTION`
  unless `c/tools/third-party-noassertion.tsv` records what the package's copyright file says. `THIRD-PARTY-NOTICES`
  and `LICENSING.md` list the GPL components of the Linux archives up to 2.2.33 (libimagequant
  2.17.0, JBIG-KIT 2.1 and x265 3.5, as Ubuntu 22.04 built them), with their source packages.
