# Changelog fragments

One file per user-visible change, named after its issue or topic
(`changelog.d/request-target-forms.md`). The content is the CHANGELOG entry as a
Markdown list item:

```markdown
- **Security:** an HTTP/1.1 request target that is not origin-form, absolute-form
  or `OPTIONS *` is answered with 400.
```

Packages keep their own `packages/<package>/changelog.d/`, with the Keep a
Changelog heading their CHANGELOG uses (`### Security`, `### Added`,
`### Changed`, `### Deprecated`, `### Removed`, `### Fixed`) above the entry.

The version pull request runs `scripts/changelog-release.py <version>` (add
`--dir packages/<package>` for a package): it renames `## Unreleased` in the
CHANGELOG to the release, appends the fragments' entries and deletes them. CI
validates the fragments (`--check`) and refuses a pull request that writes a
new entry straight into `## Unreleased` (`--no-new-entries`).
