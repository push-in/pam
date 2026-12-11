- **Runtime rate limit:** `rateLimitPerSecond` keys an IPv6 client by its network, a /56 by
  default (`rateLimitIpv6Prefix`, 32 to 128; 128 keeps one bucket per address), so all the
  addresses of one customer network share a bucket as an IPv4 client does. IPv4 addresses written
  as IPv6 (`::ffff:a.b.c.d`, `64:ff9b::a.b.c.d`) count as the IPv4 client. When the table of
  65,536 clients per worker is full, the client seen least recently makes room for the new one.
  `$_SERVER['REMOTE_ADDR']` still has the full address. The idle sweep now visits only expired
  clients.
