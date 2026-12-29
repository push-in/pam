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
  `PHP_SAPI === 'embed'` to detect a PAM server should accept `pam` too. Update
  the PAM packages with this release: `pushinbr/pam-symfony-runtime` 0.1.0
  does not recognise a `pam` worker and exits before it listens (use 0.1.1 or
  later), and `pushinbr/pam-octane` up to 1.4.1 and `pushinbr/pam-laravel` up
  to 0.1.52 fall back to slower or warning paths (use 1.4.2 and 0.1.53 or
  later). `pam server.php` stays `embed`, so a Symfony `EventStreamResponse`
  streams under `pam start` only (board #1481).
