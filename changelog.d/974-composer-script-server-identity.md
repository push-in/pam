- **Fixed:** a server started by a Composer script (`"dev": "pam start"`, run with
  `pam composer run dev`) served every request with the CLI identity of Composer
  (`PHP_SAPI === 'cli'`), so code that checks the SAPI, such as Laravel's
  `runningInConsole()`, took its console path in web requests, and the worker
  passed the `PAM_COMPOSER_MODE` marker on to the processes it started. `pam start`
  now drops the marker, and its workers report the `embed` SAPI as when it runs
  from a shell. `@php` scripts and `pam <script>` keep the CLI identity.
