- **Fixed:** `pam make:model` maps the `created_at` and `updated_at` columns that
  `pam make:migration` creates (`createdAt` and `updatedAt`, set in the constructor), so a
  seeder that creates entities from a `pam make:factory` factory no longer fails with
  `NOT NULL constraint failed: <table>.created_at` (push-in/pam-team#1479).
- **Fixed:** the files that `pam make:job`, `pam make:model`, `pam make:repository`,
  `pam make:seeder` and `pam make:service` generate pass `pam lint` in a new app: empty
  bodies are written as `{}` and `new` without parentheses, as the app's Pint preset wants
  (push-in/pam-team#1479).
