### Security

- `EntityFields::isSecretName()` recognizes the common names of PINs, one-time codes and
  wallet keys (push-in/pam-team#1180): `SECRET_NAME_PARTS` gains `passcode`, `pincode`,
  `pinhash`, `verificationcode`, `resetcode`, `onetimecode`, `twofactorcode`, `smscode`,
  `privkey`, `mnemonic`, `seedphrase`, `mfacode`, `authcode` (OAuth authorization codes),
  `backupcode` and `securitycode`; the new `SECRET_NAME_WORDS` matches `otp`, `totp`, `cvv` and
  `cvc` as whole words (`otpHash`, `sms_otp`, `totpCode`, `cardCvv`, but not `footprint`); and a name whose last word is `pin`
  (`walletPin`, not `pinColor`) matches too. `Session::flashInput()` leaves these fields out of
  the old input, which the session store keeps in clear text, and nimbus-audit and
  nimbus-admin, which share the rule, mask and hide them.
- New `EntityFields::isSecretCodeName()` and `CODE_NAMES`: whether the last words of a name
  spell a code that a number can hold (`otp`, `otpCode`, `smsCode`, `walletPin`,
  `email_verification_code`, `totpCode`, `backupCode`, `cardCvv`, `pinNumber`), so callers mask an integer there too. `otpAttempts` and
  `otpExpiresAt` are not code names.
