- `pam make:migration` also takes a snake_case name, as Laravel's does and as `pam help make` shows
  (`pam make:migration create_users_table`); it refused every name that was not PascalCase. A
  snake_case name is the migration's file name as typed (`add_2fa_to_users`).
