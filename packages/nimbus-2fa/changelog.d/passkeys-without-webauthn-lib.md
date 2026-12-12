### Fixed

- Without `web-auth/webauthn-lib` (only suggested), `new Passkeys(...)` and
  `Passkeys::forRestoreKeys(...)` throw the `LogicException` that says to run
  `composer require web-auth/webauthn-lib`, instead of
  `Error: Class "Webauthn\AuthenticatorSelectionCriteria" not found`: the default user
  verification and the restore-key argument named a class of the library, evaluated before
  the constructor could check for it.
