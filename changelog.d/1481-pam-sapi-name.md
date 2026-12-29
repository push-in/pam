- **Changed:** a `pam start` worker now reports its own SAPI name: `PHP_SAPI`
  and `php_sapi_name()` are `pam` instead of `embed`, as FrankenPHP's workers
  report `frankenphp`. Frameworks treat `embed` like the CLI. Symfony's
  `EventStreamResponse` (and `Response::send()` without
  `fastcgi_finish_request()`) skipped `flush()` there, so its events reached the
  client together at the end. They now leave one by one, and the rest of Symfony
  takes the web path it takes under PHP-FPM and FrankenPHP: the HTML error
  renderer, VarDumper's HTML output, and `container.runtime_mode` `web=1`. OPcache
  and the JIT behave as before, since PHP gives neither name special handling.
  Scripts (`pam script.php`, `pam -r`), including the ones a worker starts, keep
  `embed`. Composer, Artisan and `pam start artisan` keep `cli`. Code that checks
  `PHP_SAPI === 'embed'` to detect a PAM server should check for `pam`
  (board #1481).
