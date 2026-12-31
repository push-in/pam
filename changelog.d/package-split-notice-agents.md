- **Fixed:** the Composer package release no longer stops at the split check
  for `pushinbr/nimbus-skeleton` and `pushinbr/nimbus-admin`. The list of files
  a package split may contain now accepts `NOTICE` (the Apache-2.0 notice that
  ships with `nimbus-admin`) and `AGENTS.md`/`CLAUDE.md` (the agent guides that
  `pam init --template api` copies from the skeleton). Since v2.2.42 the publish
  step of both packages was skipped, so Packagist stayed on
  `nimbus-skeleton` v0.5.2.
