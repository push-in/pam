- **PAM Native:** each Android PHP runtime ships a `THIRD-PARTY-NOTICES` file per ABI with the license
  texts of what `libphp.a` holds (PHP, PCRE2 through PHP's `README.REDIST.BINS`, and every library PHP
  bundles that the build compiled), under the same license gate as the desktop archives. Every app
  links `libphp.a`, and until now no license text for it reached the app; PAM Native copies this file
  into the app's notices. The runtime bundle refuses a runtime without it.
