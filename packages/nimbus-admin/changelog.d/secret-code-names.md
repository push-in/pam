### Security

- Fields named as PINs, one-time codes and wallet keys (`passcode`, `pin_hash`, `otp_code`,
  `verification_code`, `seed_phrase`…) are hidden by default, by the wider
  `EntityFields::isSecretName()` of nimbus (push-in/pam-team#1180), and a number column named
  as a code (`otp_code`, `pin`, `verification_code`; `EntityFields::isSecretCodeName()`) is
  hidden too, keeping its number widget. Counters such as `otp_attempts` stay shown. Needs
  nimbus 0.8.22: raise the `pushinbr/nimbus` constraint in the release.
