- **Fixed:** `pam init --template web` turns Composer package discovery on (`new App()`), as the `api`
  template and the Nimbus skeleton do (push-in/pam-team#814). With it off, the providers that
  nimbus-permission, nimbus-2fa, nimbus-audit and nimbus-broadcasting declare in
  `extra.pam.providers` never registered, and their README "Start here" failed with
  `Unable to resolve parameter $database`.
