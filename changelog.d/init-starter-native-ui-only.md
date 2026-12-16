- **Fixed:** `pam init --starter` only applies to the templates that build a starter screen,
  `native-ui` and `product`. With any other template, `--starter` now fails with `PAM-E005`
  (`--starter applies to --template native-ui or product`). Before, it was dropped without a
  word, so `pam init app --template native --starter chat` exited 0 with the core Hello screen. An
  interactive `pam init --template native` no longer asks for a starter it does not build, and a
  `native` project's `pam.json` no longer records `native.starter`. The `pam.json` schema makes
  `native.starter` optional. `pam help init` shows `--template api` in its first example.
