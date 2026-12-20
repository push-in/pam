### Security

- `Crypt::keyFromEnvironment()` and `Crypt::previousKeysFromEnvironment()` refuse a key shorter
  than 32 bytes (CWE-326). They only checked the `base64:` prefix, so `APP_KEY=base64:` gave an
  empty key and `base64:eA==` a one-byte key to every caller that did not check the length
  itself; the PAM socket broadcaster signed channel subscriptions with it (see
  `pushinbr/nimbus-broadcasting`). `Crypt`, `UrlSigner` and the cookie codec already refused such
  keys. The error says how long the key is and how to generate one
  (`echo "base64:$(head -c 32 /dev/urandom | base64)"`, or `Crypt::generateKey()`), never the key itself.

  **For applications:** `pam init` and `pam deploy:remote --init` write 32-byte keys, so nothing
  changes for them. An application whose `APP_KEY` or `APP_PREVIOUS_KEYS` holds a shorter key
  now gets that error where it used to get a weak key: generate a new key and keep the old
  one only if something encrypted or signed with it must still be read.
