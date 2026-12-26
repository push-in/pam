### Security

- Fields named as PINs, one-time codes and wallet keys (`passcode`, `pinHash`, `otpCode`,
  `verificationCode`, `resetCode`, `seedPhrase`, `privKey`…) are recorded as `***`, by the
  wider `EntityFields::isSecretName()` of nimbus (push-in/pam-team#1180). A field or JSON key
  named as a code (`otp`, `otpCode`, `smsCode`, `walletPin`, `verification_code`;
  `EntityFields::isSecretCodeName()`) masks a number as well: `otpCode = 481516` was recorded
  in clear, since a number under a secret name was kept. Counters such as `otpAttempts` are
  still recorded. Run `pam bin/nimbus audit:scrub` after upgrading to mask the entries already
  in the log. Needs nimbus 0.8.22: raise the `pushinbr/nimbus` constraint in the release.
