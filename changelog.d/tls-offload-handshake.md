- **Added:** `PAM_TLS_OFFLOAD=handshake` leaves only the TLS handshakes to the
  helper threads: once a connection is set up, the worker encrypts and
  decrypts its records itself. With one PHP worker and three CPUs it used 34%
  to 47% less CPU per request than the default and had a lower p99, and it
  served 13% to 20% fewer requests per second, because the worker thread now
  encrypts every record. The default is unchanged. The fastest setup for TLS
  is still one worker per CPU, the `pam start` default, which runs TLS on the
  worker threads without helpers.
