### Fixed

- The README's "Start here" publishes and runs the package migrations
  (`create_two_factor_tables`, `add_webauthn_credential_kind`); without them the first login
  failed with `no such table: two_factor_credentials`. Publishing both in the same second needs
  `pushinbr/nimbus` 0.8.16, which keeps them in publication order: the release raises the floor
  to `^0.8.16`.
