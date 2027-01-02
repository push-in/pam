#define _GNU_SOURCE
#include <arpa/inet.h>
#include <poll.h>
#include <pthread.h>
#include <signal.h>
#include <sys/socket.h>
#include <stddef.h>
#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <strings.h>
#include <time.h>
#include <unistd.h>

#include "pamc.h"
#include "jsondom.h"
#include "log_line.h"
#include "request.h"
#include "upload.h"
#include "control.h"
#include "decimal.h"
#include "hooks.h"
#include "traceparent.h"

#define MAX_PARKED_FDS 16
#define MAX_RESPONSE_HEADERS 256
/* What a request gets from a worker whose engine bailed out (refuse_after_bailout). */
#define PAMC_ENGINE_FAILED_MESSAGE "worker is restarting after a fatal error"
#define PAMC_ENGINE_TIMED_OUT_MESSAGE "worker is restarting after a request timeout"
/* What a new request gets from a worker PHP retired (pamc_request_retiring()). */
#define PAMC_RETIRED_MESSAGE "worker is restarting after an unhandled exception"

typedef enum park_kind {
    PARK_NONE = 0, PARK_TIMER, PARK_STREAM, PARK_DRAIN, PARK_OPERATION, PARK_QUEUED, PARK_BUDGET, PARK_HELD
} park_kind;

struct pamc_request {
    const pamc_responder *responder;
    void *transport;          /* NULL once abandoned */
    char id[48];
    size_t id_length;
    uint64_t deadline;
    const char *body;
    size_t body_length;
    park_kind park;
    pamc_timer timer;
    pamc_watch parked[MAX_PARKED_FDS];
    int parked_count;
    bool streaming;
    bool finished;
    /* fastcgi_finish_request(): the response is out and the transport
     * forgotten; PHP runs on, holding its slot, until the dispatch ends */
    bool detached;
    char *owned_body;         /* detached: the body, copied off the transport */
    pamc_upload *upload;      /* detached: the streamed upload's files */
    size_t streamed_bytes;
    void *ops;                /* ops.c state */
    int refs;                 /* deferred calls that still point here */
    bool drain_scheduled;
    /* abandoned or failed inside a PHP call: cancelled after it (end_after_call()) */
    bool end_scheduled;
    bool end_disconnect;      /* ... because the client left */
    uint64_t execution;       /* control plane: this PHP execution's token */
    bool running;             /* holds one of the worker's request slots */
    /* waiting for a slot (PARK_QUEUED): a private copy of the input */
    pamc_slot_waiter waiter;
    const pamc_request_input *origin; /* the transport's input (hook scratch) */
    pamc_request_input queued_input;
    char *queued_strings;
    /* request body budget (maxInflightBodyBytes), in KiB */
    size_t budget;            /* held, or wanted while PARK_BUDGET */
    bool budget_held;
    pamc_request *budget_next, *budget_prev; /* PARK_BUDGET: the FIFO */
    void (*on_end)(void *data);
    void *on_end_data;
    /* ran PHP and not ended yet: the list a retired worker cancels */
    bool in_php;
    pamc_request *php_next, *php_prev;
};

static pamc_request_limits limits = {.timeout_ms = 30000, .max_response_bytes = 256u << 20, .max_response_chunk_bytes = 1u << 20,
                                     .max_concurrent_requests = 4096};
static size_t live_requests;
/* the requests that ran PHP and did not end (in_php) */
static pamc_request *php_head;
static bool retire_noticed; /* pamc_server_worker_retired() was called */
/* maxConcurrentRequests: HTTP requests and WebSocket events holding a slot,
 * and the FIFO waiting for one */
static size_t running_requests;
static pamc_slot_waiter *queue_head, *queue_tail;
static bool queue_scheduled;
/* The request whose PHP call (dispatch or resume) is on the stack. */
static pamc_request *php_request;
/* maxInflightBodyBytes: body KiB PHP holds and the requests waiting for it */
static size_t budget_total, budget_used;
static pamc_request *budget_head, *budget_tail;
static bool budget_scheduled;
static void budget_unlink(pamc_request *r);
static void budget_release(pamc_request *r);
static uint64_t sequence;
static uint64_t disconnect_cancellations; /* PHP cancelled because the client left */
static char prefix[32];
static size_t prefix_length;
static void set_prefix(void);
static bool engine_failed;
static const char *engine_failed_message = PAMC_ENGINE_FAILED_MESSAGE;
static pid_t process_id; /* cached: getpid() was a syscall per request */
static int send_response_now(const char *id, size_t id_length, const char *encoded, size_t length);

void pamc_request_configure(const pamc_request_limits *configured)
{
    limits = *configured;
    if (limits.max_concurrent_requests == 0) {
        limits.max_concurrent_requests = 4096;
    }
    budget_total = limits.max_inflight_body_bytes == 0 ? 0 : (limits.max_inflight_body_bytes + 1023) / 1024;
    process_id = getpid(); /* configured in each worker after fork */
    set_prefix();
    pam_php_set_response_end_handler(send_response_now);
}

/* Request ids are `<worker>-<pid>-<sequence>` like src/server.rs: the stable
 * cluster slot (PAM_WORKER_ID, reused by a replacement) or `standalone`. */
static void set_prefix(void)
{
    const char *worker = getenv("PAM_WORKER_ID");
    int length = snprintf(prefix, sizeof prefix, "%.12s-%d", worker != NULL && *worker != '\0' ? worker : "standalone",
                          (int) process_id);
    prefix_length = length < 0 ? 0 : (size_t) length < sizeof prefix ? (size_t) length : sizeof prefix - 1;
}

size_t pamc_request_new_id(char *out, size_t size)
{
    if (prefix[0] == '\0') {
        process_id = getpid();
        set_prefix();
    }
    sequence++;
    if (prefix_length + 1 + PAMC_DECIMAL_MAX >= size) {
        /* a buffer that may truncate the id: snprintf's truncation and return value */
        return (size_t) snprintf(out, size, "%s-%llu", prefix, (unsigned long long) sequence);
    }
    memcpy(out, prefix, prefix_length);
    out[prefix_length] = '-';
    size_t length = prefix_length + 1 + pamc_decimal_u64(out + prefix_length + 1, sequence);
    out[length] = '\0';
    return length;
}

size_t pamc_request_live(void)
{
    return live_requests;
}

static bool engine_unusable(void);

static bool hex_digit(unsigned char ch)
{
    return (ch >= '0' && ch <= '9') || (ch >= 'a' && ch <= 'f') || (ch >= 'A' && ch <= 'F');
}

bool pamc_host_valid(const char *value, size_t length)
{
    size_t at = 0;
    if (length > 0 && value[0] == '[') {
        /* IP-literal: IPv6 only (no IPvFuture, no zone identifier) */
        const char *close = memchr(value, ']', length);
        size_t inner = close != NULL ? (size_t) (close - value) - 1 : 0;
        char address[INET6_ADDRSTRLEN];
        unsigned char parsed[16];
        if (inner == 0 || inner >= sizeof address) {
            return false;
        }
        memcpy(address, value + 1, inner);
        address[inner] = '\0';
        if (inet_pton(AF_INET6, address, parsed) != 1) {
            return false;
        }
        at = inner + 2;
    } else {
        while (at < length && value[at] != ':') {
            unsigned char ch = (unsigned char) value[at];
            if (ch == '%') {
                if (at + 2 >= length || !hex_digit((unsigned char) value[at + 1]) || !hex_digit((unsigned char) value[at + 2])) {
                    return false;
                }
                at += 3;
                continue;
            }
            bool alnum = (ch >= '0' && ch <= '9') || (ch >= 'a' && ch <= 'z') || (ch >= 'A' && ch <= 'Z');
            if (!alnum && (ch == '\0' || strchr("-._~!$&'()*+;=", ch) == NULL)) {
                return false;
            }
            at++;
        }
        if (at == 0) {
            return false; /* an http(s) URI has a non-empty host (RFC 9110 section 4.2.1) */
        }
    }
    if (at == length) {
        return true;
    }
    if (value[at] != ':' || length - at - 1 > 5) {
        return false;
    }
    for (size_t i = at + 1; i < length; i++) {
        if (value[i] < '0' || value[i] > '9') {
            return false;
        }
    }
    return true;
}

bool pamc_request_engine_failed(void)
{
    return engine_unusable();
}

/*
 * An exception reached the PHP runtime unhandled and the worker recycles on
 * exceptions (pam start --recycle-worker-on-exception): what the application
 * keeps across requests (a protocol client read halfway) may be left in the
 * middle of an exchange. Unlike after a bailout the request's finally blocks
 * ran, so the engine can still run the cleanup of the requests it holds:
 * they are cancelled (cancel_after_retire()), a new one gets 503 with
 * Retry-After, the connections close after their responses and the worker
 * is replaced (pamc_server_worker_retired()).
 */
bool pamc_request_retiring(void)
{
    return pam_php_worker_retiring() != 0;
}

void **pamc_request_ops_slot(pamc_request *request)
{
    return &request->ops;
}

/* ---- lifecycle ---- */

static void unpark(pamc_request *r)
{
    for (int i = 0; i < r->parked_count; i++) {
        pamc_watch_stop(&r->parked[i]);
    }
    r->parked_count = 0;
    pamc_timer_stop(&r->timer);
    if (r->park == PARK_OPERATION) {
        pamc_ops_cancel(r);
    }
    r->park = PARK_NONE;
}

static void release_request(void *data)
{
    pamc_request *r = data;
    free(r->owned_body);
    free(r->queued_strings);
    free(r);
}

static void start_queued(void *data);

static void leave_queue(pamc_slot_waiter *waiter)
{
    pamc_slot_waiter **link = &queue_head;
    pamc_slot_waiter *previous = NULL;
    while (*link != NULL && *link != waiter) {
        previous = *link;
        link = &(*link)->next;
    }
    if (*link == waiter) {
        *link = waiter->next;
        if (queue_tail == waiter) {
            queue_tail = previous;
        }
    }
    waiter->next = NULL;
}

bool pamc_request_slot_try(void)
{
    /* PHP is on the stack (a response it sent early let the transport parse
     * the next request): that request waits for the call to return */
    if (php_request != NULL || running_requests >= limits.max_concurrent_requests || queue_head != NULL) {
        return false;
    }
    running_requests++;
    return true;
}

void pamc_request_slot_wait(pamc_slot_waiter *waiter)
{
    waiter->next = NULL;
    if (queue_tail != NULL) {
        queue_tail->next = waiter;
    } else {
        queue_head = waiter;
    }
    queue_tail = waiter;
}

/* The slot is free: the next waiter starts outside this call (never
 * re-enter PHP from a responder callback or from PHP itself). */
void pamc_request_slot_release(void)
{
    running_requests--;
    if (queue_head != NULL && !queue_scheduled && pamc_defer(start_queued, NULL)) {
        queue_scheduled = true;
    }
}

/* Ends the request: the transport is never called again after this.
 * `counted`: a request PHP served (--max-requests). */
static void end_request(pamc_request *r, bool counted)
{
    if (r->finished) {
        return;
    }
    r->finished = true;
    if (r->park == PARK_QUEUED) {
        leave_queue(&r->waiter);
    } else if (r->park == PARK_BUDGET) {
        budget_unlink(r);
    }
    unpark(r);
    budget_release(r);
    /* a detached request's upload: the files PHP did not move go now */
    pamc_upload_end(r->upload);
    r->upload = NULL;
    /* the INI directives it changed go back to their boot values */
    pam_php_end_http(r->id, r->id_length);
    live_requests--;
    if (r->in_php) {
        r->in_php = false;
        *(r->php_prev != NULL ? &r->php_prev->php_next : &php_head) = r->php_next;
        if (r->php_next != NULL) {
            r->php_next->php_prev = r->php_prev;
        }
        r->php_next = r->php_prev = NULL;
    }
    pamc_control_execution_end(r->execution);
    if (r->running) {
        r->running = false;
        pamc_request_slot_release();
    }
    if (counted) {
        pamc_hook_request_finished();
    }
    if (r->refs == 0) {
        /* parked watches may still have events in the current batch */
        pamc_release_later(release_request, r);
    }
    /* else: the last deferred call releases it */
    if (r->on_end != NULL) {
        void (*ended)(void *) = r->on_end;
        r->on_end = NULL;
        ended(r->on_end_data);
    }
}

static void finish(pamc_request *r)
{
    end_request(r, true);
}

static bool defer_end(pamc_request *r, bool disconnect);

static void fail(pamc_request *r, int status, const char *message)
{
    bool cancel = !r->finished && r->park != PARK_QUEUED && r->park != PARK_BUDGET && r->park != PARK_HELD
                  && !engine_unusable();
    void *transport = r->transport;
    bool streaming = r->streaming;
    if (cancel && php_request != NULL) {
        /* inside a PHP call: the cancellation runs after it (defer_end()) */
        defer_end(r, false);
        if (transport != NULL) {
            r->responder->fail(transport, streaming ? 0 : status, message);
        }
        return;
    }
    if (cancel) {
        pam_php_cancel_http(r->id, r->id_length);
        pamc_hook_after_php();
    }
    finish(r);
    if (transport != NULL) {
        r->responder->fail(transport, streaming ? 0 : status, message);
    }
}

static void check_engine(void)
{
    if (pam_php_engine_bailed_out()) {
        engine_failed = true;
    }
}

/* A bailout (exit, die, a fatal error, the end of the memory) skipped the
 * finally blocks of the request that left: what it set up is still in the
 * engine (an open transaction, a template's sections, a login, globals). No
 * other request runs PHP on it, nor does the cleanup of one that ends: the
 * worker drains, and a client gets 503 with Retry-After and retries on the
 * replacement. The flag comes from every PHP entry:
 * an HTTP dispatch or resume, a cancellation, a WebSocket event (ws.c), and
 * from a call whose code the watchdog's interrupt reached (call_exit()). */
static bool engine_unusable(void)
{
    check_engine();
    return engine_failed;
}

static bool refuse_request(pamc_request *r, const char *message)
{
    const pamc_responder *responder = r->responder;
    void *transport = r->transport;
    bool streaming = r->streaming;
    finish(r);
    if (transport != NULL) {
        responder->fail(transport, streaming ? 0 : 503, message);
    }
    return true;
}

static bool refuse_after_bailout(pamc_request *r)
{
    return engine_unusable() && refuse_request(r, engine_failed_message);
}

/* A request that has not run PHP yet: refused by a failed or retired engine. */
static bool refuse_new_request(pamc_request *r)
{
    return refuse_after_bailout(r) || (pamc_request_retiring() && refuse_request(r, PAMC_RETIRED_MESSAGE));
}

/*
 * The requests a retired worker still runs are suspended in PHP, waiting on
 * what the application keeps across requests: resumed, one could read the
 * rest of the exchange the unhandled exception left half done, another
 * client's data. Each is cancelled (its catch and finally blocks run, with
 * Pam\Http\RequestCancelled at the wait) and its client gets 503 with
 * Retry-After. From the loop, never inside a PHP call (fail()).
 */
static void cancel_after_retire(void *data)
{
    (void) data;
    for (bool again = true; again;) {
        again = false;
        for (pamc_request *r = php_head; r != NULL; r = r->php_next) {
            if (!r->finished && r != php_request) {
                fail(r, 503, PAMC_RETIRED_MESSAGE); /* ends r: it leaves the list */
                again = true;
                break;
            }
        }
    }
}

void pamc_request_notice_retire(void)
{
    if (retire_noticed || !pamc_request_retiring()) {
        return;
    }
    retire_noticed = true;
    pamc_server_worker_retired();
    if (php_head != NULL) {
        (void) pamc_defer(cancel_after_retire, NULL); /* else each one fails when it resumes */
    }
}

/*
 * The watchdog answered the request with its 504 (an HTTP/1 client has it on
 * a shut-down socket) and stopped its code with Pam\Http\RequestTimedOut. PHP
 * returned normally: a framework that catches every Throwable rendered a 500
 * page, or the code caught the exception and waits on. The request ends with
 * the 504 all the same (HTTP/2 and HTTP/3 send it now), and PHP drops
 * whatever it still holds of it.
 */
static void answer_interrupted(pamc_request *r)
{
    fail(r, 504, "request execution exceeded its timeout");
}

/* ---- response decoding ---- */

static uint16_t read_u16(const unsigned char *p)
{
    return (uint16_t) ((p[0] << 8) | p[1]);
}

static uint32_t read_u32(const unsigned char *p)
{
    return ((uint32_t) p[0] << 24) | ((uint32_t) p[1] << 16) | ((uint32_t) p[2] << 8) | p[3];
}

typedef struct decoded_response {
    pamc_response_head head;
    pamc_header_view headers[MAX_RESPONSE_HEADERS];
    struct iovec parts[64];
    int part_count;
    size_t body_length;
    bool parts_overflow;
} decoded_response;

static bool header_named(const char *name, size_t length, const char *literal)
{
    size_t literal_length = strlen(literal);
    return length == literal_length && strncasecmp(name, literal, length) == 0;
}

/* Binary complete response (after the 5-byte magic). Views point into payload. */
static bool decode_binary(const char *payload, size_t length, decoded_response *out)
{
    const unsigned char *p = (const unsigned char *) payload + 5;
    const unsigned char *end = (const unsigned char *) payload + length;
#define NEED(n) do { if ((size_t) (end - p) < (size_t) (n)) return false; } while (0)
    NEED(4);
    out->head.status = read_u16(p);
    unsigned header_names = read_u16(p + 2);
    p += 4;
    out->head.header_count = 0;
    out->head.has_content_length = false;
    for (unsigned h = 0; h < header_names; h++) {
        NEED(2);
        size_t name_length = read_u16(p);
        p += 2;
        NEED(name_length + 2);
        const char *name = (const char *) p;
        p += name_length;
        unsigned values = read_u16(p);
        p += 2;
        if (header_named(name, name_length, "content-length")) {
            out->head.has_content_length = true;
        }
        for (unsigned v = 0; v < values; v++) {
            NEED(4);
            size_t value_length = read_u32(p);
            p += 4;
            NEED(value_length);
            if (out->head.header_count >= MAX_RESPONSE_HEADERS) {
                return false;
            }
            out->headers[out->head.header_count++] = (pamc_header_view) {name, name_length, (const char *) p, value_length};
            p += value_length;
        }
    }
    NEED(4);
    size_t body_length = read_u32(p);
    p += 4;
    NEED(body_length);
    out->part_count = 0;
    out->body_length = 0;
    out->parts_overflow = false;
    if (body_length > 0) {
        out->parts[out->part_count++] = (struct iovec) {(void *) p, body_length};
        out->body_length += body_length;
    }
    p += body_length;
    NEED(4);
    size_t chunks = read_u32(p);
    p += 4;
    if (chunks > 4096) {
        return false;
    }
    for (size_t i = 0; i < chunks; i++) {
        NEED(4);
        size_t chunk_length = read_u32(p);
        p += 4;
        NEED(chunk_length);
        if (chunk_length > 0) {
            if (out->part_count == 64) {
                out->parts_overflow = true;
            } else {
                out->parts[out->part_count++] = (struct iovec) {(void *) p, chunk_length};
            }
            out->body_length += chunk_length;
        }
        p += chunk_length;
    }
#undef NEED
    out->head.headers = out->headers;
    return p == end;
}

/* Joins all body parts into one buffer (used when parts overflow or for streams). */
static char *join_binary_body(const char *payload, size_t length, size_t *joined_length)
{
    decoded_response *decoded = malloc(sizeof *decoded);
    if (decoded == NULL || !decode_binary(payload, length, decoded)) {
        free(decoded);
        return NULL;
    }
    /* walk again to collect every chunk, including the ones beyond 64 parts */
    const unsigned char *p = (const unsigned char *) decoded->parts[0].iov_base;
    (void) p;
    char *buffer = malloc(decoded->body_length + 1);
    if (buffer == NULL) {
        free(decoded);
        return NULL;
    }
    size_t used = 0;
    if (!decoded->parts_overflow) {
        for (int i = 0; i < decoded->part_count; i++) {
            memcpy(buffer + used, decoded->parts[i].iov_base, decoded->parts[i].iov_len);
            used += decoded->parts[i].iov_len;
        }
    } else {
        /* re-decode sequentially: body then every chunk */
        const unsigned char *q = (const unsigned char *) payload + 5;
        unsigned names = read_u16(q + 2);
        q += 4;
        for (unsigned h = 0; h < names; h++) {
            size_t name_length = read_u16(q);
            q += 2 + name_length;
            unsigned values = read_u16(q);
            q += 2;
            for (unsigned v = 0; v < values; v++) {
                q += 4 + read_u32(q);
            }
        }
        size_t body_length = read_u32(q);
        memcpy(buffer + used, q + 4, body_length);
        used += body_length;
        q += 4 + body_length;
        size_t chunks = read_u32(q);
        q += 4;
        for (size_t i = 0; i < chunks; i++) {
            size_t chunk_length = read_u32(q);
            memcpy(buffer + used, q + 4, chunk_length);
            used += chunk_length;
            q += 4 + chunk_length;
        }
    }
    free(decoded);
    *joined_length = used;
    return buffer;
}

/* ---- watchdog: PHP blocked past a request's deadline ---- */

/* After the deadline a suspended request answers its own 504; only PHP code
 * that blocks the loop (sleep(), a call that never returns) is left. */
#define HARD_TIMEOUT_GRACE_MS 100
/* How long PHP code may keep the thread after Pam\Http\RequestTimedOut was
 * thrown (its finally blocks, a rollback) before the fatal error stops it.
 * It counts from the VM taking the interrupt: a native call that outlasts
 * the deadline (a sleep(), a slow query) has not seen the exception yet, and
 * gets it, not the fatal error, when it returns. */
#define INTERRUPT_ESCALATION_MS 1000
/* How often the watchdog looks whether the VM took the interrupt yet. */
#define INTERRUPT_POLL_MS 50

static pthread_mutex_t call_lock = PTHREAD_MUTEX_INITIALIZER;
static struct {
    bool active;
    /* the watchdog answered this call and interrupted PHP */
    bool interrupted;
    /* ... and PHP has not returned since */
    bool overdue;
    /* ... and the VM took the interrupt: escalate_at counts from then */
    bool taken;
    uint64_t deadline;
    uint64_t escalate_at;
    int fd;
    int http_minor;
    char id[48];
} call;
static bool watchdog_running;

static void call_enter(pamc_request *r)
{
    php_request = r;
    if (!watchdog_running) {
        return;
    }
    int fd = -1, minor = -1;
    if (r->transport != NULL && r->responder->watchdog_socket != NULL) {
        fd = r->responder->watchdog_socket(r->transport, &minor);
    }
    pthread_mutex_lock(&call_lock);
    call.active = true;
    call.interrupted = false;
    call.deadline = r->deadline;
    call.fd = fd;
    call.http_minor = minor;
    memcpy(call.id, r->id, r->id_length + 1);
    pthread_mutex_unlock(&call_lock);
}

/* The call's request gave its transport away (fastcgi_finish_request()):
 * the socket now carries what comes next on the connection, so the
 * watchdog must not answer on it. */
static void call_forget_socket(void)
{
    if (!watchdog_running) {
        return;
    }
    pthread_mutex_lock(&call_lock);
    call.fd = -1;
    pthread_mutex_unlock(&call_lock);
}

/* Whether the watchdog answered this call with its 504 and interrupted PHP. */
static bool call_exit(void)
{
    php_request = NULL;
    pamc_request_notice_retire();
    if (queue_head != NULL && !queue_scheduled && running_requests < limits.max_concurrent_requests
        && pamc_defer(start_queued, NULL)) {
        /* a request that arrived while PHP sent a response early (send_response_now()) */
        queue_scheduled = true;
    }
    if (!watchdog_running) {
        return false;
    }
    /* waits while the watchdog writes to this call's socket */
    pthread_mutex_lock(&call_lock);
    bool interrupted = call.interrupted;
    bool taken = pam_php_interrupt_taken() != 0;
    call.active = false;
    call.interrupted = false;
    call.overdue = false;
    call.taken = false;
    /* the watchdog interrupts only while the call runs (under this lock): one
     * the VM did not take before PHP returned must not stop the next call */
    pam_php_forget_interrupt();
    pthread_mutex_unlock(&call_lock);
    /* Pam\Http\RequestTimedOut was thrown into PHP code, at whatever point
     * it ran: in a cleanup, a catch (\Throwable) or a finally block, which it
     * cut short. Nothing tells what that skipped (a rollback, a logout, a
     * framework's reset), even when the application caught the exception
     * and answered: the engine runs no more PHP, as after a bailout, and the
     * requests the worker holds get 503 with Retry-After (ADR 0019). A deadline that passed while PHP sat in a
     * native call it then left without an interrupt check skipped nothing. */
    if (taken && !engine_failed) {
        engine_failed = true;
        engine_failed_message = PAMC_ENGINE_TIMED_OUT_MESSAGE;
    }
    return interrupted;
}

static uint64_t monotonic_ms(void)
{
    struct timespec ts;
    clock_gettime(CLOCK_MONOTONIC, &ts);
    return (uint64_t) ts.tv_sec * 1000u + (uint64_t) ts.tv_nsec / 1000000u;
}

static void write_gateway_timeout(int fd, int minor)
{
    static const char body[] = "{\"error\":\"Gateway Timeout\",\"message\":\"request execution exceeded its timeout\"}";
    char response[320];
    int n = snprintf(response, sizeof response,
                     "HTTP/1.%d 504 Gateway Timeout\r\ncontent-type: application/json; charset=utf-8\r\n"
                     "connection: close\r\ncontent-length: %zu\r\n\r\n%s",
                     minor, sizeof body - 1, body);
    for (int written = 0; written < n;) {
        ssize_t sent = send(fd, response + written, (size_t) (n - written), MSG_NOSIGNAL);
        if (sent <= 0) {
            break;
        }
        written += (int) sent;
    }
}

/* Sleeps until the running call's deadline (a call that starts later has a
 * later one): one wake-up per timeout period, nothing per request. Only while
 * PHP sits in a native call past a deadline does it look every
 * INTERRUPT_POLL_MS whether the VM took the interrupt. */
static void *watchdog_main(void *data)
{
    (void) data;
    pthread_mutex_lock(&call_lock);
    for (;;) {
        uint64_t now = monotonic_ms();
        if (call.active && now >= call.deadline + HARD_TIMEOUT_GRACE_MS) {
            /* the lock is held: the PHP call has not returned, so its
             * connection (owned by the blocked loop thread) is still open */
            call.active = false;
            if (call.fd >= 0) {
                if (call.http_minor >= 0) {
                    write_gateway_timeout(call.fd, call.http_minor);
                }
                shutdown(call.fd, SHUT_RDWR);
            }
            pamc_log_line("error", "php_request_timeout",
                          (pamc_log_field[]) {PAMC_LOG_TEXT("requestId", call.id),
                                              PAMC_LOG_NUMBER("timeoutMs", limits.timeout_ms)},
                          2, "a request exceeded its hard deadline; answered 504 and recycling this worker");
            /* Siblings stop handing connections to a worker whose loop is
             * stuck in PHP: with keep-alive clients, a replacement holding
             * more connections passed new ones here, where nothing would
             * serve them. The worker drains once PHP returns; a supervisor
             * replaces it. */
            pamc_balance_stop_taking();
            pamc_server_request_drain();
            /* PHP code that keeps the loop thread (a CPU loop, a retry loop
             * around sleeps) throws Pam\Http\RequestTimedOut at the VM's next
             * interrupt check, so its finally blocks run and the engine stays
             * fit: the loop serves the requests this worker already holds
             * while it drains, instead of the master killing it with them
             * after --graceful-timeout. */
            pam_php_interrupt_request((unsigned long long) limits.timeout_ms, PAM_INTERRUPT_THROW);
            call.interrupted = true;
            call.overdue = true;
            call.taken = false;
            continue;
        }
        if (call.overdue && !call.taken && pam_php_interrupt_taken()) {
            /* PHP code runs again: the exception is thrown (or another one
             * unwinds the request), and its cleanup has the grace period */
            call.taken = true;
            call.escalate_at = now + INTERRUPT_ESCALATION_MS;
        }
        if (call.overdue && call.taken && now >= call.escalate_at) {
            /* the exception was swallowed (a catch (\Throwable) in the loop):
             * stop it with a fatal error, as under max_execution_time; the
             * worker then runs no more PHP */
            call.overdue = false;
            pamc_log_line("error", "php_request_timeout_ignored",
                          (pamc_log_field[]) {PAMC_LOG_TEXT("requestId", call.id),
                                              PAMC_LOG_NUMBER("timeoutMs", limits.timeout_ms)},
                          2, "PHP kept running after Pam\\Http\\RequestTimedOut; stopping it with a fatal error");
            pam_php_interrupt_request((unsigned long long) limits.timeout_ms, PAM_INTERRUPT_FATAL);
            continue;
        }
        uint64_t until = call.active    ? call.deadline + HARD_TIMEOUT_GRACE_MS
                         : call.overdue ? (call.taken ? call.escalate_at : now + INTERRUPT_POLL_MS)
                                        : now + (limits.timeout_ms > 50 ? limits.timeout_ms : 50) + HARD_TIMEOUT_GRACE_MS;
        pthread_mutex_unlock(&call_lock);
        uint64_t sleep_ms = until > now ? until - now : 1;
        struct timespec pause = {(time_t) (sleep_ms / 1000), (long) (sleep_ms % 1000) * 1000000L};
        while (nanosleep(&pause, &pause) != 0) {
        }
        pthread_mutex_lock(&call_lock);
    }
    return NULL;
}

void pamc_request_start_watchdog(void)
{
    if (watchdog_running) {
        return;
    }
    sigset_t all, previous;
    sigfillset(&all);
    pthread_sigmask(SIG_SETMASK, &all, &previous); /* signals stay with the loop thread */
    pthread_attr_t attributes;
    pthread_attr_init(&attributes);
    pthread_attr_setstacksize(&attributes, 64 * 1024);
    pthread_attr_setdetachstate(&attributes, PTHREAD_CREATE_DETACHED);
    pthread_t thread;
    watchdog_running = pthread_create(&thread, &attributes, watchdog_main, NULL) == 0;
    pthread_attr_destroy(&attributes);
    pthread_sigmask(SIG_SETMASK, &previous, NULL);
    if (!watchdog_running) {
        fprintf(stderr, "pam: cannot start the request watchdog\n");
    }
}

/* ---- parking ---- */

static void handle_output(pamc_request *r, char *payload, size_t length);
static void resume_detached(pamc_request *r);

void pamc_request_resume_json(pamc_request *r, const char *result)
{
    if (r->finished) {
        return;
    }
    unpark(r);
    pamc_clock_update();
    if (pamc_now_ms() >= r->deadline) {
        fail(r, 504, "request execution exceeded its timeout");
        return;
    }
    if (refuse_after_bailout(r)) {
        return;
    }
    if (pamc_request_retiring()) {
        /* what it waited for may be another request's half-read exchange */
        fail(r, 503, PAMC_RETIRED_MESSAGE);
        return;
    }
    char *output = NULL;
    size_t output_length = 0;
    call_enter(r);
    int status = pam_php_resume_http(r->id, r->id_length, r->body, r->body_length, result, strlen(result), &output, &output_length);
    bool interrupted = call_exit();
    pamc_hook_after_php();
    if (status != 0 || output == NULL) {
        free(output);
        check_engine();
        pamc_clock_update();
        bool late = interrupted || pamc_now_ms() >= r->deadline; /* the watchdog's interrupt stopped it */
        finish(r);
        if (r->transport != NULL) {
            r->responder->fail(r->transport, r->streaming ? 0 : late ? 504 : 500,
                               late ? "request execution exceeded its timeout" : "PHP resume failed");
        }
        return;
    }
    if (interrupted) {
        free(output);
        answer_interrupted(r);
        return;
    }
    handle_output(r, output, output_length);
}

static void on_park_timer(pamc_timer *timer)
{
    pamc_request *r = timer->data;
    if (r->park == PARK_QUEUED) {
        fail(r, 503, "worker concurrent request limit reached");
        return;
    }
    if (r->park == PARK_BUDGET) {
        fail(r, 503, "worker request body budget exhausted");
        return;
    }
    if (r->park == PARK_HELD) {
        /* src/server.rs: a collapsed miss waits at most the request timeout, then runs */
        void (*ended)(void *) = r->on_end;
        r->on_end = NULL;
        if (ended != NULL) {
            ended(r->on_end_data); /* the module lets go of it */
        }
        pamc_request_run_held(r);
        return;
    }
    if (pamc_now_ms() >= r->deadline) {
        fail(r, 504, "request execution exceeded its timeout");
        return;
    }
    switch (r->park) {
    case PARK_TIMER:
        pamc_request_resume_json(r, "null");
        break;
    case PARK_STREAM:
        pamc_request_resume_json(r, "{\"timedOut\":true}");
        break;
    case PARK_OPERATION:
        pamc_request_resume_json(r, "{\"error\":\"native operation timed out\"}");
        break;
    default:
        break;
    }
}

/* delay_micros is relative to when PHP suspended, which can be long after
 * the loop last read the clock: arm from a fresh reading */
static void arm_timer(pamc_request *r, uint64_t delay_micros)
{
    uint64_t at = pamc_clock_after_us(delay_micros);
    pamc_timer_start(&r->timer, at < r->deadline ? at : r->deadline);
}

static void on_parked_fd(pamc_watch *watch, uint32_t events)
{
    pamc_request *r = watch->data;
    if (r->park == PARK_STREAM) {
        pamc_request_resume_json(r, "{\"timedOut\":false}");
    }
}

static void park_stream(pamc_request *r, const int *reads, int read_count, const int *writes, int write_count, uint64_t delay)
{
    struct pollfd fds[MAX_PARKED_FDS];
    int count = 0;
    for (int i = 0; i < read_count && count < MAX_PARKED_FDS; i++) {
        fds[count++] = (struct pollfd) {.fd = reads[i], .events = POLLIN};
    }
    for (int i = 0; i < write_count && count < MAX_PARKED_FDS; i++) {
        fds[count++] = (struct pollfd) {.fd = writes[i], .events = POLLOUT};
    }
    if (count == 0) {
        fail(r, 500, "PHP stream operation contains no file descriptors");
        return;
    }
    r->park = PARK_STREAM;
    if (poll(fds, (nfds_t) count, 0) > 0) {
        pamc_request_resume_json(r, "{\"timedOut\":false}");
        return;
    }
    if (delay == 0) {
        pamc_request_resume_json(r, "{\"timedOut\":true}");
        return;
    }
    for (int i = 0; i < count; i++) {
        pamc_watch *w = &r->parked[i];
        pamc_watch_init(w, fds[i].fd, on_parked_fd, r);
        w->oneshot = true;
        if (pamc_watch_set(w, fds[i].events == POLLIN ? PAMC_READ : PAMC_WRITE) != 0) {
            r->parked_count = i;
            fail(r, 500, "cannot watch a PHP stream");
            return;
        }
    }
    r->parked_count = count;
    arm_timer(r, delay);
}

static void resume_after_drain(void *data)
{
    pamc_request *r = data;
    r->refs--;
    r->drain_scheduled = false;
    if (r->finished) {
        if (r->refs == 0) {
            pamc_release_later(release_request, r);
        }
        return;
    }
    if (r->park == PARK_DRAIN) {
        pamc_request_resume_json(r, "null");
    }
}

void pamc_request_drained(pamc_request *r)
{
    if (r != NULL && !r->finished && r->park == PARK_DRAIN && !r->drain_scheduled) {
        /* never resume PHP from inside the transport's write path */
        r->refs++;
        r->drain_scheduled = true;
        if (!pamc_defer(resume_after_drain, r)) {
            r->refs--;
            r->drain_scheduled = false;
        }
    }
}

/* Cancels a request PHP runs (its finally blocks, destructors, the reset of
 * the superglobals) and ends it. Never inside a PHP call: see defer_end(). */
static void cancel_and_finish(pamc_request *r, bool disconnect)
{
    if (r->park != PARK_QUEUED && r->park != PARK_BUDGET && !engine_unusable()) {
        pam_php_cancel_http(r->id, r->id_length);
        pamc_hook_after_php();
        if (disconnect) {
            disconnect_cancellations++;
        }
        check_engine();
    }
    finish(r);
}

static void end_after_call(void *data)
{
    pamc_request *r = data;
    r->refs--;
    r->end_scheduled = false;
    if (r->finished) {
        if (r->refs == 0) {
            pamc_release_later(release_request, r);
        }
        return;
    }
    cancel_and_finish(r, r->end_disconnect);
}

/*
 * A request that loses its transport while a PHP call runs: the call wrote
 * a response from PHP's stack (fastcgi_finish_request(), send_response_now())
 * and the write closed a connection, which abandons the other requests on
 * it (an HTTP/2 or HTTP/3 stream). Cancelling one now would run its PHP
 * nested in the call: its cleanup under the call's INI and output capture,
 * the reset of the superglobals the call still uses, and a nested
 * zend_first_try that drops the call's bailout address (a later fatal error
 * kills the worker). It loses its transport now and is cancelled from the
 * loop, after the call. Should the loop not take the task (no memory), it
 * runs on without a transport until it ends or its deadline fails it.
 */
static bool defer_end(pamc_request *r, bool disconnect)
{
    r->transport = NULL;
    r->end_disconnect = r->end_disconnect || disconnect;
    if (r->end_scheduled) {
        return true;
    }
    r->refs++;
    r->end_scheduled = true;
    if (!pamc_defer(end_after_call, r)) {
        r->refs--;
        r->end_scheduled = false;
        return false;
    }
    return true;
}

bool pamc_request_php_running(void)
{
    return php_request != NULL;
}

void pamc_request_abandon(pamc_request *r)
{
    if (r == NULL || r->finished) {
        return;
    }
    r->transport = NULL;
    if (r->park == PARK_HELD) {
        end_request(r, false); /* PHP never saw it */
        return;
    }
    if (php_request != NULL && r->park != PARK_QUEUED && r->park != PARK_BUDGET) {
        defer_end(r, true);
        return;
    }
    cancel_and_finish(r, true);
}

uint64_t pamc_request_disconnect_cancellations(void)
{
    return disconnect_cancellations;
}

void pamc_request_on_end(pamc_request *r, void (*ended)(void *data), void *data)
{
    r->on_end = ended;
    r->on_end_data = data;
}

const pamc_request_input *pamc_request_held_input(const pamc_request *r)
{
    return r->park == PARK_HELD && !r->finished ? r->origin : NULL;
}

static bool queue_request(pamc_request *r, const pamc_request_input *in);
static void start_request(pamc_request *r, const pamc_request_input *in, pamc_request_input *scratch);

/* A held request runs like a new one: it takes a request slot (or waits for
 * one) and body budget only now, with a fresh timeout. */
void pamc_request_run_held(pamc_request *r)
{
    if (r->finished || r->park != PARK_HELD) {
        return;
    }
    pamc_timer_stop(&r->timer);
    r->park = PARK_NONE;
    r->on_end = NULL;
    if (!pamc_request_slot_try()) {
        if (!queue_request(r, r->origin)) {
            fail(r, 503, "server is out of memory");
        }
        return;
    }
    start_request(r, r->origin, (pamc_request_input *) r->origin);
}

bool pamc_request_take_held(pamc_request *r, const pamc_responder **responder, void **transport)
{
    if (r->finished || r->park != PARK_HELD || r->transport == NULL) {
        return false;
    }
    *responder = r->responder;
    *transport = r->transport;
    r->on_end = NULL;
    end_request(r, false);
    return true;
}

/* ---- streamed responses ---- */

typedef struct grow_buffer {
    char *data;
    size_t length, capacity;
    bool failed;
} grow_buffer;

static void grow_append(grow_buffer *b, const void *bytes, size_t length)
{
    if (b->failed || length == 0) {
        return;
    }
    if (b->length + length > b->capacity) {
        size_t next = (b->length + length) * 2 + 64;
        char *grown = realloc(b->data, next);
        if (grown == NULL) {
            b->failed = true;
            return;
        }
        b->data = grown;
        b->capacity = next;
    }
    memcpy(b->data + b->length, bytes, length);
    b->length += length;
}

static void json_body_parts(grow_buffer *b, const jnode *body, const jnode *chunks)
{
    if (body != NULL && body->type == J_STRING) {
        grow_append(b, body->string, body->length);
    }
    if (chunks != NULL && chunks->type == J_ARRAY) {
        for (const jnode *chunk = chunks->first; chunk != NULL; chunk = chunk->next) {
            if (chunk->type == J_STRING) {
                grow_append(b, chunk->string, chunk->length);
            }
        }
    }
}

/* Head of a JSON response: {"status":200,"headers":{"name":["v"]}} (or [] when empty). */
static bool json_head(const jnode *response, pamc_response_head *head, pamc_header_view *views)
{
    head->status = (int) jnode_int(jobj_get(response, "status"), 200);
    head->header_count = 0;
    head->has_content_length = false;
    head->headers = views;
    const jnode *headers = jobj_get(response, "headers");
    if (headers == NULL || headers->type != J_OBJECT) {
        return true;
    }
    for (const jnode *h = headers->first; h != NULL; h = h->next) {
        if (header_named(h->key, h->key_length, "content-length")) {
            head->has_content_length = true;
        }
        const jnode *value = h->type == J_ARRAY ? h->first : h;
        for (; value != NULL; value = h->type == J_ARRAY ? value->next : NULL) {
            if (value->type != J_STRING) {
                continue;
            }
            if (head->header_count >= MAX_RESPONSE_HEADERS) {
                return false;
            }
            views[head->header_count++] = (pamc_header_view) {h->key, h->key_length, value->string, value->length};
        }
    }
    return true;
}

static void send_stream_data(pamc_request *r, grow_buffer *data)
{
    if (data->failed) {
        free(data->data);
        fail(r, 500, "server is out of memory");
        return;
    }
    if (data->length == 0) {
        free(data->data);
        return;
    }
    r->streamed_bytes += data->length;
    if (r->streamed_bytes > limits.max_response_bytes) {
        free(data->data);
        fail(r, 500, "response exceeds the configured size limit");
        return;
    }
    /* read the transport once: stream_data() can close the connection, which
     * abandons this request and clears r->transport after it took the buffer */
    void *transport = r->transport;
    if (transport == NULL) {
        free(data->data);
        fail(r, 500, "streaming response could not be written");
        return;
    }
    /* stream_data() owns the bytes even when it fails (it may abandon the request while writing) */
    if (!r->responder->stream_data(transport, data->data, data->length)) {
        fail(r, 500, "streaming response could not be written");
    }
}

static void end_stream(pamc_request *r)
{
    void *transport = r->transport;
    finish(r);
    if (transport != NULL) {
        r->responder->stream_end(transport);
    }
}

static void handle_chunk(pamc_request *r, const jnode *operation)
{
    grow_buffer data = {0};
    const jnode *response = NULL;
    if (!r->streaming) {
        response = jobj_get(operation, "response");
        if (response == NULL) {
            fail(r, 500, "streaming response has no HTTP metadata");
            return;
        }
        json_body_parts(&data, jobj_get(response, "body"), jobj_get(response, "chunks"));
    }
    const jnode *chunk = jobj_get(operation, "chunk");
    if (chunk != NULL && chunk->type == J_STRING && chunk->length > 0) {
        size_t capacity = chunk->length / 4 * 3 + 3;
        /* the decoded size (padding excluded) is what the limit bounds */
        size_t padding = chunk->length >= 2 && chunk->string[chunk->length - 1] == '='
                             ? (chunk->string[chunk->length - 2] == '=' ? 2 : 1)
                             : 0;
        if (chunk->length / 4 * 3 - (chunk->length % 4 == 0 ? padding : 0) > limits.max_response_chunk_bytes) {
            free(data.data);
            /* before the head is out this is still a 500 */
            fail(r, 500, "streaming response chunk exceeds the configured limit");
            return;
        }
        if (data.capacity < data.length + capacity) {
            char *grown = realloc(data.data, data.length + capacity);
            if (grown == NULL) {
                free(data.data);
                fail(r, 500, "server is out of memory");
                return;
            }
            data.data = grown;
            data.capacity = data.length + capacity;
        }
        size_t decoded = 0;
        if (!base64_decode(chunk->string, chunk->length, (unsigned char *) data.data + data.length, &decoded)) {
            free(data.data);
            fail(r, 500, "streaming response chunk is invalid");
            return;
        }
        data.length += decoded;
    }
    if (response != NULL) {
        pamc_header_view views[MAX_RESPONSE_HEADERS];
        pamc_response_head head;
        if (!json_head(response, &head, views)) {
            free(data.data);
            fail(r, 500, "streaming response has no HTTP metadata");
            return;
        }
        if (data.length > limits.max_response_bytes) {
            free(data.data);
            fail(r, 500, "response exceeds the configured size limit");
            return;
        }
        if (r->transport == NULL || !r->responder->stream_start(r->transport, &head)) {
            free(data.data);
            fail(r, 500, "streaming response could not start");
            return;
        }
        r->streaming = true;
    }
    r->park = PARK_DRAIN;
    /* a client that stops reading must not hold the Fiber past the deadline */
    arm_timer(r, UINT64_MAX);
    send_stream_data(r, &data);
    /* the transport calls pamc_request_drained() once the bytes are written */
}

static void handle_json(pamc_request *r, char *payload, size_t length)
{
    jdoc doc;
    bool parsed = jdoc_parse(&doc, payload, length);
    free(payload);
    if (!parsed) {
        fail(r, 500, "invalid PHP dispatch envelope");
        return;
    }
    int64_t state = jnode_int(jobj_get(doc.root, "state"), 0);
    if (state == 1 && r->detached) {
        jdoc_free(&doc);
        finish(r);
        return;
    }
    if (state == 1) {
        const jnode *response = jobj_get(doc.root, "response");
        grow_buffer body = {0};
        if (response == NULL) {
            jdoc_free(&doc);
            fail(r, 500, "PHP dispatch completed without a response");
            return;
        }
        json_body_parts(&body, jobj_get(response, "body"), jobj_get(response, "chunks"));
        if (r->streaming) {
            jdoc_free(&doc);
            send_stream_data(r, &body);
            if (!r->finished) {
                end_stream(r);
            }
            return;
        }
        pamc_header_view views[MAX_RESPONSE_HEADERS];
        pamc_response_head head;
        if (body.failed || !json_head(response, &head, views)) {
            free(body.data);
            jdoc_free(&doc);
            fail(r, 500, "invalid PHP response");
            return;
        }
        struct iovec part = {body.data, body.length};
        void *transport = r->transport;
        finish(r);
        if (transport != NULL) {
            r->responder->respond(transport, &head, &part, body.length > 0 ? 1 : 0, body.length, body.data);
        } else {
            free(body.data);
        }
        jdoc_free(&doc);
        return;
    }
    const jnode *operation = jobj_get(doc.root, "operation");
    if (state != 2 || operation == NULL) {
        jdoc_free(&doc);
        fail(r, 500, "suspended PHP dispatch has no operation");
        return;
    }
    int kind = (int) jnode_int(jobj_get(operation, "kind"), 0);
    int64_t delay_value = jnode_int(jobj_get(operation, "delayMicros"), 0);
    uint64_t delay = delay_value < 0 ? 0 : (uint64_t) delay_value;
    switch (kind) {
    case 1:
        r->park = PARK_TIMER;
        arm_timer(r, delay);
        break;
    case 2: {
        int reads[MAX_PARKED_FDS], writes[MAX_PARKED_FDS];
        int read_count = 0, write_count = 0;
        const jnode *list = jobj_get(operation, "readFileDescriptors");
        for (const jnode *fd = list != NULL && list->type == J_ARRAY ? list->first : NULL;
             fd != NULL && read_count < MAX_PARKED_FDS; fd = fd->next) {
            reads[read_count++] = (int) jnode_int(fd, -1);
        }
        list = jobj_get(operation, "writeFileDescriptors");
        for (const jnode *fd = list != NULL && list->type == J_ARRAY ? list->first : NULL;
             fd != NULL && read_count + write_count < MAX_PARKED_FDS; fd = fd->next) {
            writes[write_count++] = (int) jnode_int(fd, -1);
        }
        park_stream(r, reads, read_count, writes, write_count, delay);
        break;
    }
    case 8:
        if (r->detached) {
            /* the runtime drops chunks after fastcgi_finish_request() */
            resume_detached(r);
            break;
        }
        handle_chunk(r, operation);
        break;
    case 3: case 4: case 5: case 6: case 7: {
        r->park = PARK_OPERATION;
        uint64_t remaining = r->deadline > pamc_now_ms() ? r->deadline - pamc_now_ms() : 0;
        /* a process reports its own timeout (kind 2) after SIGTERM, its grace and SIGKILL:
         * 250 ms of slack past the default 100 ms grace, like Rust, plus any longer grace */
        uint64_t slack = 0;
        if (kind == 6) {
            uint64_t grace = pamc_ops_process_grace_ms(operation);
            slack = 250000 + (grace > 100 ? (grace - 100) * 1000 : 0);
        }
        arm_timer(r, delay + slack);
        pamc_ops_start(r, kind, operation, remaining);
        break;
    }
    default:
        pamc_request_resume_json(r, "{\"error\":\"unknown async operation\"}");
        break;
    }
    jdoc_free(&doc);
}

/*
 * fastcgi_finish_request(): the request keeps PHP running (and its slot, its
 * body budget, its deadline) but no longer has a transport, which reuses
 * the connection's buffers for what comes next on it. What PHP may still
 * read is copied off it first: the body (php://input, on every resume) and
 * the streamed upload (the files in $_FILES, deleted at end_request()).
 */
static bool detach(pamc_request *r)
{
    if (r->body_length > 0 && r->owned_body == NULL) {
        char *copy = malloc(r->body_length);
        if (copy == NULL) {
            return false;
        }
        memcpy(copy, r->body, r->body_length);
        r->owned_body = copy;
        r->body = copy;
    }
    if (r->transport != NULL && r->responder->take_upload != NULL) {
        r->upload = r->responder->take_upload(r->transport);
    }
    r->detached = true;
    r->transport = NULL;
    return true;
}

/* The response of a detached request is out: PHP continues outside the
 * transport's write path, as after a drained chunk. */
static void resume_detached(pamc_request *r)
{
    r->park = PARK_DRAIN;
    arm_timer(r, UINT64_MAX); /* the deadline still bounds the request */
    pamc_request_drained(r);
}

/* Hands a decoded response to the transport, which owns `payload` (or the
 * joined body) from here on; `decoded` is freed. `flush`: write it out now
 * (fastcgi_finish_request(): PHP keeps the loop thread afterwards). */
static void respond_decoded(pamc_request *r, void *transport, decoded_response *decoded, char *payload, size_t length,
                            bool flush)
{
    if (decoded->parts_overflow) {
        size_t joined_length = 0;
        char *joined = join_binary_body(payload, length, &joined_length);
        if (joined == NULL) {
            free(decoded);
            free(payload);
            r->responder->fail(transport, 500, "server is out of memory");
            return;
        }
        /* header views still point into payload: keep it until respond() returns */
        struct iovec part = {joined, joined_length};
        r->responder->respond(transport, &decoded->head, &part, joined_length > 0 ? 1 : 0, joined_length, joined);
        free(payload);
    } else {
        r->responder->respond(transport, &decoded->head, decoded->parts, decoded->part_count, decoded->body_length, payload);
    }
    free(decoded);
    if (flush && r->responder->flush != NULL) {
        r->responder->flush(transport);
    }
}

/* A complete response from PHP ("\x89PAM\x01", or "\x89PAM\x03" for
 * fastcgi_finish_request(), `detaching`): sent, then the request ends or,
 * detaching, goes on without its transport. */
static void deliver(pamc_request *r, char *payload, size_t length, bool detaching)
{
    if (r->detached) {
        /* the client has its response: what PHP produced later is dropped */
        free(payload);
        if (detaching) {
            resume_detached(r);
        } else {
            finish(r);
        }
        return;
    }
    if (r->streaming) {
        size_t joined_length = 0;
        char *joined = join_binary_body(payload, length, &joined_length);
        free(payload);
        if (joined == NULL) {
            fail(r, 500, "invalid response from PHP");
            return;
        }
        grow_buffer data = {.data = joined, .length = joined_length, .capacity = joined_length};
        send_stream_data(r, &data);
        if (r->finished) {
            return;
        }
        if (!detaching) {
            end_stream(r);
            return;
        }
        void *transport = r->transport;
        if (!detach(r)) {
            fail(r, 500, "server is out of memory");
            return;
        }
        r->responder->stream_end(transport);
        if (r->responder->flush != NULL) {
            r->responder->flush(transport);
        }
        resume_detached(r);
        return;
    }
    decoded_response *decoded = malloc(sizeof *decoded);
    if (decoded == NULL || !decode_binary(payload, length, decoded)) {
        free(decoded);
        free(payload);
        fail(r, 500, "invalid response from PHP");
        return;
    }
    if (decoded->body_length > limits.max_response_bytes) {
        free(decoded);
        free(payload);
        fail(r, 500, "response exceeds the configured size limit");
        return;
    }
    void *transport = r->transport;
    if (detaching) {
        if (!detach(r)) {
            free(decoded);
            free(payload);
            fail(r, 500, "server is out of memory");
            return;
        }
    } else {
        finish(r);
    }
    if (transport == NULL) {
        free(decoded);
        free(payload);
        return;
    }
    respond_decoded(r, transport, decoded, payload, length, detaching);
    if (detaching) {
        resume_detached(r);
    }
}

/*
 * fastcgi_finish_request() in a native handler, from PHP (the runtime's
 * pam_native_response_end()): the response goes out now and PHP keeps
 * running in the same call, as under PHP-FPM, instead of suspending its
 * Fiber for deliver() and resuming one loop turn later. What PHP returns
 * afterwards is dropped, as for a detached request. `id`: the request's
 * dispatch id, which must be the request of the running call, so PHP code
 * of another request (a callback an event loop runs in this call) never
 * answers on this transport. `encoded`: the response, as after
 * "\x89PAM\x01". Returns 0, with nothing sent, when the id is another
 * request's, or the request already streams, has no transport, or the
 * response does not decode or exceeds the size limit: the runtime then
 * suspends as before, and deliver() answers with the error.
 */
static int send_response_now(const char *id, size_t id_length, const char *encoded, size_t length)
{
    pamc_request *r = php_request;
    if (r == NULL || id_length != r->id_length || memcmp(id, r->id, id_length) != 0) {
        return 0;
    }
    if (r->finished || r->detached || r->streaming || r->transport == NULL || length > SIZE_MAX - 5) {
        return 0;
    }
    char *payload = malloc(length + 5);
    decoded_response *decoded = malloc(sizeof *decoded);
    if (payload == NULL || decoded == NULL) {
        free(payload);
        free(decoded);
        return 0;
    }
    memcpy(payload, "\x89PAM\x01", 5);
    memcpy(payload + 5, encoded, length);
    if (!decode_binary(payload, length + 5, decoded) || decoded->body_length > limits.max_response_bytes) {
        free(decoded);
        free(payload);
        return 0;
    }
    void *transport = r->transport;
    if (!detach(r)) {
        free(decoded);
        free(payload);
        return 0;
    }
    call_forget_socket();
    respond_decoded(r, transport, decoded, payload, length + 5, true);
    return 1;
}

/* "\x89PAM\x04": the handler failed after the response started. Its status
 * and part of its body are out, so the only honest end is an abort: the
 * transport closes the HTTP/1 connection without the last chunk, or resets
 * the HTTP/2 or HTTP/3 stream (INTERNAL_ERROR), as for a stream that cannot
 * go on. PHP logged the error; the worker serves on. */
static void abort_response(pamc_request *r, char *payload)
{
    free(payload);
    if (r->detached || !r->streaming) {
        if (r->detached) {
            finish(r); /* fastcgi_finish_request() already completed it */
        } else {
            fail(r, 500, "the request failed"); /* before its first byte went out */
        }
        return;
    }
    void *transport = r->transport;
    finish(r);
    if (transport != NULL) {
        r->responder->fail(transport, 0, "the response failed after it started");
    }
}

static void handle_output(pamc_request *r, char *payload, size_t length)
{
    if (length == 5 && memcmp(payload, "\x89PAM\x04", 5) == 0) {
        abort_response(r, payload);
        return;
    }
    if (length >= 5 && memcmp(payload, "\x89PAM\x01", 5) == 0) {
        deliver(r, payload, length, false);
        return;
    }
    if (length >= 5 && memcmp(payload, "\x89PAM\x03", 5) == 0) {
        deliver(r, payload, length, true);
        return;
    }
    if (length == 18 && memcmp(payload, "\x89PAM\x02", 5) == 0) {
        const unsigned char *p = (const unsigned char *) payload + 5;
        int interest = p[0];
        uint32_t fd;
        uint64_t delay;
        memcpy(&fd, p + 1, 4);
        memcpy(&delay, p + 5, 8);
        free(payload);
        int fds[1] = {(int) fd};
        if (interest == 1) {
            park_stream(r, fds, 1, NULL, 0, delay);
        } else {
            park_stream(r, NULL, 0, fds, 1, delay);
        }
        return;
    }
    handle_json(r, payload, length);
}

/* ---- dispatch ---- */

static char *encode_headers(const pamc_header_view *headers, size_t count, size_t *encoded_length)
{
    size_t capacity = 4;
    for (size_t i = 0; i < count; i++) {
        capacity += 12 + headers[i].name_length + headers[i].value_length;
    }
    char *out = malloc(capacity);
    unsigned char *done = calloc(count + 1, 1);
    if (out == NULL || done == NULL) {
        free(out);
        free(done);
        return NULL;
    }
    size_t used = 4;
    uint32_t names = 0;
    for (size_t i = 0; i < count; i++) {
        if (done[i]) {
            continue;
        }
        uint32_t name_length = (uint32_t) headers[i].name_length;
        memcpy(out + used, &name_length, 4);
        memcpy(out + used + 4, headers[i].name, name_length);
        used += 4 + name_length;
        size_t count_offset = used;
        used += 4;
        uint32_t values = 0;
        for (size_t j = i; j < count; j++) {
            if (done[j] || headers[j].name_length != name_length || memcmp(headers[j].name, headers[i].name, name_length) != 0) {
                continue;
            }
            done[j] = 1;
            uint32_t value_length = (uint32_t) headers[j].value_length;
            memcpy(out + used, &value_length, 4);
            memcpy(out + used + 4, headers[j].value, value_length);
            used += 4 + value_length;
            values++;
        }
        memcpy(out + count_offset, &values, 4);
        names++;
    }
    free(done);
    memcpy(out, &names, 4);
    *encoded_length = used;
    return out;
}

static bool valid_request_id(const char *value, size_t length)
{
    if (length == 0 || length > 128) {
        return false;
    }
    for (size_t i = 0; i < length; i++) {
        char c = value[i];
        if (!((c >= 'a' && c <= 'z') || (c >= 'A' && c <= 'Z') || (c >= '0' && c <= '9') || c == '-' || c == '_' || c == '.' || c == ':')) {
            return false;
        }
    }
    return true;
}

void pamc_request_identify(pamc_request_input *in)
{
    const char *public_id = NULL, *incoming_trace = NULL;
    size_t public_id_length = 0, incoming_trace_length = 0;
    for (size_t i = 0; i < in->header_count; i++) {
        const pamc_header_view *h = &in->headers[i];
        if (h->name_length == 12 && memcmp(h->name, "x-request-id", 12) == 0 && valid_request_id(h->value, h->value_length)) {
            public_id = h->value;
            public_id_length = h->value_length;
        } else if (h->name_length == 11 && memcmp(h->name, "traceparent", 11) == 0) {
            incoming_trace = h->value;
            incoming_trace_length = h->value_length;
        }
    }
    size_t own_length = pamc_request_new_id(in->request_id, sizeof in->request_id);
    (void) own_length;
    if (public_id != NULL) {
        memcpy(in->request_id, public_id, public_id_length);
        in->request_id[public_id_length] = '\0';
    }
    pamc_traceparent_make(in->traceparent, sizeof in->traceparent, incoming_trace, incoming_trace_length);
}

const char *pamc_status_reason(int status)
{
    switch (status) {
    case 400: return "Bad Request";
    case 401: return "Unauthorized";
    case 403: return "Forbidden";
    case 404: return "Not Found";
    case 405: return "Method Not Allowed";
    case 408: return "Request Timeout";
    case 413: return "Payload Too Large";
    case 414: return "URI Too Long";
    case 429: return "Too Many Requests";
    case 431: return "Request Header Fields Too Large";
    case 500: return "Internal Server Error";
    case 501: return "Not Implemented";
    case 502: return "Bad Gateway";
    case 503: return "Service Unavailable";
    case 504: return "Gateway Timeout";
    default: return "Request rejected";
    }
}

static void json_append_string(char *out, size_t size, size_t *at, const char *text)
{
    static const char hex[] = "0123456789abcdef";
    if (*at < size) {
        out[(*at)++] = '"';
    }
    for (const unsigned char *p = (const unsigned char *) text; *p != '\0' && *at + 7 < size; p++) {
        if (*p == '"' || *p == '\\') {
            out[(*at)++] = '\\';
            out[(*at)++] = (char) *p;
        } else if (*p < 0x20) {
            out[(*at)++] = '\\';
            out[(*at)++] = 'u';
            out[(*at)++] = '0';
            out[(*at)++] = '0';
            out[(*at)++] = hex[*p >> 4];
            out[(*at)++] = hex[*p & 15];
        } else {
            out[(*at)++] = (char) *p;
        }
    }
    if (*at < size) {
        out[(*at)++] = '"';
    }
}

void pamc_error_reply_build(int status, const char *message, pamc_error_reply *out)
{
    *out = (pamc_error_reply) {.status = status, .content_type = "application/json; charset=utf-8"};
    char text[640];
    size_t at = 0;
    if (status == 500) {
        /* internal_error(): the details stay in the server log */
        at = (size_t) snprintf(text, sizeof text, "%s",
                               "{\"error\":\"Internal Server Error\",\"message\":\"The request failed. Use the request ID "
                               "to inspect server logs.\"}");
    } else if (status == 503 && strcmp(message, "server is out of memory") == 0) {
        /* service_unavailable(): an overloaded worker */
        out->content_type = NULL;
        out->retry_after = "1";
        at = (size_t) snprintf(text, sizeof text, "Service Unavailable");
    } else {
        memcpy(text, "{\"error\":", 9);
        at = 9;
        json_append_string(text, sizeof text - 32, &at, pamc_status_reason(status));
        memcpy(text + at, ",\"message\":", 11);
        at += 11;
        json_append_string(text, sizeof text - 2, &at, message);
        text[at++] = '}';
        if (status == 503
            && (strcmp(message, "worker request body budget exhausted") == 0
                || strcmp(message, PAMC_ENGINE_TIMED_OUT_MESSAGE) == 0
                || strcmp(message, PAMC_ENGINE_FAILED_MESSAGE) == 0
                || strcmp(message, PAMC_RETIRED_MESSAGE) == 0)) {
            out->retry_after = "1";
        }
    }
    out->body = malloc(at + 1);
    if (out->body != NULL) {
        memcpy(out->body, text, at);
        out->body[at] = '\0';
        out->body_length = at;
    }
}

static void start_request(pamc_request *r, const pamc_request_input *in, pamc_request_input *scratch);

static void start_waiting_request(pamc_slot_waiter *waiter)
{
    pamc_request *r = (pamc_request *) ((char *) waiter - offsetof(pamc_request, waiter));
    pamc_timer_stop(&r->timer);
    r->park = PARK_NONE;
    start_request(r, &r->queued_input, (pamc_request_input *) r->origin);
}

/* Copies what a waiting request needs once the transport's buffers move on
 * (the body stays valid until the request ends, by contract). */
static bool copy_input(pamc_request *r, const pamc_request_input *in)
{
    size_t size = in->method_length + in->target_length + in->header_count * sizeof(pamc_header_view)
                  + in->multipart_json_length + strlen(in->protocol_version) + strlen(in->scheme)
                  + strlen(in->remote_address) + 3;
    for (size_t i = 0; i < in->header_count; i++) {
        size += in->headers[i].name_length + in->headers[i].value_length;
    }
    char *strings = malloc(size + _Alignof(pamc_header_view));
    if (strings == NULL) {
        return false;
    }
    r->queued_input = *in;
    pamc_request_input *copy = &r->queued_input;
    pamc_header_view *headers = (pamc_header_view *) strings;
    char *at = strings + in->header_count * sizeof(pamc_header_view);
#define COPY_BYTES(field, length) do { memcpy(at, in->field, length); copy->field = at; at += (length); } while (0)
    for (size_t i = 0; i < in->header_count; i++) {
        headers[i] = in->headers[i];
        memcpy(at, in->headers[i].name, in->headers[i].name_length);
        headers[i].name = at;
        at += in->headers[i].name_length;
        memcpy(at, in->headers[i].value, in->headers[i].value_length);
        headers[i].value = at;
        at += in->headers[i].value_length;
    }
    copy->headers = headers;
    COPY_BYTES(method, in->method_length);
    COPY_BYTES(target, in->target_length);
    if (in->multipart_json != NULL) {
        COPY_BYTES(multipart_json, in->multipart_json_length);
    }
    COPY_BYTES(protocol_version, strlen(in->protocol_version) + 1);
    COPY_BYTES(scheme, strlen(in->scheme) + 1);
    COPY_BYTES(remote_address, strlen(in->remote_address) + 1);
#undef COPY_BYTES
    r->queued_strings = strings;
    r->origin = in;
    return true;
}

static bool queue_request(pamc_request *r, const pamc_request_input *in)
{
    if (!copy_input(r, in)) {
        return false;
    }
    r->park = PARK_QUEUED;
    r->waiter.run = start_waiting_request;
    pamc_request_slot_wait(&r->waiter);
    /* src/server.rs: wait for a slot at most the request timeout, then 503 */
    pamc_timer_start(&r->timer, pamc_now_ms() + limits.timeout_ms);
    return true;
}

static void start_queued(void *data)
{
    (void) data;
    queue_scheduled = false;
    pamc_clock_update();
    while (queue_head != NULL && running_requests < limits.max_concurrent_requests) {
        pamc_slot_waiter *waiter = queue_head;
        queue_head = waiter->next;
        if (queue_head == NULL) {
            queue_tail = NULL;
        }
        waiter->next = NULL;
        running_requests++;
        waiter->run(waiter);
    }
}

/* ---- request body budget (src/server.rs reserve_body_budget) ---- */

static void budget_unlink(pamc_request *r)
{
    if (r->budget_prev != NULL) {
        r->budget_prev->budget_next = r->budget_next;
    } else if (budget_head == r) {
        budget_head = r->budget_next;
    }
    if (r->budget_next != NULL) {
        r->budget_next->budget_prev = r->budget_prev;
    } else if (budget_tail == r) {
        budget_tail = r->budget_prev;
    }
    r->budget_next = r->budget_prev = NULL;
}

/* Reserves the body's share of the budget for as long as PHP holds the
 * body. Past it the request waits (keeping its request slot), oldest first,
 * up to the request timeout; a body larger than the whole budget waits until
 * it runs alone. False when the request waits or failed. */
static bool budget_take(pamc_request *r, const pamc_request_input *in)
{
    size_t need = (r->body_length + 1023) / 1024;
    r->budget = need < budget_total ? need : budget_total;
    if (budget_head == NULL && budget_used + r->budget <= budget_total) {
        budget_used += r->budget;
        r->budget_held = true;
        return true;
    }
    if (in != &r->queued_input && !copy_input(r, in)) {
        fail(r, 503, "server is out of memory");
        return false;
    }
    r->park = PARK_BUDGET;
    r->budget_prev = budget_tail;
    if (budget_tail != NULL) {
        budget_tail->budget_next = r;
    } else {
        budget_head = r;
    }
    budget_tail = r;
    pamc_timer_start(&r->timer, pamc_now_ms() + limits.timeout_ms);
    return false;
}

/* Starts the waiting requests the released budget admits (outside finish()). */
static void start_budgeted(void *data)
{
    (void) data;
    budget_scheduled = false;
    pamc_clock_update();
    while (budget_head != NULL && budget_used + budget_head->budget <= budget_total) {
        pamc_request *r = budget_head;
        budget_unlink(r);
        pamc_timer_stop(&r->timer);
        r->park = PARK_NONE;
        budget_used += r->budget;
        r->budget_held = true;
        start_request(r, &r->queued_input, (pamc_request_input *) r->origin);
    }
}

static void budget_release(pamc_request *r)
{
    if (!r->budget_held) {
        return;
    }
    r->budget_held = false;
    budget_used = budget_used >= r->budget ? budget_used - r->budget : 0;
    if (budget_head != NULL && !budget_scheduled && pamc_defer(start_budgeted, NULL)) {
        budget_scheduled = true;
    }
}

void pamc_request_dispatch(const pamc_request_input *in, const pamc_responder *responder, void *transport,
                           pamc_request **handle)
{
    *handle = NULL;
    pamc_server_activity();
    pamc_request *r = calloc(1, sizeof *r);
    if (r == NULL) {
        responder->fail(transport, 503, "server is out of memory");
        return;
    }
    r->responder = responder;
    r->transport = transport;
    pamc_timer_init(&r->timer, on_park_timer, r);
    r->id_length = pamc_request_new_id(r->id, sizeof r->id);
    r->body = in->body;
    r->body_length = in->body_length;
    live_requests++;
    if (pamc_hook_hold(in, r)) {
        /* a module resumes it (pamc_request_run_held / pamc_request_take_held)
         * without a request slot or body budget meanwhile, like src/server.rs */
        r->park = PARK_HELD;
        r->origin = in; /* the transport keeps it while the request lives */
        pamc_timer_start(&r->timer, pamc_now_ms() + limits.timeout_ms);
        *handle = r;
        return;
    }
    if (!pamc_request_slot_try()) {
        if (!queue_request(r, in)) {
            r->finished = true;
            live_requests--;
            free(r);
            responder->fail(transport, 503, "server is out of memory");
            return;
        }
        *handle = r;
        return;
    }
    *handle = r;
    start_request(r, in, (pamc_request_input *) in);
}

/* Runs PHP for a request that holds a slot; `scratch` is the transport's input. */
static void start_request(pamc_request *r, const pamc_request_input *in, pamc_request_input *scratch)
{
    const pamc_responder *responder = r->responder;
    r->running = true; /* the caller took the slot */
    if (refuse_new_request(r)) {
        return;
    }
    if (budget_total > 0 && r->body_length > 0 && !r->budget_held && !budget_take(r, in)) {
        return;
    }
    r->deadline = pamc_now_ms() + limits.timeout_ms;

    const char *public_id = NULL, *incoming_trace = NULL;
    size_t public_id_length = 0, incoming_trace_length = 0;
    for (size_t i = 0; i < in->header_count; i++) {
        const pamc_header_view *h = &in->headers[i];
        if (h->name_length == 12 && memcmp(h->name, "x-request-id", 12) == 0 && valid_request_id(h->value, h->value_length)) {
            public_id = h->value;
            public_id_length = h->value_length;
        } else if (h->name_length == 11 && memcmp(h->name, "traceparent", 11) == 0) {
            incoming_trace = h->value;
            incoming_trace_length = h->value_length;
        }
    }
    char traceparent[64];
    pamc_traceparent_make(traceparent, sizeof traceparent, incoming_trace, incoming_trace_length);
    {
        /* identity for the hooks (telemetry headers, access log, OTLP) */
        const char *id = public_id != NULL ? public_id : r->id;
        size_t id_length = public_id != NULL ? public_id_length : r->id_length;
        memcpy(scratch->request_id, id, id_length);
        scratch->request_id[id_length] = '\0';
        memcpy(scratch->traceparent, traceparent, sizeof scratch->traceparent);
    }
    size_t encoded_length = 0;
    char *encoded = encode_headers(in->headers, in->header_count, &encoded_length);
    if (encoded == NULL) {
        fail(r, 503, "server is out of memory");
        return;
    }
    r->execution = pamc_control_execution_begin(); /* PhpExecutionGuard::begin, right before PHP runs */
    pam_http_request_context context = {
        .protocol_version = in->protocol_version,
        .protocol_version_length = strlen(in->protocol_version),
        .remote_address = in->remote_address,
        .remote_address_length = strlen(in->remote_address),
        .scheme = in->scheme,
        .scheme_length = strlen(in->scheme),
        .traceparent = traceparent,
        .traceparent_length = strlen(traceparent),
        .multipart_json = in->multipart_json,
        .multipart_json_length = in->multipart_json_length,
        .public_request_id = public_id,
        .public_request_id_length = public_id_length,
        .remote_port = in->remote_port,
    };
    char *output = NULL;
    size_t output_length = 0;
    r->in_php = true;
    r->php_prev = NULL;
    r->php_next = php_head;
    if (php_head != NULL) {
        php_head->php_prev = r;
    }
    php_head = r;
    call_enter(r);
    int status = pam_php_dispatch_http_native(in->method, in->method_length, in->target, in->target_length, encoded,
                                              encoded_length, in->body, in->body_length, &context, r->id, r->id_length,
                                              &output, &output_length);
    bool interrupted = call_exit();
    pamc_hook_after_php();
    free(encoded);
    pamc_clock_update();
    if (status != 0 || output == NULL) {
        free(output);
        check_engine();
        void *t = r->transport;
        bool late = interrupted || pamc_now_ms() >= r->deadline; /* the watchdog's interrupt stopped it */
        finish(r);
        if (t != NULL) {
            /* an HTTP/1 client already has the watchdog's 504 and a shut-down socket */
            responder->fail(t, late ? 504 : 500, late ? "request execution exceeded its timeout" : "PHP dispatch failed");
        }
        return;
    }
    if (interrupted) {
        free(output);
        answer_interrupted(r);
        return;
    }
    handle_output(r, output, output_length);
}
