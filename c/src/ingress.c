/*
 * `--ingress-address`: the HTTP/1.1 reverse proxy of the pools (src/ingress.rs).
 *
 * One epoll thread in the master (control_plane.c), like Rust's
 * current-thread runtime there. For each request: longest matching prefix
 * ('*' is the fallback, a prefix matches at a '/' boundary), the request goes
 * to that pool's private loopback address with x-pam-worker-pool,
 * x-forwarded-for (the peer IP) and x-forwarded-proto: http set; the
 * response comes back unchanged except for lowercase header names (hyper
 * re-serializes them that way). Bodies stream in both directions without
 * being buffered whole (Content-Length, chunked, or close-delimited
 * responses); a 101 response turns the pair into a raw tunnel (WebSocket).
 * Backend connections are kept alive: attached to the client connection
 * while its requests go to the same pool, otherwise parked per pool (90 s,
 * hyper's pool idle timeout).
 *
 * No route: 503 {"error":"no PAM worker pool matches this route"}.
 * Backend unreachable or reset before the response: 503
 * {"error":"PAM worker pool unavailable"}.
 *
 * Differences from Rust (axum + hyper): HTTP/1.1 only (no h2c prior
 * knowledge), idle client connections close after 5 minutes, a request
 * without a route but with a body closes the connection after the 503, and
 * a close-delimited response closes the client connection instead of being
 * re-chunked. A stale reused backend connection is retried once.
 */
#define _GNU_SOURCE
#include <arpa/inet.h>
#include <errno.h>
#include <netinet/in.h>
#include <netinet/tcp.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <strings.h>
#include <sys/epoll.h>
#include <sys/socket.h>
#include <sys/uio.h>
#include <time.h>
#include <unistd.h>

#include "control.h"

#define BUFFER_SIZE (16 * 1024)
#define MAX_HEAD (64 * 1024)
#define MAX_HEADERS 100
#define CLIENT_IDLE_MS (5 * 60 * 1000)
#define POOL_IDLE_MS 90000
#define POOL_IDLE_MAX 1024

enum { K_LISTENER = CP_KIND_INGRESS, K_CLIENT, K_BACKEND };
enum { F_NONE, F_LENGTH, F_CHUNKED, F_CLOSE, F_TUNNEL };
enum { CS_SIZE, CS_EXT, CS_SIZE_LF, CS_DATA, CS_DATA_CR, CS_DATA_LF, CS_TRAILER_START, CS_TRAILER, CS_END_LF };
enum { P_HEAD, P_PROXY, P_TUNNEL, P_LOCAL, P_CLOSING };

typedef struct flow {
    char *buf;
    size_t start, end, cap;
    char *out; /* rewritten head (or a local response) */
    size_t out_length, out_sent, out_cap;
    size_t forward; /* body bytes classified at buf + start */
    int mode;
    uint64_t remaining;
    uint64_t chunk_size;
    int chunk_state;
    bool head_done;
    bool body_done;
    bool eof;
    bool error;
} flow;

typedef struct peer {
    cp_handle handle;
    int fd;
    uint32_t interest; /* registered epoll events, 0 = not registered */
} peer;

typedef struct exchange {
    peer client;
    peer backend;
    struct exchange *next, *prev;
    int phase;
    flow rq, rs;
    int route;            /* pool index of the attached backend, -1 none */
    bool backend_connecting;
    bool backend_reused;
    bool backend_reusable;
    bool retried;
    bool client_keep_alive;
    bool close_after;     /* close the client once the output is flushed */
    bool head_request;
    bool upgrade_requested;
    bool response_started; /* bytes of the backend response went to the client */
    bool rs_close_backend; /* backend said connection: close */
    bool dead;             /* freed after the current epoll batch */
    uint64_t idle_since;
    char peer_ip[INET6_ADDRSTRLEN];
} exchange;

typedef struct idle_conn {
    int fd;
    uint64_t since;
} idle_conn;

typedef struct route_pool {
    const pamc_pool *pool;
    idle_conn *idle;
    size_t idle_count;
} route_pool;

static int epoll_fd = -1;
static peer listener = {{K_LISTENER}, -1, 0};
static exchange *exchanges;
static exchange *graveyard; /* closed exchanges: later events of the same batch still point at them */
static size_t exchange_count;
static route_pool *routes;
static size_t route_count;
static bool draining;
static bool accept_paused;
static uint64_t last_second;
static char date_header[64];

static uint64_t now_ms(void)
{
    return pamc_cluster_monotonic_ms();
}

static void update_date(void)
{
    time_t now = time(NULL);
    struct tm tm;
    gmtime_r(&now, &tm);
    strftime(date_header, sizeof date_header, "%a, %d %b %Y %H:%M:%S GMT", &tm);
}

/* ---- epoll ---- */

static void watch(peer *p, uint32_t events)
{
    if (p->fd < 0 || p->interest == events) {
        return;
    }
    struct epoll_event event = {.events = events, .data.ptr = p};
    if (p->interest == 0) {
        epoll_ctl(epoll_fd, EPOLL_CTL_ADD, p->fd, &event);
    } else if (events == 0) {
        epoll_ctl(epoll_fd, EPOLL_CTL_DEL, p->fd, NULL);
    } else {
        epoll_ctl(epoll_fd, EPOLL_CTL_MOD, p->fd, &event);
    }
    p->interest = events;
}

static void forget(peer *p)
{
    if (p->fd >= 0 && p->interest != 0) {
        epoll_ctl(epoll_fd, EPOLL_CTL_DEL, p->fd, NULL);
    }
    p->interest = 0;
}

/* ---- flows ---- */

static bool flow_reserve(flow *f)
{
    if (f->buf == NULL) {
        f->buf = malloc(BUFFER_SIZE);
        if (f->buf == NULL) {
            return false;
        }
        f->cap = BUFFER_SIZE;
        f->start = f->end = 0;
    }
    if (f->start == f->end) {
        f->start = f->end = 0;
    }
    if (f->end == f->cap && f->start > 0) {
        memmove(f->buf, f->buf + f->start, f->end - f->start);
        f->end -= f->start;
        f->start = 0;
    }
    if (f->end == f->cap && !f->head_done && f->cap < MAX_HEAD) {
        char *grown = realloc(f->buf, MAX_HEAD);
        if (grown == NULL) {
            return false;
        }
        f->buf = grown;
        f->cap = MAX_HEAD;
    }
    return f->end < f->cap;
}

static void flow_release(flow *f)
{
    free(f->buf);
    free(f->out);
    memset(f, 0, sizeof *f);
}

/* Next message on the same connection: keeps the bytes already read. */
static void flow_next(flow *f)
{
    f->out_length = f->out_sent = 0;
    f->forward = 0;
    f->mode = F_NONE;
    f->remaining = f->chunk_size = 0;
    f->chunk_state = CS_SIZE;
    f->head_done = f->body_done = false;
    if (f->buf != NULL && f->start == f->end) {
        free(f->buf); /* idle keep-alive connections hold no buffers */
        f->buf = NULL;
        f->cap = 0;
        f->start = f->end = 0;
    }
}

static bool out_add(flow *f, const char *text, size_t length)
{
    if (f->out_length + length > f->out_cap) {
        size_t next = f->out_cap == 0 ? 1024 : f->out_cap;
        while (next < f->out_length + length) {
            next *= 2;
        }
        char *grown = realloc(f->out, next);
        if (grown == NULL) {
            return false;
        }
        f->out = grown;
        f->out_cap = next;
    }
    memcpy(f->out + f->out_length, text, length);
    f->out_length += length;
    return true;
}

static bool out_str(flow *f, const char *text)
{
    return out_add(f, text, strlen(text));
}

/* Classifies newly read bytes as body of the current message. */
static void classify(flow *f)
{
    if (!f->head_done || f->body_done) {
        return;
    }
    size_t available = f->end - f->start - f->forward;
    switch (f->mode) {
    case F_NONE:
        f->body_done = true;
        return;
    case F_LENGTH: {
        uint64_t take = available < f->remaining ? available : f->remaining;
        f->forward += (size_t) take;
        f->remaining -= take;
        f->body_done = f->remaining == 0;
        return;
    }
    case F_CLOSE:
    case F_TUNNEL:
        f->forward += available;
        f->body_done = f->eof;
        return;
    default:
        break;
    }
    const char *p = f->buf + f->start + f->forward;
    size_t i = 0;
    while (i < available && !f->body_done) {
        char c = p[i];
        switch (f->chunk_state) {
        case CS_SIZE: {
            int digit = c >= '0' && c <= '9' ? c - '0' : c >= 'a' && c <= 'f' ? c - 'a' + 10 : c >= 'A' && c <= 'F' ? c - 'A' + 10 : -1;
            if (digit >= 0) {
                if (f->chunk_size >> 59) {
                    f->error = true;
                    return;
                }
                f->chunk_size = f->chunk_size * 16 + (uint64_t) digit;
            } else if (c == ';' || c == ' ' || c == '\t') {
                f->chunk_state = CS_EXT;
            } else if (c == '\r') {
                f->chunk_state = CS_SIZE_LF;
            } else if (c == '\n') {
                f->chunk_state = f->chunk_size == 0 ? CS_TRAILER_START : CS_DATA;
                f->remaining = f->chunk_size;
            } else {
                f->error = true;
                return;
            }
            i++;
            break;
        }
        case CS_EXT:
            if (c == '\r') {
                f->chunk_state = CS_SIZE_LF;
            } else if (c == '\n') {
                f->chunk_state = f->chunk_size == 0 ? CS_TRAILER_START : CS_DATA;
                f->remaining = f->chunk_size;
            }
            i++;
            break;
        case CS_SIZE_LF:
            if (c != '\n') {
                f->error = true;
                return;
            }
            f->chunk_state = f->chunk_size == 0 ? CS_TRAILER_START : CS_DATA;
            f->remaining = f->chunk_size;
            i++;
            break;
        case CS_DATA: {
            uint64_t take = available - i < f->remaining ? available - i : f->remaining;
            i += (size_t) take;
            f->remaining -= take;
            if (f->remaining == 0) {
                f->chunk_state = CS_DATA_CR;
            }
            break;
        }
        case CS_DATA_CR:
            if (c == '\r') {
                f->chunk_state = CS_DATA_LF;
            } else if (c == '\n') {
                f->chunk_state = CS_SIZE;
                f->chunk_size = 0;
            } else {
                f->error = true;
                return;
            }
            i++;
            break;
        case CS_DATA_LF:
            if (c != '\n') {
                f->error = true;
                return;
            }
            f->chunk_state = CS_SIZE;
            f->chunk_size = 0;
            i++;
            break;
        case CS_TRAILER_START:
            if (c == '\r') {
                f->chunk_state = CS_END_LF;
            } else if (c == '\n') {
                f->body_done = true;
            } else {
                f->chunk_state = CS_TRAILER;
            }
            i++;
            break;
        case CS_TRAILER:
            if (c == '\n') {
                f->chunk_state = CS_TRAILER_START;
            }
            i++;
            break;
        case CS_END_LF:
            if (c != '\n') {
                f->error = true;
                return;
            }
            f->body_done = true;
            i++;
            break;
        }
    }
    f->forward += i;
}

/* Writes the pending head, then the classified body bytes. */
static int flush(flow *f, int fd)
{
    int moved = 0;
    while (f->out_sent < f->out_length || f->forward > 0) {
        struct iovec iov[2];
        int count = 0;
        if (f->out_sent < f->out_length) {
            iov[count].iov_base = f->out + f->out_sent;
            iov[count++].iov_len = f->out_length - f->out_sent;
        }
        if (f->forward > 0) {
            iov[count].iov_base = f->buf + f->start;
            iov[count++].iov_len = f->forward;
        }
        struct msghdr message = {.msg_iov = iov, .msg_iovlen = (size_t) count};
        ssize_t written = sendmsg(fd, &message, MSG_NOSIGNAL | MSG_DONTWAIT);
        if (written < 0 && errno == EINTR) {
            continue;
        }
        if (written < 0 && (errno == EAGAIN || errno == EWOULDBLOCK)) {
            return moved;
        }
        if (written <= 0) {
            return -1;
        }
        size_t n = (size_t) written;
        size_t head = f->out_length - f->out_sent;
        if (n <= head) {
            f->out_sent += n;
        } else {
            f->out_sent = f->out_length;
            n -= head;
            f->start += n;
            f->forward -= n;
            if (f->start == f->end) {
                f->start = f->end = 0;
            }
        }
        moved = 1;
    }
    return moved;
}

/* Reads what the socket has (up to the buffer). -1: error, 0: EOF seen, 1: ok. */
static int fill(flow *f, int fd)
{
    for (;;) {
        if (!flow_reserve(f)) {
            return 1; /* full: back-pressure */
        }
        ssize_t got = recv(fd, f->buf + f->end, f->cap - f->end, MSG_DONTWAIT);
        if (got < 0 && errno == EINTR) {
            continue;
        }
        if (got < 0 && (errno == EAGAIN || errno == EWOULDBLOCK)) {
            return 1;
        }
        if (got < 0) {
            return -1;
        }
        if (got == 0) {
            f->eof = true;
            return 0;
        }
        f->end += (size_t) got;
        if ((size_t) got < 4096) {
            return 1; /* drained the socket, most likely */
        }
    }
}

/* ---- message heads ---- */

typedef struct header {
    const char *name, *value;
    size_t name_length, value_length;
} header;

typedef struct head {
    const char *first;
    size_t first_length;
    header headers[MAX_HEADERS];
    size_t count;
    size_t length; /* bytes including the blank line */
} head;

/* 1: parsed, 0: incomplete, -1: malformed, -2: too many headers / too large. */
static int parse_head(const char *data, size_t length, head *h)
{
    size_t i = 0;
    while (i < length && (data[i] == '\r' || data[i] == '\n')) {
        i++; /* leading empty lines before a request line are ignored */
    }
    const char *end = NULL;
    for (size_t k = i; k + 1 < length; k++) {
        if (data[k] == '\n' && (data[k + 1] == '\n' || (data[k + 1] == '\r' && k + 2 < length && data[k + 2] == '\n'))) {
            end = data + k;
            break;
        }
    }
    if (end == NULL) {
        return length >= MAX_HEAD ? -2 : 0;
    }
    size_t total = (size_t) (end - data) + (end[1] == '\n' ? 2 : 3);
    const char *p = data + i;
    const char *stop = end + 1;
    h->count = 0;
    h->length = total;
    bool first = true;
    while (p < stop) {
        const char *nl = memchr(p, '\n', (size_t) (stop - p));
        size_t line = (size_t) (nl - p);
        if (line > 0 && p[line - 1] == '\r') {
            line--;
        }
        if (first) {
            h->first = p;
            h->first_length = line;
            first = false;
        } else {
            if (line == 0 || p[0] == ' ' || p[0] == '\t') {
                return -1;
            }
            const char *colon = memchr(p, ':', line);
            if (colon == NULL || colon == p) {
                return -1;
            }
            for (const char *q = p; q < colon; q++) {
                unsigned char c = (unsigned char) *q;
                if (c <= ' ' || c >= 127 || strchr("\"(),/:;<=>?@[\\]{}", c) != NULL) {
                    return -1;
                }
            }
            if (h->count == MAX_HEADERS) {
                return -2;
            }
            const char *value = colon + 1;
            const char *value_end = p + line;
            while (value < value_end && (*value == ' ' || *value == '\t')) {
                value++;
            }
            while (value_end > value && (value_end[-1] == ' ' || value_end[-1] == '\t')) {
                value_end--;
            }
            h->headers[h->count++] = (header){p, value, (size_t) (colon - p), (size_t) (value_end - value)};
        }
        p = nl + 1;
    }
    return 1;
}

static bool name_is(const header *x, const char *name)
{
    size_t length = strlen(name);
    return x->name_length == length && strncasecmp(x->name, name, length) == 0;
}

/* Comma-separated token search (Connection, Transfer-Encoding). */
static bool has_token(const header *x, const char *token)
{
    size_t length = strlen(token);
    const char *p = x->value, *end = x->value + x->value_length;
    while (p < end) {
        while (p < end && (*p == ' ' || *p == '\t' || *p == ',')) {
            p++;
        }
        const char *start = p;
        while (p < end && *p != ',') {
            p++;
        }
        const char *stop = p;
        while (stop > start && (stop[-1] == ' ' || stop[-1] == '\t')) {
            stop--;
        }
        if ((size_t) (stop - start) == length && strncasecmp(start, token, length) == 0) {
            return true;
        }
    }
    return false;
}

static bool last_token_is(const header *x, const char *token)
{
    const char *end = x->value + x->value_length;
    const char *comma = end;
    while (comma > x->value && comma[-1] != ',') {
        comma--;
    }
    while (comma < end && (*comma == ' ' || *comma == '\t')) {
        comma++;
    }
    size_t length = strlen(token);
    return (size_t) (end - comma) == length && strncasecmp(comma, token, length) == 0;
}

static bool parse_length(const header *x, uint64_t *out)
{
    if (x->value_length == 0 || x->value_length > 19) {
        return false;
    }
    uint64_t value = 0;
    for (size_t i = 0; i < x->value_length; i++) {
        if (x->value[i] < '0' || x->value[i] > '9') {
            return false;
        }
        value = value * 10 + (uint64_t) (x->value[i] - '0');
    }
    *out = value;
    return true;
}

/* Body framing of a message head: F_NONE/F_LENGTH/F_CHUNKED; false: invalid. */
static bool framing(const head *h, bool request, int *mode, uint64_t *length)
{
    bool chunked = false, has_te = false, has_length = false;
    uint64_t content_length = 0;
    for (size_t i = 0; i < h->count; i++) {
        const header *x = &h->headers[i];
        if (name_is(x, "transfer-encoding")) {
            has_te = true;
            chunked = last_token_is(x, "chunked");
        } else if (name_is(x, "content-length")) {
            uint64_t value;
            if (!parse_length(x, &value) || (has_length && value != content_length)) {
                return false;
            }
            has_length = true;
            content_length = value;
        }
    }
    if (has_te) {
        if (!chunked) {
            if (request) {
                return false;
            }
            *mode = F_CLOSE;
            return true;
        }
        *mode = F_CHUNKED;
        return true;
    }
    if (has_length) {
        *mode = content_length > 0 ? F_LENGTH : F_NONE;
        *length = content_length;
        return true;
    }
    *mode = request ? F_NONE : F_CLOSE;
    return true;
}

/* ---- routes ---- */

static int match_route(const char *path, size_t path_length)
{
    int best = -1;
    size_t best_key = 0;
    for (size_t r = 0; r < route_count; r++) {
        const pamc_pool *pool = routes[r].pool;
        for (size_t k = 0; k < pool->prefix_count; k++) {
            const char *prefix = pool->prefixes[k];
            size_t length = strlen(prefix);
            bool wildcard = strcmp(prefix, "*") == 0;
            bool matches = wildcard || (path_length == length && memcmp(path, prefix, length) == 0)
                           || (path_length > length && memcmp(path, prefix, length) == 0
                               && (prefix[length - 1] == '/' || path[length] == '/'));
            if (!matches) {
                continue;
            }
            size_t key = wildcard ? 0 : length;
            if (best < 0 || key >= best_key) { /* max_by_key keeps the last maximum */
                best = (int) r;
                best_key = key;
            }
        }
    }
    return best;
}

/* ---- exchanges ---- */

static void close_backend(exchange *x)
{
    if (x->backend.fd >= 0) {
        forget(&x->backend);
        close(x->backend.fd);
        x->backend.fd = -1;
    }
    x->route = -1;
    x->backend_connecting = false;
    x->backend_reused = false;
    x->rs.start = x->rs.end = 0; /* whatever that connection sent is void */
    x->rs.eof = false;
    x->rs.error = false;
}

static void park_backend(exchange *x)
{
    if (x->backend.fd < 0) {
        return;
    }
    route_pool *rp = x->route >= 0 ? &routes[x->route] : NULL;
    if (rp == NULL || !x->backend_reusable || x->rs.start != x->rs.end || rp->idle_count == POOL_IDLE_MAX || draining) {
        close_backend(x);
        return;
    }
    forget(&x->backend);
    rp->idle[rp->idle_count++] = (idle_conn){x->backend.fd, now_ms()};
    x->backend.fd = -1;
    x->route = -1;
    x->backend_reused = false;
}

static void exchange_free(exchange *x)
{
    park_backend(x);
    if (x->client.fd >= 0) {
        forget(&x->client);
        close(x->client.fd);
    }
    flow_release(&x->rq);
    flow_release(&x->rs);
    if (x->prev != NULL) {
        x->prev->next = x->next;
    } else {
        exchanges = x->next;
    }
    if (x->next != NULL) {
        x->next->prev = x->prev;
    }
    exchange_count--;
    x->client.fd = x->backend.fd = -1;
    x->dead = true;
    x->next = graveyard;
    graveyard = x;
}

static void exchange_abort(exchange *x)
{
    x->backend_reusable = false;
    close_backend(x);
    exchange_free(x);
}

static bool connect_backend(exchange *x, int route)
{
    route_pool *rp = &routes[route];
    while (rp->idle_count > 0) {
        idle_conn idle = rp->idle[--rp->idle_count];
        char probe;
        ssize_t peeked = recv(idle.fd, &probe, 1, MSG_PEEK | MSG_DONTWAIT);
        if (peeked < 0 && (errno == EAGAIN || errno == EWOULDBLOCK)) {
            x->backend.fd = idle.fd;
            x->backend.interest = 0;
            x->route = route;
            x->backend_reused = true;
            x->backend_connecting = false;
            return true;
        }
        close(idle.fd); /* closed by the worker (restart, recycle) or unexpected bytes */
    }
    int fd = socket(AF_INET, SOCK_STREAM | SOCK_NONBLOCK | SOCK_CLOEXEC, 0);
    if (fd < 0) {
        return false;
    }
    int one = 1;
    setsockopt(fd, IPPROTO_TCP, TCP_NODELAY, &one, sizeof one);
    int rc = connect(fd, (const struct sockaddr *) &rp->pool->address, sizeof rp->pool->address);
    if (rc != 0 && errno != EINPROGRESS) {
        int code = errno;
        close(fd);
        errno = code;
        return false;
    }
    x->backend.fd = fd;
    x->backend.interest = 0;
    x->route = route;
    x->backend_reused = false;
    x->backend_connecting = rc != 0;
    return true;
}

/* A response the ingress writes itself (503, 400, 431). */
static void local_response(exchange *x, int status, const char *reason, const char *body, bool close_connection)
{
    flow *f = &x->rs;
    flow_next(f);
    char head[256];
    size_t length = strlen(body);
    int n;
    if (length > 0) {
        n = snprintf(head, sizeof head, "HTTP/1.1 %d %s\r\ncontent-type: application/json\r\ncontent-length: %zu\r\ndate: %s\r\n%s\r\n",
                     status, reason, length, date_header, close_connection ? "connection: close\r\n" : "");
    } else {
        n = snprintf(head, sizeof head, "HTTP/1.1 %d %s\r\ncontent-length: 0\r\ndate: %s\r\n%s\r\n", status, reason, date_header,
                     close_connection ? "connection: close\r\n" : "");
    }
    if (!out_add(f, head, (size_t) n) || !out_add(f, body, length)) {
        x->close_after = true;
    }
    f->head_done = f->body_done = true;
    x->phase = P_LOCAL;
    if (close_connection) {
        x->close_after = true;
    }
}

static void unavailable(exchange *x, const char *why)
{
    const char *name = x->route >= 0 ? routes[x->route].pool->name : "?";
    fprintf(stderr, "pam: pool %s unavailable: %s\n", name, why);
    x->backend_reusable = false;
    close_backend(x);
    /* the rest of the request body can no longer be forwarded */
    bool consumed = x->rq.body_done && x->rq.forward == 0;
    local_response(x, 503, "Service Unavailable", "{\"error\":\"PAM worker pool unavailable\"}", false);
    if (!consumed) {
        x->close_after = true;
    }
}

/* The request head is complete: route it and build the upstream head. */
static void begin_request(exchange *x, const head *h)
{
    flow *rq = &x->rq;
    x->close_after = false;
    /* request line: METHOD SP target SP HTTP/1.x */
    const char *line = h->first, *line_end = h->first + h->first_length;
    const char *sp1 = memchr(line, ' ', h->first_length);
    const char *sp2 = sp1 != NULL ? memchr(sp1 + 1, ' ', (size_t) (line_end - sp1 - 1)) : NULL;
    if (sp1 == NULL || sp2 == NULL || sp1 == line || sp2 == sp1 + 1 || line_end - sp2 != 9 || memcmp(sp2 + 1, "HTTP/1.", 7) != 0
        || (sp2[8] != '0' && sp2[8] != '1')) {
        local_response(x, 400, "Bad Request", "", true);
        return;
    }
    bool http10 = sp2[8] == '0';
    const char *target = sp1 + 1;
    size_t target_length = (size_t) (sp2 - target);
    /* absolute-form: forward origin-form, like hyper's client */
    if (target_length > 7 && (strncasecmp(target, "http://", 7) == 0 || strncasecmp(target, "https://", 8) == 0)) {
        const char *authority = memchr(target, '/', target_length);
        authority = authority != NULL ? authority + 2 : target;
        const char *path = memchr(authority, '/', (size_t) (target + target_length - authority));
        const char *query = memchr(authority, '?', (size_t) (target + target_length - authority));
        if (path == NULL || (query != NULL && query < path)) {
            path = query;
        }
        if (path == NULL) {
            target = "/";
            target_length = 1;
        } else {
            target_length -= (size_t) (path - target);
            target = path;
        }
    }
    const char *query = memchr(target, '?', target_length);
    size_t path_length = query != NULL ? (size_t) (query - target) : target_length;
    int mode = F_NONE;
    uint64_t length = 0;
    if (!framing(h, true, &mode, &length)) {
        local_response(x, 400, "Bad Request", "", true);
        return;
    }
    bool close_requested = false, keep_alive_requested = false, has_host = false;
    x->upgrade_requested = false;
    for (size_t i = 0; i < h->count; i++) {
        const header *y = &h->headers[i];
        if (name_is(y, "connection")) {
            close_requested |= has_token(y, "close");
            keep_alive_requested |= has_token(y, "keep-alive");
        } else if (name_is(y, "host")) {
            has_host = true;
        } else if (name_is(y, "upgrade")) {
            x->upgrade_requested = true;
        }
    }
    x->client_keep_alive = !close_requested && (!http10 || keep_alive_requested);
    x->head_request = (size_t) (sp1 - line) == 4 && memcmp(line, "HEAD", 4) == 0;
    rq->mode = mode;
    rq->remaining = length;
    rq->head_done = true;
    rq->body_done = mode == F_NONE;

    int route = match_route(target, path_length);
    if (route < 0) {
        local_response(x, 503, "Service Unavailable", "{\"error\":\"no PAM worker pool matches this route\"}", mode != F_NONE);
        return;
    }
    flow_next(&x->rs);
    rq->out_length = rq->out_sent = 0;
    bool ok = out_add(rq, line, (size_t) (sp1 - line + 1)) && out_add(rq, target, target_length)
              && out_add(rq, sp2, (size_t) (line_end - sp2)) && out_str(rq, "\r\n");
    for (size_t i = 0; ok && i < h->count; i++) {
        const header *y = &h->headers[i];
        if (name_is(y, "x-pam-worker-pool") || name_is(y, "x-forwarded-for") || name_is(y, "x-forwarded-proto")) {
            continue;
        }
        ok = out_add(rq, y->name, y->name_length) && out_add(rq, ": ", 2) && out_add(rq, y->value, y->value_length)
             && out_add(rq, "\r\n", 2);
    }
    if (ok && !has_host) {
        ok = out_str(rq, "host: ") && out_str(rq, routes[route].pool->address_text) && out_str(rq, "\r\n");
    }
    ok = ok && out_str(rq, "x-pam-worker-pool: ") && out_str(rq, routes[route].pool->name) && out_str(rq, "\r\nx-forwarded-for: ")
         && out_str(rq, x->peer_ip) && out_str(rq, "\r\nx-forwarded-proto: http\r\n\r\n");
    if (!ok) {
        local_response(x, 503, "Service Unavailable", "{\"error\":\"PAM worker pool unavailable\"}", true);
        return;
    }
    if (x->backend.fd >= 0 && x->route != route) {
        park_backend(x); /* still reusable from its last exchange */
    }
    x->retried = false;
    x->response_started = false;
    x->rs_close_backend = false;
    x->backend_reusable = false;
    if (x->backend.fd < 0) {
        if (!connect_backend(x, route)) {
            x->route = route;
            char why[160];
            snprintf(why, sizeof why, "%s (os error %d)", strerror(errno), errno);
            unavailable(x, why);
            return;
        }
    } else {
        x->backend_reused = true;
    }
    x->phase = P_PROXY;
}

/* The response head from the pool is complete. */
static bool begin_response(exchange *x, const head *h)
{
    flow *rs = &x->rs;
    const char *line = h->first;
    if (h->first_length < 12 || memcmp(line, "HTTP/1.", 7) != 0 || line[8] != ' ') {
        return false;
    }
    int status = (line[9] - '0') * 100 + (line[10] - '0') * 10 + (line[11] - '0');
    if (status < 100 || status > 999) {
        return false;
    }
    bool backend_http10 = line[7] == '0';
    int mode = F_NONE;
    uint64_t length = 0;
    if (!framing(h, false, &mode, &length)) {
        return false;
    }
    bool informational = status >= 100 && status < 200 && status != 101;
    if (x->head_request || status == 204 || status == 304 || (status >= 100 && status < 200)) {
        mode = status == 101 ? F_TUNNEL : F_NONE;
    }
    bool backend_close = backend_http10;
    bool says_close = false;
    bool has_date = false;
    rs->out_length = rs->out_sent = 0;
    bool ok = out_str(rs, "HTTP/1.1") && out_add(rs, line + 8, h->first_length - 8) && out_str(rs, "\r\n");
    for (size_t i = 0; ok && i < h->count; i++) {
        const header *y = &h->headers[i];
        if (name_is(y, "connection")) {
            says_close |= has_token(y, "close");
            backend_close |= says_close;
            if (backend_http10 && has_token(y, "keep-alive")) {
                backend_close = false;
            }
        } else if (name_is(y, "date")) {
            has_date = true;
        }
        char name[256];
        size_t n = y->name_length < sizeof name ? y->name_length : sizeof name;
        for (size_t k = 0; k < n; k++) {
            char c = y->name[k];
            name[k] = c >= 'A' && c <= 'Z' ? (char) (c + 32) : c;
        }
        ok = out_add(rs, name, n) && out_add(rs, ": ", 2) && out_add(rs, y->value, y->value_length) && out_add(rs, "\r\n", 2);
    }
    if (ok && !has_date && !informational && status != 101) {
        ok = out_str(rs, "date: ") && out_str(rs, date_header) && out_str(rs, "\r\n");
    }
    ok = ok && out_str(rs, "\r\n");
    if (!ok) {
        return false;
    }
    x->response_started = true;
    if (informational) {
        /* 100 Continue & co.: forwarded, the final response follows */
        rs->mode = F_NONE;
        rs->head_done = true;
        rs->body_done = true;
        rs->chunk_state = -1; /* marks an interim head */
        return true;
    }
    rs->mode = mode;
    rs->remaining = length;
    rs->head_done = true;
    rs->body_done = mode == F_NONE;
    x->rs_close_backend = backend_close;
    if (mode == F_CLOSE) {
        x->close_after = true; /* close-delimited: the client sees the end as a close */
    }
    if (says_close) {
        x->close_after = true; /* hyper closes after a response carrying `connection: close` */
    }
    if (status == 101) {
        x->phase = P_TUNNEL;
        x->rq.mode = F_TUNNEL;
        x->rq.head_done = true;
        x->rq.body_done = false;
        x->rq.remaining = 0;
    }
    return true;
}

static void update_interest(exchange *x)
{
    uint32_t client = 0, backend = 0;
    flow *rq = &x->rq, *rs = &x->rs;
    bool client_pending = rs->out_sent < rs->out_length || rs->forward > 0;
    bool backend_pending = rq->out_sent < rq->out_length || rq->forward > 0;
    switch (x->phase) {
    case P_HEAD:
        client = EPOLLIN;
        backend = EPOLLRDHUP; /* an attached idle backend that closes is dropped */
        break;
    case P_PROXY:
        if (!rq->body_done && !rq->eof) {
            client = EPOLLIN;
        } else {
            client = EPOLLRDHUP;
        }
        if (x->backend_connecting) {
            backend = EPOLLOUT;
        } else {
            backend = EPOLLIN | EPOLLRDHUP;
        }
        break;
    case P_TUNNEL:
        if (!rq->eof && (rq->buf == NULL || rq->end < rq->cap)) {
            client = EPOLLIN;
        }
        if (!rs->eof) {
            backend = EPOLLIN;
        }
        break;
    case P_LOCAL:
    case P_CLOSING:
        break;
    }
    if (client_pending) {
        client |= EPOLLOUT;
        client &= ~(uint32_t) EPOLLIN; /* back-pressure while the client is slow */
        if (x->phase == P_TUNNEL && !rq->eof) {
            client |= EPOLLIN;
        }
    }
    if (backend_pending && !x->backend_connecting && x->backend.fd >= 0) {
        backend |= EPOLLOUT;
    }
    /* no more room for client bytes: wait until the backend took some */
    if (rq->buf != NULL && rq->end == rq->cap && rq->start == 0 && x->phase != P_HEAD) {
        client &= ~(uint32_t) EPOLLIN;
    }
    if (rs->buf != NULL && rs->end == rs->cap && rs->start == 0) {
        backend &= ~(uint32_t) (EPOLLIN | EPOLLRDHUP);
    }
    watch(&x->client, client);
    if (x->backend.fd >= 0) {
        watch(&x->backend, backend);
    }
}

/* Moves bytes until nothing more can move. Returns false when x was freed. */
static bool pump(exchange *x)
{
    for (int round = 0; round < 64; round++) {
        flow *rq = &x->rq, *rs = &x->rs;
        bool progress = false;
        if (x->phase == P_HEAD) {
            if (rq->start == rq->end) {
                if (rq->eof) {
                    exchange_free(x);
                    return false;
                }
                break;
            }
            head h;
            int parsed = parse_head(rq->buf + rq->start, rq->end - rq->start, &h);
            if (parsed == 0) {
                if (rq->eof) {
                    exchange_free(x);
                    return false;
                }
                break;
            }
            x->idle_since = 0;
            if (parsed < 0) {
                local_response(x, parsed == -2 ? 431 : 400, parsed == -2 ? "Request Header Fields Too Large" : "Bad Request", "",
                               true);
                rq->start = rq->end;
            } else {
                rq->start += h.length;
                begin_request(x, &h);
            }
            progress = true;
        }
        if (x->phase == P_PROXY && rq->eof && !rq->body_done && rq->forward == 0) {
            exchange_abort(x); /* the client closed in the middle of its body */
            return false;
        }
        if (x->phase == P_PROXY || x->phase == P_TUNNEL) {
            classify(rq);
            if (rq->error) {
                x->close_after = true;
                if (!x->response_started) {
                    local_response(x, 400, "Bad Request", "", true);
                    close_backend(x);
                } else {
                    exchange_abort(x);
                    return false;
                }
                continue;
            }
            if (x->backend.fd >= 0 && !x->backend_connecting) {
                int moved = flush(rq, x->backend.fd);
                if (moved < 0) {
                    if (x->phase == P_TUNNEL) {
                        exchange_abort(x);
                        return false;
                    }
                    rs->eof = true; /* handled below as an early close */
                }
                progress |= moved > 0;
            }
            if (x->phase == P_TUNNEL && rq->eof && rq->forward == 0 && x->backend.fd >= 0) {
                shutdown(x->backend.fd, SHUT_WR);
            }
        }
        if (x->phase == P_PROXY || x->phase == P_TUNNEL) {
            if (x->phase == P_PROXY && !rs->head_done && rs->start < rs->end) {
                head h;
                int parsed = parse_head(rs->buf + rs->start, rs->end - rs->start, &h);
                if (parsed < 0 || (parsed == 1 && !begin_response(x, &h))) {
                    unavailable(x, "invalid response from the worker");
                    continue;
                }
                if (parsed == 1) {
                    rs->start += h.length;
                    progress = true;
                }
            }
            if (x->phase == P_PROXY && !rs->head_done && rs->eof) {
                /* closed before a response: a stale kept-alive connection is retried once */
                if (x->backend_reused && !x->retried && rq->mode == F_NONE && rs->start == rs->end) {
                    int route = x->route;
                    x->retried = true;
                    close_backend(x);
                    rq->out_sent = 0;
                    if (!connect_backend(x, route)) {
                        x->route = route;
                        char why[160];
                        snprintf(why, sizeof why, "%s (os error %d)", strerror(errno), errno);
                        unavailable(x, why);
                    }
                    continue;
                }
                unavailable(x, "connection closed before message completed");
                continue;
            }
            classify(rs);
            if (rs->error) {
                exchange_abort(x);
                return false;
            }
            int moved = flush(rs, x->client.fd);
            if (moved < 0) {
                exchange_abort(x);
                return false;
            }
            progress |= moved > 0;
            if (x->phase == P_TUNNEL) {
                if (rs->eof && rs->forward == 0) {
                    shutdown(x->client.fd, SHUT_WR);
                }
                if (rq->eof && rs->eof && rq->forward == 0 && rs->forward == 0) {
                    exchange_abort(x);
                    return false;
                }
            } else if (rs->head_done && rs->out_sent == rs->out_length && rs->chunk_state == -1) {
                /* interim response forwarded: wait for the final head */
                rs->head_done = false;
                rs->body_done = false;
                rs->chunk_state = CS_SIZE;
                rs->out_length = rs->out_sent = 0;
                progress = true;
            } else if (rs->head_done && rs->body_done && rs->forward == 0 && rs->out_sent == rs->out_length) {
                /* response complete */
                bool request_done = rq->body_done && rq->forward == 0 && rq->out_sent == rq->out_length;
                x->backend_reusable = request_done && !x->rs_close_backend && rs->mode != F_CLOSE && !rs->eof;
                if (!x->backend_reusable) {
                    close_backend(x);
                }
                if (!request_done || !x->client_keep_alive || x->close_after) {
                    exchange_free(x);
                    return false;
                }
                flow_next(rq);
                flow_next(rs);
                x->phase = P_HEAD;
                x->idle_since = now_ms();
                progress = true;
            } else if (rs->eof && !rs->body_done) {
                exchange_abort(x); /* truncated response */
                return false;
            }
        }
        if (x->phase == P_LOCAL) {
            int moved = flush(rs, x->client.fd);
            if (moved < 0) {
                exchange_free(x);
                return false;
            }
            if (rs->out_sent == rs->out_length) {
                /* a local answer to a request whose body is still coming closes */
                bool consumed = rq->body_done && rq->forward == 0;
                if (x->close_after || !x->client_keep_alive || !consumed) {
                    exchange_free(x);
                    return false;
                }
                flow_next(rq);
                flow_next(rs);
                x->phase = P_HEAD;
                x->idle_since = now_ms();
                progress = true;
            } else {
                progress |= moved > 0;
            }
            /* discard a body we will not forward */
        }
        if (!progress) {
            break;
        }
    }
    update_interest(x);
    return true;
}

static void on_client(exchange *x, uint32_t events)
{
    if (events & (EPOLLIN | EPOLLRDHUP | EPOLLHUP | EPOLLERR)) {
        if (x->phase == P_PROXY && (x->rq.body_done || x->rq.eof)) {
            if (events & (EPOLLRDHUP | EPOLLHUP | EPOLLERR)) {
                /* the client left while its request runs: cancel it (hyper drops the future) */
                exchange_abort(x);
                return;
            }
        } else if (x->phase != P_LOCAL && x->phase != P_CLOSING) {
            if (fill(&x->rq, x->client.fd) < 0) {
                exchange_abort(x);
                return;
            }
        }
    }
    pump(x);
}

static void on_backend(exchange *x, uint32_t events)
{
    if (x->backend_connecting) {
        if (!(events & (EPOLLOUT | EPOLLERR | EPOLLHUP))) {
            return;
        }
        int error = 0;
        socklen_t length = sizeof error;
        getsockopt(x->backend.fd, SOL_SOCKET, SO_ERROR, &error, &length);
        if (error != 0) {
            char why[160];
            snprintf(why, sizeof why, "%s (os error %d)", strerror(error), error);
            unavailable(x, why);
            pump(x);
            return;
        }
        x->backend_connecting = false;
    }
    if (events & (EPOLLIN | EPOLLRDHUP | EPOLLHUP | EPOLLERR)) {
        if (x->phase == P_HEAD) {
            /* the attached idle backend closed: forget it */
            close_backend(x);
            update_interest(x);
            return;
        }
        if (fill(&x->rs, x->backend.fd) < 0) {
            x->rs.eof = true;
        }
    }
    pump(x);
}

static void on_accept(void)
{
    for (int i = 0; i < 128; i++) {
        struct sockaddr_storage address;
        socklen_t length = sizeof address;
        int fd = accept4(listener.fd, (struct sockaddr *) &address, &length, SOCK_NONBLOCK | SOCK_CLOEXEC);
        if (fd < 0) {
            if (errno == EINTR || errno == ECONNABORTED) {
                continue;
            }
            if (errno == EMFILE || errno == ENFILE || errno == ENOBUFS || errno == ENOMEM) {
                watch(&listener, 0);
                accept_paused = true;
            }
            return;
        }
        exchange *x = calloc(1, sizeof *x);
        if (x == NULL) {
            close(fd);
            continue;
        }
        int one = 1;
        setsockopt(fd, IPPROTO_TCP, TCP_NODELAY, &one, sizeof one);
        x->client = (peer){{K_CLIENT}, fd, 0};
        x->backend = (peer){{K_BACKEND}, -1, 0};
        x->route = -1;
        x->phase = P_HEAD;
        x->idle_since = now_ms();
        if (address.ss_family == AF_INET6) {
            inet_ntop(AF_INET6, &((struct sockaddr_in6 *) &address)->sin6_addr, x->peer_ip, sizeof x->peer_ip);
        } else {
            inet_ntop(AF_INET, &((struct sockaddr_in *) &address)->sin_addr, x->peer_ip, sizeof x->peer_ip);
        }
        x->next = exchanges;
        if (exchanges != NULL) {
            exchanges->prev = x;
        }
        exchanges = x;
        exchange_count++;
        update_interest(x);
    }
}

void pamc_ingress_reap(void)
{
    while (graveyard != NULL) {
        exchange *x = graveyard;
        graveyard = x->next;
        free(x);
    }
}

void pamc_ingress_event(cp_handle *handle, uint32_t events)
{
    switch (handle->kind) {
    case K_LISTENER:
        on_accept();
        break;
    case K_CLIENT: {
        exchange *x = (exchange *) ((char *) handle - offsetof(exchange, client));
        if (!x->dead && x->client.fd >= 0) {
            on_client(x, events);
        }
        break;
    }
    case K_BACKEND: {
        exchange *x = (exchange *) ((char *) handle - offsetof(exchange, backend));
        if (!x->dead && x->backend.fd >= 0) {
            on_backend(x, events);
        }
        break;
    }
    default:
        break;
    }
}

int pamc_ingress_bind(const struct sockaddr *address, socklen_t length)
{
    int fd = socket(address->sa_family, SOCK_STREAM | SOCK_NONBLOCK | SOCK_CLOEXEC, 0);
    if (fd < 0) {
        return -1;
    }
    int one = 1;
    setsockopt(fd, SOL_SOCKET, SO_REUSEADDR, &one, sizeof one);
    if (bind(fd, address, length) != 0 || listen(fd, 1024) != 0) {
        int code = errno;
        close(fd);
        errno = code;
        return -1;
    }
    return fd;
}

bool pamc_ingress_start(int epoll, int listen_fd)
{
    epoll_fd = epoll;
    route_count = pamc_pool_count();
    routes = calloc(route_count > 0 ? route_count : 1, sizeof *routes);
    if (routes == NULL) {
        return false;
    }
    for (size_t i = 0; i < route_count; i++) {
        routes[i].pool = pamc_pool_get(i);
        routes[i].idle = calloc(POOL_IDLE_MAX, sizeof(idle_conn));
        if (routes[i].idle == NULL) {
            return false;
        }
    }
    update_date();
    listener.fd = listen_fd;
    listener.interest = 0;
    watch(&listener, EPOLLIN);
    return true;
}

void pamc_ingress_tick(uint64_t now)
{
    if (now - last_second < 1000) {
        return;
    }
    last_second = now;
    update_date();
    if (accept_paused && listener.fd >= 0 && !draining) {
        accept_paused = false;
        watch(&listener, EPOLLIN);
    }
    for (size_t r = 0; r < route_count; r++) {
        route_pool *rp = &routes[r];
        size_t kept = 0;
        for (size_t i = 0; i < rp->idle_count; i++) {
            if (now - rp->idle[i].since >= POOL_IDLE_MS) {
                close(rp->idle[i].fd);
            } else {
                rp->idle[kept++] = rp->idle[i];
            }
        }
        rp->idle_count = kept;
    }
    exchange *x = exchanges;
    while (x != NULL) {
        exchange *next = x->next;
        if (x->phase == P_HEAD && x->idle_since != 0 && now - x->idle_since >= CLIENT_IDLE_MS) {
            exchange_free(x);
        }
        x = next;
    }
}

bool pamc_ingress_drain(void)
{
    if (!draining) {
        draining = true;
        if (listener.fd >= 0) {
            forget(&listener);
            close(listener.fd);
            listener.fd = -1;
        }
    }
    bool active = false;
    exchange *x = exchanges;
    while (x != NULL) {
        exchange *next = x->next;
        if (x->phase == P_HEAD && x->rq.start == x->rq.end) {
            exchange_free(x); /* idle keep-alive: closed by the graceful shutdown */
        } else if (x->phase != P_TUNNEL) {
            active = true;
        }
        x = next;
    }
    return !active;
}

void pamc_ingress_close_all(void)
{
    while (exchanges != NULL) {
        exchange_abort(exchanges);
    }
    pamc_ingress_reap();
    for (size_t r = 0; r < route_count; r++) {
        for (size_t i = 0; i < routes[r].idle_count; i++) {
            close(routes[r].idle[i].fd);
        }
        free(routes[r].idle);
    }
    free(routes);
    routes = NULL;
    route_count = 0;
    if (listener.fd >= 0) {
        forget(&listener);
        close(listener.fd);
        listener.fd = -1;
    }
}
