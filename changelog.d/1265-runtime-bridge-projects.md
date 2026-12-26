- **Fixed:** a Leaf, CodeIgniter or Symfony project that requires
  `pushinbr/pam-leaf`, `pushinbr/pam-codeigniter` or
  `pushinbr/pam-symfony-runtime` was not a PAM project until it had a
  `pam.json` with a valid `type`, so `pam leaf:start` failed with `PAM-E001`
  and `pam doctor --fix` refused to write the `pam.json`. Such a project is now
  a raw runtime project (`type` 5): its bridge's commands run and
  `pam doctor --fix` creates the `pam.json`.
