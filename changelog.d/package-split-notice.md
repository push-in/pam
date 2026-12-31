- **Fixed:** the package release check accepts a `NOTICE` file and the
  `AGENTS.md`/`CLAUDE.md` pair at the root of a package split. It refused
  them as unexpected files, so `pushinbr/nimbus-admin` (which ships the MIT
  notice of the code it adapts from soybean-admin) and `pushinbr/nimbus-skeleton`
  (which ships `AGENTS.md` for coding assistants since 0.5.3) could not be
  published.
