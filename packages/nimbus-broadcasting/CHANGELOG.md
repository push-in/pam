# Changelog

All notable changes to `pushinbr/nimbus-broadcasting` are documented here. The package follows the
minor version of `pushinbr/nimbus` it is built for (see
[VERSIONING.md](https://github.com/push-in/pam/blob/main/packages/nimbus/docs/VERSIONING.md)).

## Unreleased

## 0.8.0 - 2026-12-02

First release as a separate package. The code shipped inside `pushinbr/nimbus`
up to 0.7.0; namespaces and class names are unchanged.

### Moved

- `Nimbus\Broadcasting`, `Nimbus\Testing\Broadcast` and `TestCase::fakeBroadcasts()` (now the `FakesBroadcasts` trait) from `pushinbr/nimbus`.
