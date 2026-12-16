- **Fixed:** the test that `pam init --template native` and `--template native-ui`
  generate mounts the first screen (`tests/HelloTest.php`, the same pattern as
  the `product` template). It used to check only that `pam-native.json` and
  `index.php` exist, so a screen with an unknown component tag, a missing event
  handler or a `p-model` without its state passed `pam lint`, `pam test` and
  `pam mobile prepare`, and failed only on the device or in `pam dev`. Now
  `pam test` fails with the error and the line of `src/Hello.pam`. Existing
  projects can copy the file from a new `pam init`.
