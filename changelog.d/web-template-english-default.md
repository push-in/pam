- The `web` starter (`pam init --template web`) defaults to English:
  `APP_LOCALE=en` in `.env.example`, `en` when `APP_LOCALE` is unset and in
  `phpunit.xml`. A visitor with no `?lang=`, session choice or matching
  `Accept-Language` got the Portuguese screens. `APP_LOCALE=pt_BR` keeps
  Portuguese as the default.
