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
struct ssl_st;
/* Serves a TLS connection whose handshake a helper thread completed: the
 * worker loop runs its record layer from now on. Takes the socket, the SSL
 * and a copy of `queued` (ciphertext still owed to the client). */
void pamc_tls_adopt(int fd, struct ssl_st *ssl, const char *queued, size_t queued_length,
                    const struct sockaddr *address, socklen_t address_length);

/* ---- tls_offload.c: TLS on helper threads ---- */

struct ssl_ctx_st;
/* Starts `threads` helper threads in this worker (after the fork). With
 * `handshakes_only`, a helper runs the handshake and hands the connection to
 * the worker loop (pamc_tls_adopt); otherwise it relays its records too. */
bool pamc_tls_offload_start(struct ssl_ctx_st *ctx, unsigned threads, uint64_t handshake_timeout_ms,
                            bool handshakes_only);
/* Hands an accepted TLS socket to a helper; false when offload is off. */
bool pamc_tls_offload_accept(int fd, const struct sockaddr *address, socklen_t address_length);
/* Connections in a helper's handshake or on their way to the loop. */
size_t pamc_tls_offload_connections(void);
/* Stops and joins the helpers (their connections are closed). */
void pamc_tls_offload_stop(void);

#endif
