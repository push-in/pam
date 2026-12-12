- `pam init` writes an `AGENTS.md` ([agents.md](https://agents.md/)) and a one-line `CLAUDE.md`
  that imports it in every new project (each app of a product workspace has its own), so a code
  agent learns how the project runs before it writes code: the `pam` commands of the template
  (`pam dev`, `pam test`, `pam format`, `pam lint`, the generators, `pam artisan` on Laravel,
  `pam desktop`/`pam mobile`), where routes, screens, tests and migrations live, and the runtime
  rules (worker-lifetime state, PHP through the `pam` CLI and never a bare `php`). The Laravel
  skeleton ships its own `AGENTS.md` and `CLAUDE.md` (Laravel Boost's setup, which installs PHP and
  runs `php` and `composer`); they stay, after the PAM guide and a line that maps those commands to
  `pam`. `c/cli/tests/agent-guides-test.php` fails when one of these guides cites a command that
  `pam help` does not know or a script the project does not have, and it runs every
  `pam make:* <name>` example of the guides in a copy of the project.
