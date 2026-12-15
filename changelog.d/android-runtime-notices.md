- **PAM Native:** each Android PHP runtime ships a `THIRD-PARTY-NOTICES` file per ABI with the license
  texts of what the app links from it (PHP, the pinned PCRE2 of `lib/libpcre2-8.a`, and every library
  PHP bundles that the build compiled), under the same license gate as the desktop archives. Every app
  links these archives, and until now no license text for them reached the app; PAM Native copies
  this file into the app's notices. The runtime bundle refuses a runtime without it.
