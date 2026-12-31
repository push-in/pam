/*
 * Protocol-independent PHP request lifecycle.
 *
 * A transport (HTTP/1.1, HTTP/2, ...) parses a request, fills a
 * pamc_request_input and calls pamc_request_dispatch(). The request layer
 * runs PHP, parks the request on timers / fd readiness / async operations,
 * resumes it, and reports the response through the transport's responder
 * callbacks. The transport tells the request layer when streamed bytes were
 * written (pamc_request_drained) or when the client went away
 * (pamc_request_abandon).
 */
#ifndef PAMC_REQUEST_H
#define PAMC_REQUEST_H

#include <stdbool.h>
#include <stddef.h>
#include <stdint.h>
#include <stdlib.h>
#include <string.h>
#include <sys/uio.h>

#include "loop.h"

typedef struct pamc_request pamc_request;

typedef struct pamc_header_view {
    const char *name;  /* lowercase */
    size_t name_length;
    const char *value;
    size_t value_length;
} pamc_header_view;

/*
 * Whether a response header can go on an HTTP/1.1 wire as one line: the name
 * is a non-empty RFC 9110 token and the value has no CR, LF or NUL. Anything
 * else could end the line early and start another header (response
 * splitting, CWE-113), so the writer drops it, whichever PHP layer produced
 * it (the runtime validates its own Response and PSR responses first).
 */
static inline bool pamc_header_line_safe(const pamc_header_view *h)
{
    if (h->name_length == 0) {
        return false;
    }
    for (size_t i = 0; i < h->name_length; i++) {
        unsigned char ch = (unsigned char) h->name[i];
        bool alnum = (ch >= '0' && ch <= '9') || (ch >= 'a' && ch <= 'z') || (ch >= 'A' && ch <= 'Z');
        if (!alnum && (ch == '\0' || strchr("!#$%&'*+-.^_`|~", ch) == NULL)) {
            return false;
        }
    }
    return memchr(h->value, '\r', h->value_length) == NULL && memchr(h->value, '\n', h->value_length) == NULL
        && memchr(h->value, '\0', h->value_length) == NULL;
}

/*
 * Whether a Host field value (HTTP/1.x) or an :authority (HTTP/2, HTTP/3) is
 * uri-host [":" port] (RFC 9112 section 3.2, RFC 3986 section 3.2.2): a
 * non-empty reg-name of unreserved, pct-encoded and sub-delims characters
 * except ",", an IPv4 address (a reg-name) or a bracketed IPv6 address, then
 * at most 5 port digits. Userinfo ("app.test@evil.example"), a path or query
 * ("evil.example/y?"), spaces and a list of hosts ("a, b") are refused: PHP
 * and applications glue HTTP_HOST in front of the path to build the URL of
 * the request. Servers answer such a request with 400.
 */
bool pamc_host_valid(const char *value, size_t length);

/* A response head; header views point into memory owned by the request layer
 * that stays valid until the callback returns. */
typedef struct pamc_response_head {
    int status;
    const pamc_header_view *headers;
    size_t header_count;
    bool has_content_length; /* PHP declared one (streams keep it) */
} pamc_response_head;

/*
 * The `owned` buffer of a complete response is either a malloc()ed block or
 * a shared body: bytes owned by someone else (a response cache entry) that
 * many responses send at once without a copy. A shared body is passed as a
 * tagged pointer (malloc() never returns an odd address) and released, not
 * freed, once the transport wrote the bytes. Transports release every
 * `owned` with pamc_owned_free(), on the loop thread.
 */
typedef struct pamc_shared_body {
    void (*release)(struct pamc_shared_body *body);
} pamc_shared_body;

static inline char *pamc_owned_shared(pamc_shared_body *body)
{
    return (char *) ((uintptr_t) body | 1u);
}

static inline void pamc_owned_free(char *owned)
{
    if (((uintptr_t) owned & 1u) != 0) {
        pamc_shared_body *body = (pamc_shared_body *) ((uintptr_t) owned & ~(uintptr_t) 1u);
        body->release(body);
    } else {
        free(owned);
    }
}

typedef struct pamc_responder {
    /*
     * Complete response. `parts` point into `owned` (a malloc()ed block or a
     * shared body, see above), which the transport must release with
     * pamc_owned_free() once the bytes were written. The parts must not be
     * written to.
     */
    void (*respond)(void *transport, const pamc_response_head *head, const struct iovec *parts, int part_count,
                    size_t body_length, char *owned);
    /* First bytes of a streamed response. */
    bool (*stream_start)(void *transport, const pamc_response_head *head);
    /* Streamed body bytes; the transport takes ownership of `owned` (free()). */
    bool (*stream_data)(void *transport, char *owned, size_t length);
    void (*stream_end)(void *transport);
    /* Error before anything was sent (status + plain text message), or an
     * abort of a started stream (status 0). */
    void (*fail)(void *transport, int status, const char *message);
    /* Optional: the socket the request watchdog shuts down when PHP blocks
     * past the deadline (-1: none). *http_minor is 0 or 1 when a plain
     * HTTP/1 `504` can still be written to it, -1 otherwise. */
    int (*watchdog_socket)(void *transport, int *http_minor);
    /* Optional: hands the request the streamed upload of its body (its
     * files and their bookkeeping), which the transport then forgets.
     * fastcgi_finish_request() answers while PHP still runs: the files PHP
     * did not move are deleted when the request ends, as under FPM. */
    struct pamc_upload *(*take_upload)(void *transport);
    /* Optional: called right after a fastcgi_finish_request() response was
     * handed over, before PHP takes the loop thread again: write what the
     * transport would otherwise leave to the next loop turn. */
    void (*flush)(void *transport);
} pamc_responder;

typedef struct pamc_request_input {
    const char *method;
    size_t method_length;
    const char *target;
    size_t target_length;
    const pamc_header_view *headers;
    size_t header_count;
    const char *body;       /* must stay valid until the request ends */
    size_t body_length;
    const char *protocol_version; /* "1.1", "2" */
    const char *scheme;           /* "http" / "https" */
    const char *remote_address;
    uint16_t remote_port;
    const char *multipart_json;   /* uploads (optional) */
    size_t multipart_json_length;
    /*
     * Scratch for the request hooks (hooks.h). The transport zeroes it for
     * each request and never reads it. pamc_request_dispatch() writes the
     * identity PHP saw (public request id, traceparent) so the hooks can echo
     * it; a before_dispatch hook may point remote_address at client_address
     * (client behind trusted proxies).
     */
    char request_id[132];
    char traceparent[64];
    char client_address[48];
    uint64_t hook_words[2];
    /* PAMC_ANSWER_* flags of an answer the core or a transport module made
     * itself (zeroed per request like the scratch above) */
    unsigned answer_flags;
} pamc_request_input;

enum {
    /* a server-made error that carries no CORS headers (431, like src/server.rs) */
    PAMC_ANSWER_NO_CORS = 1u << 0,
    /* answered outside the request pipeline (WebSocket handshake rejections):
     * no telemetry headers, CORS, access log or metrics */
    PAMC_ANSWER_PLAIN = 1u << 1,
};

typedef struct pamc_request_limits {
    uint64_t timeout_ms;
    size_t max_response_bytes;
    size_t max_response_chunk_bytes;
    /* PHP requests in flight per worker (maxConcurrentRequests); more wait
     * for a slot up to timeout_ms, then answer 503 (src/server.rs). */
    size_t max_concurrent_requests;
    /* Request body bytes PHP may hold at once (suspended requests keep
     * theirs; they count against the worker's single memory_limit). A
     * request past it waits for budget up to timeout_ms, then answers 503
     * (src/server.rs). 0: no limit. */
    size_t max_inflight_body_bytes;
} pamc_request_limits;

void pamc_request_configure(const pamc_request_limits *limits);

/*
 * Starts PHP for this request. *handle is set to the request before PHP runs
 * (so responder callbacks made during the call can drain it) and the
 * transport clears its copy when a callback ends the request. On allocation
 * failure *handle stays NULL and fail() was called.
 */
void pamc_request_dispatch(const pamc_request_input *input, const pamc_responder *responder, void *transport,
                           pamc_request **handle);

/* The transport wrote every streamed byte handed to it: PHP may continue. */
void pamc_request_drained(pamc_request *request);
/* The client is gone: cancel the PHP Fiber, never call the responder again. */
void pamc_request_abandon(pamc_request *request);
/* A PHP call of an HTTP request is on the stack (fastcgi_finish_request()
 * writes from it): code reached from the transport must not call PHP. */
bool pamc_request_php_running(void);

/*
 * Request slots (maxConcurrentRequests), shared by HTTP requests and
 * WebSocket events like the Rust server's request_slots semaphore. A
 * caller that cannot take a free slot queues a waiter: waiters start in
 * FIFO order, outside the call that freed the slot, with the slot already
 * taken; run() must give it back with pamc_request_slot_release().
 */
typedef struct pamc_slot_waiter {
    struct pamc_slot_waiter *next;
    void (*run)(struct pamc_slot_waiter *waiter);
} pamc_slot_waiter;

/* Takes a free slot when nobody waits for one. */
bool pamc_request_slot_try(void);
void pamc_request_slot_wait(pamc_slot_waiter *waiter);
void pamc_request_slot_release(void);

/* Starts the thread that answers 504 for a request whose PHP code blocks
 * the worker past its deadline, then makes the worker drain (server mode). */
void pamc_request_start_watchdog(void);

/* Calls ended(data) once when the request ends in any way (response, error,
 * client gone); the transport may not have the response yet, so work that
 * needs it is deferred. One callback per request. */
void pamc_request_on_end(pamc_request *request, void (*ended)(void *data), void *data);

/*
 * Requests a module holds before PHP runs (hooks.h hold), e.g. page cache
 * misses waiting for another request to fill the cache. A held request has
 * no request slot or body budget. The module resumes each held request
 * exactly once: run_held sends it to PHP like a new request (slot, budget,
 * fresh timeout); take_held ends it and hands back its responder and
 * transport, which the module answers through exactly once (false: the
 * client is gone). held_input is the transport's input. Past the request timeout the
 * request layer calls the on_end callback (the module lets go) and runs it.
 */
const pamc_request_input *pamc_request_held_input(const pamc_request *request);
void pamc_request_run_held(pamc_request *request);
bool pamc_request_take_held(pamc_request *request, const pamc_responder **responder, void **transport);

/* Allocates the next `<worker>-<pid>-<sequence>` request id into out. */
size_t pamc_request_new_id(char *out, size_t size);

/* The identity a server-made answer carries (src/server.rs telemetry): the
 * client's valid X-Request-Id or a new id, and a traceparent continuing the
 * client's trace. Fills input->request_id and input->traceparent. */
void pamc_request_identify(pamc_request_input *input);

/* The body of an error the server answers itself, byte for byte like
 * src/server.rs: error_response() JSON, internal_error() for 500 and
 * service_unavailable() for an out-of-memory 503. */
typedef struct pamc_error_reply {
    int status;
    const char *content_type; /* NULL: no Content-Type header */
    const char *retry_after;  /* NULL: no Retry-After header */
    char *body;               /* malloc()ed, NULL when out of memory */
    size_t body_length;
} pamc_error_reply;
void pamc_error_reply_build(int status, const char *message, pamc_error_reply *out);
const char *pamc_status_reason(int status);

/* Suspended PHP requests cancelled because their client went away. */
uint64_t pamc_request_disconnect_cancellations(void);

/* Live requests (diagnostics, leak tests, draining). */
size_t pamc_request_live(void);

/* Set when a fatal PHP error made the engine unusable: the worker must exit. */
bool pamc_request_engine_failed(void);

/* ---- async native operations (ops.c) ---- */

struct jnode;
/*
 * Starts a native operation (DNS, file read/write, process, signal) for a
 * parked request. Completion calls pamc_request_resume_json() on the loop
 * thread with the JSON result PHP expects.
 */
void pamc_ops_start(pamc_request *request, int kind, const struct jnode *operation, uint64_t timeout_ms);
/* SIGTERM -> SIGKILL grace a process operation asked for (ops_process.c). */
uint64_t pamc_ops_process_grace_ms(const struct jnode *operation);
void pamc_ops_cancel(pamc_request *request);
void pamc_request_resume_json(pamc_request *request, const char *json);
/* Per-request slot for ops.c. */
void **pamc_request_ops_slot(pamc_request *request);

#endif
