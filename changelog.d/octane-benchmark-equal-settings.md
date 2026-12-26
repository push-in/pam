- **Changed:** the README's comparison with FrankenPHP and OpenSwoole comes from
  a run kept in `benchmarks/octane/results/published/`, with PHP 8.5.14 and
  the same OPcache and JIT settings in every runtime, read from each worker.
  FrankenPHP is measured as `php artisan octane:frankenphp` runs it and with
  `match *`; PAM served 1.03x to 1.16x the requests per second of the faster
  one, except on Blade views (FrankenPHP 3.6% ahead). The earlier "11 of 12
  scenarios" had no recorded result behind it.
