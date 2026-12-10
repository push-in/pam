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

This document is not legal advice.
