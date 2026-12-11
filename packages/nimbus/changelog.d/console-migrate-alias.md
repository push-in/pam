### Fixed

- `bin/nimbus list` shows `migrate:status` and `migrate:rollback` again with symfony/console
  8.2, which collapses the commands below a registered command's name into that command's line.
  The migrate command is now named `migrate:run`, with `migrate` as its alias: `bin/nimbus
  migrate [--force]`, `Kernel::call('migrate')` and scheduled `migrate` tasks work as before.

### Added

- `Nimbus\Console\Command` accepts Laravel's `protected $aliases = ['name', ...]`: other names
  the command answers to, listed next to its name.
