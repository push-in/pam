### Security

- `Crypt::keyFromEnvironment()` refuses an `APP_KEY` that decodes to fewer than 32 bytes, and
  `Crypt::previousKeysFromEnvironment()` a previous key that does (CWE-326). `APP_KEY=base64:`
  decoded to an empty key and `base64:eA==` to 1 byte; encryption, URL signing and the cookie
  codec already refused them on their own, but the PAM socket broadcaster signed private and
  presence joins with them. The errors now say how to get a key (`Crypt::generateKey()`;
  `pam init` and `pam deploy:remote --init` write one to `.env`).

### Changed

- An application whose `APP_KEY` (or an `APP_PREVIOUS_KEYS` entry) is shorter than 32 bytes
  now fails where it reads the key, with a message that says how to generate one. An
  application that uses sessions or cookies already failed at boot; one that only reads
  `APP_KEY` through broadcasting (an API with bearer tokens) used to start.
