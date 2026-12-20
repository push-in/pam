### Fixed

- An application that registers a service provider package discovery already registered gets one
  provider, configured as it asked (push-in/pam-team#814): the explicit provider's `register()`
  runs after the discovered one, so its bindings win, and only it boots, in its position (the
  effect of Laravel's `dont-discover`). Before, both booted, and an observer or gate hook
  installed in `boot()` ran twice. `App::commands()` lists a command class once.
- A container resolution error names the class it was building
  (`Unable to resolve parameter $database for Nimbus\Permission\Permissions::__construct(): bind …
  or register and boot the service provider that binds it.`), not only `__construct()`.
