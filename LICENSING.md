# PAM licensing

PAM is free and open-source software licensed under the Apache License 2.0
(`Apache-2.0`). The complete and controlling terms are in [`LICENSE`](LICENSE).
This summary is explanatory and does not replace the license.

## What you may do

The Apache License 2.0 permits you to:

- use PAM for personal, internal, academic, or commercial purposes;
- build, operate, market, and sell proprietary or open applications with PAM;
- copy, modify, and distribute PAM in source or binary form;
- create and distribute forks, competing runtimes, plugins, integrations, and
  developer tools; and
- offer paid hosting, consulting, support, training, or other services.

There is no revenue, company-size, application-seat, or field-of-use limit.

## Conditions

Redistributions must include the Apache License 2.0, retain applicable legal
and attribution notices, and identify modified files as required by the
license. If a distribution includes a `NOTICE` file, its applicable notices
must also be preserved.

The license includes an express patent grant from contributors. It does not
grant rights to Pushin or PAM trademarks beyond reasonable use to describe the
origin of the software.

## Existing releases and third-party software

Copies previously received under another license retain the rights granted by
that license. This repository is licensed under Apache-2.0 from this change
forward. Third-party dependencies and bundled notices remain governed by their
own licenses.

Every release archive bundles third-party software (PHP, OpenSSL, ICU, libcurl,
libxml2 and the other libraries PHP and its extensions use). Each archive lists
what it contains, with the version, the SPDX license expression and the full
license text, in `THIRD-PARTY-NOTICES` at its root and in
`share/pam/THIRD-PARTY-NOTICES`; `pam --version --verbose` prints the path of
the installed copy. The build writes that file from `c/tools/third-party.tsv`
(`scripts/third-party-notices.sh`) and fails when it uses a component the list
does not cover.

PHP's section includes its `README.REDIST.BINS`, and each library PHP's source
bundles under its own license (`c/tools/php-bundled.tsv`: the Zend Engine,
TSRM, timelib, Lexbor, uriparser, libmagic, IR, libavifinfo, Boost.Context's
assembly, libbcmath and libmbfl) is a component of its own, with its license
text. A PHP update that bundles a new library under another license file stops
the build until the list covers it.

The build also refuses GPL and AGPL components, so that the archive as a whole
can be used under Apache-2.0 terms, and LGPL components linked into the static
Linux engine unless `c/tools/third-party-static-lgpl.tsv` names each one with
its reason: only libbcmath and libmbfl, which are part of PHP's own source and
which every PHP build links into libphp. LGPL libraries shipped as separate
shared libraries in `lib/` can be replaced by the user, as the LGPL asks. The license check is an allow list: every SPDX term must be one
of the ids `scripts/third-party-notices.sh` lists as reviewed, so an unknown or
misspelled license stops the build. A package whose copyright file mixes
licenses no single SPDX expression describes is marked `NOASSERTION` and needs a
line in `c/tools/third-party-noassertion.tsv` saying what its copyright file
was found to contain.

The Linux archives up to and including 2.2.33 contained three GPL libraries,
unmodified as Ubuntu 22.04 built them: libimagequant 2.17.0 (GPL-3.0-or-later),
JBIG-KIT 2.1 (GPL-2.0-or-later) and x265 3.5 (GPL-2.0-or-later). Those copies
remain under their own licenses; their source packages, versions and the
releases that carried them are listed in
[`c/tools/third-party-earlier-releases.txt`](c/tools/third-party-earlier-releases.txt),
which every later Linux archive appends to its `THIRD-PARTY-NOTICES`.

The static engine of the linux-x86_64 archives from 2.2.29 until libcurl and
OpenLDAP were built from source linked eight LGPL libraries through
Ubuntu's libcurl and libldap archives: GnuTLS, Nettle, GMP, libtasn1, libssh,
librtmp, libidn2 and libunistring. The same file lists their source packages
and how to relink such an engine with modified versions of them.

This document is not legal advice.
