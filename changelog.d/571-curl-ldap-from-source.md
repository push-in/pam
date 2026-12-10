- **Changed:** the Linux x86_64 engine builds libcurl (Ubuntu's 7.81.0 source package, the same
  release as before) and OpenLDAP's client (2.6.16) from source on its OpenSSL, with libssh2 and
  libpsl, instead of linking Ubuntu's archives. Those linked eight LGPL libraries into the
  Apache-2.0 engine (GnuTLS, Nettle, GMP, libtasn1, libssh, librtmp, libidn2 and libunistring),
  and with GnuTLS a second TLS stack. The only LGPL code the engine links is now PHP's own
  libbcmath and libmbfl, and `THIRD-PARTY-NOTICES` lists the libraries earlier releases linked,
  with their source packages. For PHP code: `curl_version()` reports `libssh2/1.11.1` for SCP and
  SFTP, and no longer `rtmp` nor IDN, so a host name outside ASCII must be passed in its ASCII form
  (`idn_to_ascii()`). Every other protocol and feature stays, NTLM and Kerberos included.
