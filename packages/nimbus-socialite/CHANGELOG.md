# Changelog

All notable changes to `pushinbr/nimbus-socialite` are documented here. The package follows the
minor version of `pushinbr/nimbus` it is built for (see
[VERSIONING.md](https://github.com/push-in/pam/blob/main/packages/nimbus/docs/VERSIONING.md)).

## Unreleased

## 0.8.1 - 2026-12-10

### Documentation

- The README and `docs/nimbus/autenticacao.md` warn against finding the user by the provider's
  e-mail address alone (account takeover through an unverified or tenant-set address) and show a
  reference `SocialUserResolver`: identities by `(provider, id)`, e-mail linking only when the
  provider verified the address, is trusted for its domain and the account verified it too.
  The resolver is tested in `tests/Fixtures/ReferenceSocialUsers.php`.
- `DatabaseOAuthStateStore::prune()` should run daily.

## 0.8.0 - 2026-12-02

First release as a separate package. The code shipped inside `pushinbr/nimbus`
up to 0.7.0; namespaces and class names are unchanged.

### Moved

- `Nimbus\Auth\OAuth` and `Nimbus\Redis\RedisOAuthStateStore` from `pushinbr/nimbus`.
