## How PAM runs this code

PAM keeps PHP in memory: each worker boots the application once and then serves many requests from it.

- Statics, globals, singletons and closures captured at boot live as long as the worker and are shared by every request it serves. Keep request data (the current user, the request body, per-request caches) in local variables or request scope, never in a static or a global.
- Run PHP through the `pam` CLI. It carries its own PHP, extensions and Composer, so a system `php` or `composer` is not needed and may not match: use `pam composer …`, `pam <script.php>` and `pam exec <script.php>`. In `composer.json` scripts, call `pam …` or `@php`, never a bare `php`.
- `pam help <command>` explains any command. `pam doctor` checks the project and the runtime.

Docs: https://pamphp.com/ (index for agents: https://pamphp.com/llms.txt).
