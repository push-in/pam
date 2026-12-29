- **Fixed:** `pam make:model` maps the `created_at` and `updated_at` columns that
  `pam make:migration` creates (`createdAt` and `updatedAt`, set in the constructor), so a
  seeder that creates entities from a `pam make:factory` factory no longer fails with
  `NOT NULL constraint failed: <table>.created_at` (push-in/pam-team#1479).
