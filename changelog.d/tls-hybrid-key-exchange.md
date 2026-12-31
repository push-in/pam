- **Security:** HTTPS over HTTP/1.1 and HTTP/2 offers the post-quantum hybrid
  key exchange X25519MLKEM768 first, then X25519, P-256 and P-384, as rustls,
  Go and FrankenPHP do. A session recorded today can no longer be decrypted
  later by an attacker with a quantum computer when the client supports the
  hybrid (current Chrome and Firefox, curl with OpenSSL 3.5). Clients
  without it negotiate a classic group as before. HTTP/3 already negotiated
  the hybrid through OpenSSL's default groups.
