/*
 * TLS (OpenSSL 3) and HTTP/2 (nghttp2) for the C core.
 *
 * tls.c terminates TLS as a pamc_io layer and picks the transport from ALPN
 * (h2 -> h2.c, otherwise http1.c). On cleartext listeners it also detects
 * the HTTP/2 connection preface (h2c with prior knowledge).
 */
#ifndef PAMC_TLS_H
#define PAMC_TLS_H

#include <stdbool.h>
#include <stddef.h>
#include <stdint.h>
#include <sys/socket.h>

#include "http1.h"
#include "pamc.h"

/* ---- h2.c ---- */

typedef struct pamc_h2_settings {
    uint32_t max_concurrent_streams;
    uint32_t stream_window;
    uint32_t connection_window;
} pamc_h2_settings;

void pamc_h2_configure(const pamc_server_config *config, const pamc_h2_settings *settings);
/* Takes ownership of the socket and of the I/O layer (NULL io: plain socket). */
bool pamc_h2_accept(int fd, const struct sockaddr *address, socklen_t address_length, const pamc_io *io, void *io_ctx,
                    const char *scheme);
/* Cleartext listener: true when the connection was taken (HTTP/2 preface seen, or still waiting for its first bytes). */
bool pamc_h2c_sniff(int fd, const struct sockaddr *address, socklen_t address_length);
size_t pamc_h2_connections(void);
/* Graceful drain: GOAWAY on every connection, close once their streams finished. */
void pamc_h2_drain(void);
void pamc_h2_release_pools(void);

/* ---- tls.c ---- */

/* Open TLS connections still in their handshake. */
size_t pamc_tls_handshakes(void);

#endif
