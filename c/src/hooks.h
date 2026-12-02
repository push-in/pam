/*
 * Extension points of the C core.
 *
 * A feature module (its .c files + one mk/<module>.mk) fills a pamc_module
 * table and registers it with PAMC_MODULE(); the core calls every registered
 * module, in ascending `order`, through the pamc_hook_* dispatchers below.
 * Any member may be NULL. The core files never change to add a feature, and
 * modules never collide on a hook. Hooks run on the loop thread.
 *
 * For hooks that "take" something (accept, upgrade, before_dispatch) the
 * first module returning true wins and the rest are skipped.
 */
#ifndef PAMC_HOOKS_H
#define PAMC_HOOKS_H

#include <stdbool.h>
#include <stddef.h>
#include <stdint.h>
#include <sys/socket.h>

#include "http1.h"
#include "pamc.h"
#include "request.h"

/* ---- process / runtime ---- */

/* Before pam_php_init(): register native callbacks (shared tables, Postgres, tasks). */
void pamc_hook_before_php_init(void);
/* In each worker after fork(), before serving. */
void pamc_hook_worker_started(unsigned worker_index);
/* Worker shutting down (after the loop stopped). */
void pamc_hook_worker_stopping(void);
/* Server configuration JSON is known (full document, for options the core does not parse). */
void pamc_hook_configure(const char *config_json, size_t length, const pamc_server_config *config);

/* ---- connections ---- */

/*
 * A new TCP connection. Return true when a module took it (TLS handshake,
 * ALPN to HTTP/2, ...); it then owns the fd. Return false to serve plain HTTP/1.1.
 */
bool pamc_hook_accept(int fd, const struct sockaddr *address, socklen_t address_length);

/* Connections a module serves outside the HTTP/1.1 transport (TLS handshakes,
 * HTTP/2): they count against maxConnections and keep a drain waiting. */
size_t pamc_hook_connections(void);

/* The worker starts draining (listener closed): send GOAWAY, close idle connections. */
void pamc_hook_drain(void);

/*
 * HTTP/1.1 request carrying `Upgrade:` (WebSocket). Return true when a module
 * took the connection: the transport hands over the fd, the I/O layer and any
 * bytes already read after the request head, and forgets the connection.
 */
typedef struct pamc_upgrade {
    int fd;
    const pamc_io *io;
    void *io_ctx;
    const pamc_request_input *request;
    const char *leftover;
    size_t leftover_length;
} pamc_upgrade;
bool pamc_hook_upgrade(const pamc_upgrade *upgrade);

/* ---- requests ---- */

/*
 * Before PHP sees a request: page cache hits, CORS preflight, rate limiting,
 * the metrics endpoint... Return true when the module answered through the
 * responder (exactly one respond() or fail() call).
 */
bool pamc_hook_before_dispatch(const pamc_request_input *input, const pamc_responder *responder, void *transport);

/* A complete (non-streamed) response is about to be written: access log,
 * metrics, page cache store. Views are valid only during the call. */
void pamc_hook_after_response(const pamc_request_input *input, const pamc_response_head *head, const struct iovec *parts,
                              int part_count, size_t body_length, uint64_t duration_us);

/* A request finished in any way (count for --max-requests). */
void pamc_hook_request_finished(void);

/* ---- module registry ---- */

typedef struct pamc_module {
    const char *name;
    int order; /* lower runs first: 0-99 transport (tls, ws), 100-199 edge (cors, rate limit, cache), 200+ observers */
    void (*before_php_init)(void);
    void (*worker_started)(unsigned worker_index);
    void (*worker_stopping)(void);
    void (*configure)(const char *config_json, size_t length, const pamc_server_config *config);
    bool (*accept)(int fd, const struct sockaddr *address, socklen_t address_length);
    bool (*upgrade)(const pamc_upgrade *upgrade);
    bool (*before_dispatch)(const pamc_request_input *input, const pamc_responder *responder, void *transport);
    void (*after_response)(const pamc_request_input *input, const pamc_response_head *head, const struct iovec *parts,
                           int part_count, size_t body_length, uint64_t duration_us);
    void (*request_finished)(void);
    /* open connections served outside http1.c (counted for maxConnections and drain) */
    size_t (*connections)(void);
    /* the worker starts draining: GOAWAY, close idle connections */
    void (*drain)(void);
} pamc_module;

void pamc_module_register(const pamc_module *module);

#define PAMC_MODULE(variable) \
    __attribute__((constructor)) static void pamc_register_##variable(void) { pamc_module_register(&(variable)); }

#endif
