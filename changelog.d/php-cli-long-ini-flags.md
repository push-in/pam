- **Fixed:** `pam` and `bin/php` accept the php-cli long forms of the engine
  flags: `--php-ini=<file>` and `--php-ini <file>` (as `-c`),
  `--no-php-ini` (as `-n`) and `--define=<name=value>` (as `-d`; the
  separate `--define <name=value>` already worked). Symfony Flex runs the
  `auto-scripts` with `--php-ini=<loaded php.ini>`, so
  `pam composer create-project symfony/skeleton` and `pam composer install`
  in a Flex app ended with `cache:clear` failing (exit code 66,
  `cannot open --php-ini=...`).
