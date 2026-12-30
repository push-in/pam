#ifndef PAMC_HTTP1_H
#define PAMC_HTTP1_H

#include <stdbool.h>
#include <stddef.h>
#include <stdint.h>
#include <sys/socket.h>
#include <sys/types.h>
#include <sys/uio.h>

#include "pamc.h"

/*
 * Byte-stream I/O under a connection: plain sockets by default, TLS (tls.c)
 * or anything else that can read and write without blocking.
 * recv/writev return -1 with errno EAGAIN when they would block.
 */
typedef struct pamc_io {
    ssize_t (*recv)(void *ctx, int fd, void *buffer, size_t length);
    ssize_t (*writev)(void *ctx, int fd, const struct iovec *iov, int count);
    /* true when the layer needs the socket writable to make progress (TLS) */
    bool (*wants_write)(void *ctx);
    /* bytes already decrypted and buffered inside the layer */
    size_t (*pending)(void *ctx);
    void (*destroy)(void *ctx);
} pamc_io;

void pamc_http1_configure(const pamc_server_config *config);
/* Takes ownership of an accepted, non-blocking socket. */
bool pamc_http1_accept(int fd, const struct sockaddr *address, socklen_t address_length, const pamc_io *io, void *io_ctx,
                       const char *scheme);
size_t pamc_http1_connections(void);
/* Bytes of idle read buffers and request scratches freed to malloc since
 * the last call (the server trims the heap once enough piled up). */
size_t pamc_http1_take_freed_bytes(void);
/* Graceful drain: idle keep-alive connections close, busy ones close after their response. */
void pamc_http1_drain(void);
/* Frees pooled buffers (leak tests, worker exit). */
void pamc_http1_release_pools(void);

#endif
