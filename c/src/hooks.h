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

/* Connections a module took over with an upgrade (WebSocket). They weigh in
 * the balancing between workers like any open connection, but maxConnections
 * and a drain leave them to the module (its own limit, its close at stop). */
size_t pamc_hook_upgraded_connections(void);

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
 * responder (exactly one respond() or fail() call, made before returning).
 * The hook may use input->hook_words and may point input->remote_address at
 * input->client_address (the client address PHP sees as REMOTE_ADDR).
 */
bool pamc_hook_before_dispatch(pamc_request_input *input, const pamc_responder *responder, void *transport);

/*
 * pamc_request_dispatch() is about to run PHP for `input` (after
 * before_dispatch let it through). Return true to hold the request instead:
 * the module then resumes it with pamc_request_run_held() or answers it
 * through pamc_request_take_held() (request.h).
 */
bool pamc_hook_hold(const pamc_request_input *input, pamc_request *request);

/* A complete (non-streamed) response is about to be written: access log,
 * metrics, page cache store. Views are valid only during the call. */
void pamc_hook_after_response(const pamc_request_input *input, const pamc_response_head *head, const struct iovec *parts,
                              int part_count, size_t body_length, uint64_t duration_us);

/*
 * The head of a response is about to be written: a complete response (after
 * pamc_hook_after_response, streamed = false) or the first bytes of a
 * streamed one (streamed = true). Returns the head to write: `head` itself,
 * or one owned by the module (valid until the next call) with headers added,
 * replaced or removed, or another status (304 drops the body). Telemetry,
 * CORS and cache status headers are added here.
 */
const pamc_response_head *pamc_hook_response_head(const pamc_request_input *input, const pamc_response_head *head,
                                                  bool streamed, uint64_t duration_us);

/* The transport answered an error instead of a response (PHP failure, timeout). */
void pamc_hook_response_failed(const pamc_request_input *input, int status, uint64_t duration_us);

/* A request finished in any way (count for --max-requests). */
void pamc_hook_request_finished(void);
/*
 * PHP returned from an HTTP dispatch, resume or cancel. What the call queued
 * for another transport (an HTTP handler emitting to WebSocket rooms) is
 * applied here, outside PHP.
 */
void pamc_hook_after_php(void);
/*
 * The worker has no connection and no request and parks its loop until the
 * next one (idle true, Linux only), or becomes busy again (idle false):
 * periodic module work (samplers) stops while idle.
 */
void pamc_hook_idle(bool idle);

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
    /* `input` is the transport's mutable request input: a module may write
     * its scratch fields (hook_words, client_address, remote_address). */
    bool (*before_dispatch)(const pamc_request_input *input, const pamc_responder *responder, void *transport);
    bool (*hold)(const pamc_request_input *input, pamc_request *request);
    void (*after_response)(const pamc_request_input *input, const pamc_response_head *head, const struct iovec *parts,
                           int part_count, size_t body_length, uint64_t duration_us);
    void (*request_finished)(void);
    /* chained in order: each receives the head the previous module returned */
    const pamc_response_head *(*response_head)(const pamc_request_input *input, const pamc_response_head *head, bool streamed,
                                               uint64_t duration_us);
    void (*response_failed)(const pamc_request_input *input, int status, uint64_t duration_us);
    /* open connections served outside http1.c (counted for maxConnections and drain) */
    size_t (*connections)(void);
    /* connections it took over with an upgrade (pamc_hook_upgraded_connections) */
    size_t (*upgraded_connections)(void);
    /* the worker starts draining: GOAWAY, close idle connections */
    void (*drain)(void);
    /* PHP returned from an HTTP dispatch, resume or cancel (pamc_hook_after_php) */
    void (*after_php)(void);
    /* pamc_hook_idle: the worker parks (true) or is busy again (false) */
    void (*idle)(bool idle);
} pamc_module;

void pamc_module_register(const pamc_module *module);

#define PAMC_MODULE(variable) \
    __attribute__((constructor)) static void pamc_register_##variable(void) { pamc_module_register(&(variable)); }

#endif
