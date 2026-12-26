- **Fixed:** with no `error_reporting` in php.ini, PAM now sets PHP's own default (`E_ALL`)
  as the directive's value, so `ini_get('error_reporting')` answers it and php.ini or `-d`
  still override it. PHP 8.6 starts every Fiber with that value instead of falling back to
  `E_ALL` as 8.5 did, so on 8.6 every warning and notice inside a request (each runs in a
  Fiber) was silenced. The shipped 8.5 runtime reports the same errors as before.
