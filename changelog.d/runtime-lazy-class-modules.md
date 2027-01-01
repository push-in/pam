- **Performance:** the runtime modules that only declare classes
  (`Pam\Http\Client`, `Pam\Redis\Client`, `Pam\Task\ProcessPool`,
  `Pam\Database\IsolatedPdoPool`, the `Pam\WS` adapters and `Pam\Laravel`)
  are compiled on first use instead of at every start. The server's OPcache
  starts empty, so `pam start`, each reload and every `pam` script compiled
  them whether or not the application used them; the first response of a
  Slim app on 4 workers comes about 14% sooner (median of 12 interleaved
  starts). **Changes for users:**
  `class_exists()` with `$autoload = false` reports these classes only after
  something used them; with autoload (the default) nothing changes.
