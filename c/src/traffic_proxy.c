/*
 * `pam __traffic_proxy CONFIG STATE METRICS`: the weighted release ingress of
 * src/traffic.rs (traffic:start spawns it; the PHP side owns the config, the
 * state checks and the CLI).
 *
 * One process, one epoll loop, like Rust's current-thread runtime:
 *
 *  - Clients speak HTTP/1.1 or HTTP/2 (ALPN h2 on TLS, h2c with prior
 *    knowledge on cleartext: hyper-util's auto server). TLS 1.2/1.3 is
 *    terminated here from the certificate and key named in the private config.
 *  - Each request goes to stable or candidate: the first two bytes of
 *    sha256(pam_affinity cookie, else the peer IP, then the path) mod 10000
 *    below the candidate weight pick the candidate. It is forwarded as
 *    HTTP/1.1 (hyper-util's legacy client) with x-forwarded-for and
 *    x-forwarded-proto inserted and x-pam-release removed; the response comes
 *    back with x-pam-release: stable|candidate. Heads are re-serialized the
 *    way hyper does (lowercase names, HeaderMap order, date, connection,
 *    chunked bodies re-framed with uppercase sizes). A 101 response turns the
 *    connection into a raw tunnel. A release that cannot be reached, or that
 *    closes before its response head, is answered 503
 *    {"error":"PAM release unavailable"}.
 *  - Backend connections are kept alive per release address (hyper's pool,
 *    90 s idle). A request on a reused connection that closes before any
 *    answer is sent again once (hyper's retry of canceled requests).
 *  - Every 200 ms the config is checked: a valid config with a higher
 *    generation replaces the routing and resets the per-generation counters,
 *    which are published to METRICS every 500 ms (when they changed).
 *  - STATE is a MasterState of this process, published once the listener and
 *    the TLS identity are ready and removed on exit. SIGTERM stops accepting,
 *    closes idle connections, sends GOAWAY to HTTP/2 clients and waits for
 *    in-flight requests (with TLS 30 s at most, as axum_server; tunnels do
 *    not hold the exit).
 *
 * Like Rust: no limit on client connections, no idle or header timeout, no
 * connect timeout towards the releases (a TLS handshake has 10 s, as
 * axum_server's), and no per-request logging.
 */
#define _GNU_SOURCE
#include <arpa/inet.h>
#include <errno.h>
#include <fcntl.h>
#include <inttypes.h>
#include <limits.h>
#include <netinet/in.h>
#include <netinet/tcp.h>
#include <signal.h>
#include <stdbool.h>
#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <strings.h>
#include <sys/epoll.h>
#include <sys/socket.h>
#include <sys/stat.h>
#include <time.h>
#include <unistd.h>

#include <malloc.h>
#include <nghttp2/nghttp2.h>
#include <openssl/err.h>
#include <openssl/evp.h>
#include <openssl/ssl.h>

#include "jsondom.h"
#include "pamc.h"

#define READ_CHUNK (16 * 1024)
#define MAX_HEAD (64 * 1024)
#define MAX_HEADERS 100
#define HIGH_WATER (256 * 1024)
#define CONFIG_INTERVAL_MS 200
#define METRICS_INTERVAL_MS 500
#define SHUTDOWN_GRACE_MS 30000 /* axum_server (TLS); plain axum::serve waits without a cap */
#define HANDSHAKE_TIMEOUT_MS 10000 /* axum_server RustlsAcceptor */
#define POOL_IDLE_MS 90000
#define POOL_IDLE_MAX 1024
#define MAX_CONFIG_BYTES 65536
#define MAX_TLS_FILE_BYTES (4 * 1024 * 1024)
#define H2_WINDOW 1048576
#define H2_PREFACE "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n"
#define H2_PREFACE_LENGTH 24

enum { K_LISTENER = 1, K_CLIENT, K_BACKEND };
enum { F_NONE, F_LENGTH, F_CHUNKED, F_CLOSE };
enum { CS_SIZE, CS_EXT, CS_SIZE_LF, CS_DATA, CS_DATA_CR, CS_DATA_LF, CS_TRAILER_START, CS_TRAILER, CS_END_LF };
enum { P_HANDSHAKE, P_HEAD, P_PROXY, P_TUNNEL, P_LOCAL, P_H2 };

/* ---- small pieces ---- */

typedef struct bytes {
    char *data;
    size_t start, end, cap;
} bytes;

static size_t blen(const bytes *b)
{
    return b->end - b->start;
}

static bool breserve(bytes *b, size_t n)
{
    if (b->start == b->end) {
        b->start = b->end = 0;
    }
    if (b->cap - b->end >= n) {
        return true;
    }
    if (b->start > 0) {
        memmove(b->data, b->data + b->start, b->end - b->start);
        b->end -= b->start;
        b->start = 0;
        if (b->cap - b->end >= n) {
            return true;
        }
    }
    size_t cap = b->cap > 0 ? b->cap : 4096;
    while (cap - b->end < n) {
        cap *= 2;
    }
    char *grown = realloc(b->data, cap);
    if (grown == NULL) {
        return false;
    }
    b->data = grown;
    b->cap = cap;
    return true;
}

static bool bput(bytes *b, const void *data, size_t n)
{
    if (n == 0) {
        return true;
    }
    if (!breserve(b, n)) {
        return false;
    }
    memcpy(b->data + b->end, data, n);
    b->end += n;
    return true;
}

static bool bputs(bytes *b, const char *text)
{
    return bput(b, text, strlen(text));
}

static void bconsume(bytes *b, size_t n)
{
    b->start += n;
    if (b->start == b->end) {
        b->start = b->end = 0;
    }
}

static void bfree(bytes *b)
{
    free(b->data);
    memset(b, 0, sizeof *b);
}

/* Idle connections hold no buffers. */
static void btrim(bytes *b)
{
    if (b->start == b->end && b->cap > 0) {
        bfree(b);
    }
}

typedef struct address {
    struct sockaddr_storage sa;
    socklen_t length;
    char text[64];
} address;

typedef struct config {
    uint64_t generation;
    address listen, stable, candidate;
    bool has_candidate;
    unsigned weight;
    bool tls;
    char certificate[PATH_MAX];
    char private_key[PATH_MAX];
} config;

typedef struct counters {
    uint64_t generation;
    uint64_t stable_requests, stable_errors, stable_latency;
    uint64_t candidate_requests, candidate_errors, candidate_latency;
} counters;

typedef struct peer {
    int kind;
    int fd;
    uint32_t interest;
} peer;

typedef struct decoder {
    int mode;
    uint64_t remaining;
    uint64_t chunk;
    int state;
    bool done;
    bool error;
} decoder;

struct conn;

/* One request on its way to a release and back. */
typedef struct upstream {
    peer backend;
    struct conn *conn;
    int32_t stream_id;          /* HTTP/2 stream, 0 for HTTP/1 */
    struct upstream *next;      /* the HTTP/2 streams of a connection */
    address target;
    bool candidate;
    uint64_t generation;
    uint64_t started_us;
    bool observed;
    bool connecting;
    bool reused;
    bool retried;
    bool failed;                /* backend I/O error */
    bytes to;                   /* request bytes for the backend */
    bytes head_copy;            /* the request head, for one retry on a reused connection */
    bool sent_any;              /* the request has a body: no retry */
    decoder rq;                 /* request body decoding (HTTP/1 clients) */
    bool rq_chunked_out;        /* the body goes out chunked */
    bool rq_done;               /* the whole request is queued in `to` */
    bytes from;                 /* bytes read from the backend */
    bool from_eof;
    bool head_done;
    int status;
    decoder rs;                 /* response body decoding */
    bool rs_rechunk;            /* HTTP/1.1 client: frame pieces chunked */
    bool rs_raw_close;          /* HTTP/1.0 client: close-delimited as is */
    bool reusable;              /* framed response, no connection: close */
    bool tunnel;
    /* HTTP/2 */
    bytes body;                 /* decoded response body for DATA frames */
    bool body_eof;
    bool deferred;
    bool answered;              /* a response (or a reset) went to the stream */
    bool dead;
} upstream;

typedef struct conn {
    peer client;
    struct conn *next, *prev;
    int phase;
    uint64_t accepted_ms;
    SSL *ssl;
    bool read_wants_write;
    bool write_wants_read;
    bytes in;
    bytes out;
    bool in_eof;
    bool served;
    bool tls_h2;
    char peer_ip[INET6_ADDRSTRLEN];
    /* HTTP/1 exchange */
    upstream *up;
    upstream *spare;            /* the last exchange, its backend kept for the next request */
    bool keep_alive;
    bool close_after;
    bool http10;
    bool head_request;
    bool expect_continue;
    bool response_started;
    /* HTTP/2 */
    nghttp2_session *h2;
    upstream *streams;
    bool h2_window_sent;
    bool h2_goaway;
    bool dead;
} conn;

typedef struct idle_backend {
    int fd;
    uint64_t since;
    char target[64];
} idle_backend;

static int epoll_fd = -1;
static peer listener = {K_LISTENER, -1, 0};
static conn *conns;
static conn *graveyard;
static upstream *upstream_graveyard;
static size_t conn_count;
static bool trim_pending;
static bool accept_paused;
static bool draining;
static volatile sig_atomic_t stop_requested;
static char date_header[64];
static SSL_CTX *tls_ctx;
static config current;
static counters metrics;
static bool metrics_dirty = true;
static idle_backend idle_pool[POOL_IDLE_MAX];
static size_t idle_count;
static const char *config_path, *state_path, *metrics_path;
static struct stat config_stamp;
static bool config_stamp_valid;

static uint64_t now_us(void)
{
    struct timespec ts;
    clock_gettime(CLOCK_MONOTONIC, &ts);
    return (uint64_t) ts.tv_sec * 1000000u + (uint64_t) ts.tv_nsec / 1000u;
}

static uint64_t now_ms(void)
{
    return now_us() / 1000u;
}

static uint64_t epoch_ms(void)
{
    struct timespec ts;
    clock_gettime(CLOCK_REALTIME, &ts);
    return (uint64_t) ts.tv_sec * 1000u + (uint64_t) ts.tv_nsec / 1000000u;
}

static void update_date(void)
{
    time_t now = time(NULL);
    struct tm tm;
    gmtime_r(&now, &tm);
    strftime(date_header, sizeof date_header, "%a, %d %b %Y %H:%M:%S GMT", &tm);
}

static void on_stop(int signal_number)
{
    (void) signal_number;
    stop_requested = 1;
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

/* ---- addresses and config (src/traffic.rs read_config/validate_config) ---- */

/* Rust SocketAddr::from_str: "a.b.c.d:port" or "[v6]:port"; text gets the canonical form. */
static bool parse_address(const char *value, address *out)
{
    memset(out, 0, sizeof *out);
    char host[64];
    const char *port_text;
    bool v6 = value[0] == '[';
    if (v6) {
        const char *close = strchr(value, ']');
        if (close == NULL || close[1] != ':' || (size_t) (close - value - 1) >= sizeof host) {
            return false;
        }
        memcpy(host, value + 1, (size_t) (close - value - 1));
        host[close - value - 1] = '\0';
        port_text = close + 2;
    } else {
        const char *colon = strrchr(value, ':');
        if (colon == NULL || (size_t) (colon - value) >= sizeof host) {
            return false;
        }
        memcpy(host, value, (size_t) (colon - value));
        host[colon - value] = '\0';
        port_text = colon + 1;
    }
    if (*port_text == '\0' || strlen(port_text) > 5) {
        return false;
    }
    unsigned long port = 0;
    for (const char *p = port_text; *p != '\0'; p++) {
        if (*p < '0' || *p > '9') {
            return false;
        }
        port = port * 10 + (unsigned long) (*p - '0');
    }
    if (port > 65535) {
        return false;
    }
    char canonical[INET6_ADDRSTRLEN];
    if (v6) {
        struct sockaddr_in6 *in6 = (struct sockaddr_in6 *) &out->sa;
        if (inet_pton(AF_INET6, host, &in6->sin6_addr) != 1) {
            return false;
        }
        in6->sin6_family = AF_INET6;
        in6->sin6_port = htons((uint16_t) port);
        out->length = sizeof *in6;
        inet_ntop(AF_INET6, &in6->sin6_addr, canonical, sizeof canonical);
        snprintf(out->text, sizeof out->text, "[%s]:%lu", canonical, port);
    } else {
        struct sockaddr_in *in4 = (struct sockaddr_in *) &out->sa;
        if (inet_pton(AF_INET, host, &in4->sin_addr) != 1) {
            return false;
        }
        in4->sin_family = AF_INET;
        in4->sin_port = htons((uint16_t) port);
        out->length = sizeof *in4;
        inet_ntop(AF_INET, &in4->sin_addr, canonical, sizeof canonical);
        snprintf(out->text, sizeof out->text, "%s:%lu", canonical, port);
    }
    return true;
}

static bool same_address(const address *a, const address *b)
{
    return strcmp(a->text, b->text) == 0;
}

static bool loopback(const address *a)
{
    if (a->sa.ss_family == AF_INET) {
        return (ntohl(((const struct sockaddr_in *) &a->sa)->sin_addr.s_addr) >> 24) == 127;
    }
    return IN6_IS_ADDR_LOOPBACK(&((const struct sockaddr_in6 *) &a->sa)->sin6_addr);
}

static bool unspecified(const address *a)
{
    if (a->sa.ss_family == AF_INET) {
        return ((const struct sockaddr_in *) &a->sa)->sin_addr.s_addr == 0;
    }
    return IN6_IS_ADDR_UNSPECIFIED(&((const struct sockaddr_in6 *) &a->sa)->sin6_addr);
}

static bool tls_file_valid(const char *path)
{
    struct stat st;
    return lstat(path, &st) == 0 && S_ISREG(st.st_mode) && st.st_size > 0 && st.st_size <= MAX_TLS_FILE_BYTES;
}

static bool optional_u64(const jnode *node, int64_t max)
{
    return node == NULL || node->type == J_NULL || (node->type == J_NUMBER && node->is_integer && node->integer >= 0
                                                     && node->integer <= max);
}

/* read_config() + validate_config(): false with a message on any contract violation. */
static bool load_config(const char *path, config *out, char *error, size_t error_size)
{
    /* open first (no symlink, no FIFO wait), then check the opened file: no stat/open race */
    struct stat st;
    int fd = open(path, O_RDONLY | O_CLOEXEC | O_NOFOLLOW | O_NONBLOCK);
    if (fd < 0 && errno == ELOOP) {
        snprintf(error, error_size, "invalid traffic config %s", path);
        return false;
    }
    if (fd < 0 || fstat(fd, &st) != 0) {
        int code = errno;
        if (fd >= 0) {
            close(fd);
        }
        snprintf(error, error_size, "cannot read traffic config %s: %s (os error %d)", path, strerror(code), code);
        return false;
    }
    if (!S_ISREG(st.st_mode) || st.st_size > MAX_CONFIG_BYTES) {
        close(fd);
        snprintf(error, error_size, "invalid traffic config %s", path);
        return false;
    }
    char text[MAX_CONFIG_BYTES + 1];
    ssize_t got = read(fd, text, sizeof text - 1);
    int read_error = errno;
    close(fd);
    if (got < 0) {
        errno = read_error;
        snprintf(error, error_size, "cannot read traffic config %s: %s (os error %d)", path, strerror(errno), errno);
        return false;
    }
    text[got] = '\0';
    jdoc doc;
    if (!jdoc_parse(&doc, text, (size_t) got) || doc.root == NULL || doc.root->type != J_OBJECT) {
        if (doc.root != NULL || doc.arena != NULL) {
            jdoc_free(&doc);
        }
        snprintf(error, error_size, "invalid traffic config: malformed JSON");
        return false;
    }
    static const char *const known[] = {"schemaVersion", "generation", "name", "listen", "stable", "candidate",
                                        "candidateWeightBasisPoints", "rolloutPhaseCode", "rolloutDeadlineMillis",
                                        "lastRolloutDecisionCode", "lastEvaluatedAtMillis", "lastEvaluatedCandidateRequests",
                                        "lastEvaluatedCandidateErrors", "tlsCertificate", "tlsPrivateKey", NULL};
    bool ok = true;
    for (const jnode *member = doc.root->first; member != NULL && ok; member = member->next) {
        bool found = false;
        for (size_t i = 0; known[i] != NULL && !found; i++) {
            found = strlen(known[i]) == member->key_length && memcmp(known[i], member->key, member->key_length) == 0;
        }
        ok = found;
    }
    const jnode *schema = jobj_get(doc.root, "schemaVersion"), *generation = jobj_get(doc.root, "generation"),
                *name = jobj_get(doc.root, "name"), *listen = jobj_get(doc.root, "listen"),
                *stable = jobj_get(doc.root, "stable"), *candidate = jobj_get(doc.root, "candidate"),
                *weight = jobj_get(doc.root, "candidateWeightBasisPoints"), *phase = jobj_get(doc.root, "rolloutPhaseCode"),
                *decision = jobj_get(doc.root, "lastRolloutDecisionCode"),
                *certificate = jobj_get(doc.root, "tlsCertificate"), *key = jobj_get(doc.root, "tlsPrivateKey");
    config c;
    memset(&c, 0, sizeof c);
    ok = ok && schema != NULL && optional_u64(schema, 255) && schema->type == J_NUMBER && generation != NULL
         && generation->type == J_NUMBER && optional_u64(generation, INT64_MAX) && name != NULL && name->type == J_STRING
         && listen != NULL && listen->type == J_STRING && stable != NULL && stable->type == J_STRING
         && (candidate == NULL || candidate->type == J_NULL || candidate->type == J_STRING) && weight != NULL
         && weight->type == J_NUMBER && optional_u64(weight, 65535) && optional_u64(phase, 255)
         && optional_u64(jobj_get(doc.root, "rolloutDeadlineMillis"), INT64_MAX) && optional_u64(decision, 255)
         && optional_u64(jobj_get(doc.root, "lastEvaluatedAtMillis"), INT64_MAX)
         && optional_u64(jobj_get(doc.root, "lastEvaluatedCandidateRequests"), INT64_MAX)
         && optional_u64(jobj_get(doc.root, "lastEvaluatedCandidateErrors"), INT64_MAX)
         && (certificate == NULL || certificate->type == J_NULL || certificate->type == J_STRING)
         && (key == NULL || key->type == J_NULL || key->type == J_STRING);
    if (!ok) {
        jdoc_free(&doc);
        snprintf(error, error_size, "invalid traffic config: unexpected field or type");
        return false;
    }
    if (!parse_address(listen->string, &c.listen) || !parse_address(stable->string, &c.stable)
        || (candidate != NULL && candidate->type == J_STRING && !parse_address(candidate->string, &c.candidate))) {
        jdoc_free(&doc);
        snprintf(error, error_size, "invalid traffic config: invalid socket address syntax");
        return false;
    }
    c.has_candidate = candidate != NULL && candidate->type == J_STRING;
    c.generation = (uint64_t) generation->integer;
    c.weight = (unsigned) weight->integer;
    int64_t phase_code = phase != NULL && phase->type == J_NUMBER ? phase->integer : 1;
    int64_t decision_code = decision != NULL && decision->type == J_NUMBER ? decision->integer : 0;
    bool has_certificate = certificate != NULL && certificate->type == J_STRING;
    bool has_key = key != NULL && key->type == J_STRING;
    if (has_certificate) {
        snprintf(c.certificate, sizeof c.certificate, "%s", certificate->string);
    }
    if (has_key) {
        snprintf(c.private_key, sizeof c.private_key, "%s", key->string);
    }
    int64_t schema_version = schema->integer;
    jdoc_free(&doc);
    const char *problem = NULL;
    if (schema_version != 1 || c.generation == 0) {
        problem = "unsupported traffic config contract";
    } else if (c.weight > 10000) {
        problem = "candidate weight must be 0-10000 basis points";
    } else if (phase_code < 1 || phase_code > 4 || (decision != NULL && decision->type == J_NUMBER
                                                     && (decision_code < 1 || decision_code > 4))) {
        problem = "unsupported traffic rollout state";
    } else if (!c.has_candidate && c.weight != 0) {
        problem = "candidate weight requires a candidate upstream";
    } else if (same_address(&c.listen, &c.stable) || (c.has_candidate && same_address(&c.candidate, &c.listen))) {
        problem = "traffic ingress cannot proxy to its own listener";
    } else if (has_certificate && has_key) {
        if (!tls_file_valid(c.certificate)) {
            problem = "traffic TLS certificate must be a non-empty regular file up to 4 MiB";
        } else if (!tls_file_valid(c.private_key)) {
            problem = "traffic TLS private key must be a non-empty regular file up to 4 MiB";
        } else if (strcmp(c.certificate, c.private_key) == 0) {
            problem = "traffic TLS certificate and private key must be different files";
        }
    } else if (has_certificate || has_key) {
        problem = "traffic TLS requires both certificate and private key";
    }
    if (problem == NULL && !loopback(&c.listen) && (unspecified(&c.stable) || (c.has_candidate && unspecified(&c.candidate)))) {
        problem = "public traffic ingress requires explicit upstream addresses";
    }
    if (problem != NULL) {
        snprintf(error, error_size, "%s", problem);
        return false;
    }
    c.tls = has_certificate;
    *out = c;
    return true;
}

static bool same_stamp(const struct stat *a, const struct stat *b)
{
    return a->st_ino == b->st_ino && a->st_dev == b->st_dev && a->st_size == b->st_size
           && a->st_mtim.tv_sec == b->st_mtim.tv_sec && a->st_mtim.tv_nsec == b->st_mtim.tv_nsec
           && a->st_ctim.tv_sec == b->st_ctim.tv_sec && a->st_ctim.tv_nsec == b->st_ctim.tv_nsec;
}

static void reset_counters(uint64_t generation)
{
    memset(&metrics, 0, sizeof metrics);
    metrics.generation = generation;
    metrics_dirty = true;
}

/* The config watcher: adopts a valid config with a higher generation. */
static void reload_config(void)
{
    struct stat st;
    if (stat(config_path, &st) != 0 || (config_stamp_valid && same_stamp(&st, &config_stamp))) {
        return;
    }
    config next;
    char error[512];
    if (!load_config(config_path, &next, error, sizeof error)) {
        return;
    }
    config_stamp = st;
    config_stamp_valid = true;
    if (next.generation > current.generation) {
        reset_counters(next.generation);
        current = next;
    }
}

static void observe(upstream *u, bool error)
{
    if (u->observed) {
        return;
    }
    u->observed = true;
    if (u->generation != metrics.generation) {
        return;
    }
    uint64_t latency = now_us() - u->started_us;
    if (u->candidate) {
        metrics.candidate_requests++;
        metrics.candidate_errors += error ? 1 : 0;
        metrics.candidate_latency += latency;
    } else {
        metrics.stable_requests++;
        metrics.stable_errors += error ? 1 : 0;
        metrics.stable_latency += latency;
    }
    metrics_dirty = true;
}

/* Path::with_extension("tmp-PID") */
static void temporary_path(const char *path, char *out, size_t size)
{
    snprintf(out, size, "%s", path);
    char *name = strrchr(out, '/');
    name = name == NULL ? out : name + 1;
    char *dot = strrchr(name, '.');
    if (dot != NULL && dot != name) {
        *dot = '\0';
    }
    size_t length = strlen(out);
    snprintf(out + length, size - length, ".tmp-%d", (int) getpid());
}

static bool publish_file(const char *path, const char *text, size_t length)
{
    char temporary[PATH_MAX + 32];
    temporary_path(path, temporary, sizeof temporary);
    int fd = open(temporary, O_WRONLY | O_CREAT | O_TRUNC | O_CLOEXEC | O_NOFOLLOW, 0600);
    if (fd < 0) {
        return false;
    }
    bool ok = write(fd, text, length) == (ssize_t) length && fchmod(fd, 0600) == 0;
    close(fd);
    if (!ok || rename(temporary, path) != 0) {
        unlink(temporary);
        return false;
    }
    return true;
}

static void write_metrics(bool force)
{
    if (!metrics_dirty && !force) {
        return;
    }
    char json[512];
    int n = snprintf(json, sizeof json,
                     "{\"schemaVersion\":1,\"generation\":%" PRIu64 ",\"stableRequests\":%" PRIu64 ",\"stableErrors\":%" PRIu64
                     ",\"stableLatencyMicros\":%" PRIu64 ",\"candidateRequests\":%" PRIu64 ",\"candidateErrors\":%" PRIu64
                     ",\"candidateLatencyMicros\":%" PRIu64 "}",
                     metrics.generation, metrics.stable_requests, metrics.stable_errors, metrics.stable_latency,
                     metrics.candidate_requests, metrics.candidate_errors, metrics.candidate_latency);
    if (publish_file(metrics_path, json, (size_t) n)) {
        metrics_dirty = false;
    }
}

static bool process_start(pid_t pid, unsigned long long *start)
{
    char path[64], buffer[1024];
    snprintf(path, sizeof path, "/proc/%d/stat", (int) pid);
    int fd = open(path, O_RDONLY | O_CLOEXEC);
    if (fd < 0) {
        return false;
    }
    ssize_t got = read(fd, buffer, sizeof buffer - 1);
    close(fd);
    if (got <= 0) {
        return false;
    }
    buffer[got] = '\0';
    char *p = strrchr(buffer, ')');
    if (p == NULL || p[1] != ' ') {
        return false;
    }
    p += 2;
    for (int field = 0; field < 19; field++) {
        p = strchr(p, ' ');
        if (p == NULL) {
            return false;
        }
        p++;
    }
    char *end;
    *start = strtoull(p, &end, 10);
    return end != p;
}

/* ReadyState::publish(): a MasterState of this process. */
static bool publish_ready(void)
{
    unsigned long long start = 0;
    char start_text[32] = "null";
    if (process_start(getpid(), &start)) {
        snprintf(start_text, sizeof start_text, "%llu", start);
    }
    char json[1024];
    int n = snprintf(json, sizeof json,
                     "{\n  \"version\": 1,\n  \"pid\": %d,\n  \"processStart\": %s,\n  \"workers\": 1,\n  \"adminAddress\": null,\n"
                     "  \"startedAtMillis\": %" PRIu64 ",\n  \"workerSpawnSpreadMillis\": null,\n  \"workerStartupP95Millis\": null,\n"
                     "  \"workerStartupMaxMillis\": null,\n  \"workerStartupPhaseP95Millis\": null\n}",
                     (int) getpid(), start_text, epoch_ms());
    return publish_file(state_path, json, (size_t) n);
}

/* ---- client I/O (plain or TLS) ---- */

/* >0 bytes, 0 EOF, -1 would block, -2 error */
static ssize_t client_recv(conn *c, char *buffer, size_t size)
{
    if (c->ssl == NULL) {
        for (;;) {
            ssize_t got = recv(c->client.fd, buffer, size, MSG_DONTWAIT);
            if (got >= 0) {
                return got;
            }
            if (errno == EINTR) {
                continue;
            }
            return errno == EAGAIN || errno == EWOULDBLOCK ? -1 : -2;
        }
    }
    c->read_wants_write = false;
    int got = SSL_read(c->ssl, buffer, (int) (size > INT_MAX ? INT_MAX : size));
    if (got > 0) {
        return got;
    }
    switch (SSL_get_error(c->ssl, got)) {
    case SSL_ERROR_WANT_READ:
        return -1;
    case SSL_ERROR_WANT_WRITE:
        c->read_wants_write = true;
        return -1;
    case SSL_ERROR_ZERO_RETURN:
        return 0;
    default:
        ERR_clear_error();
        return -2;
    }
}

/* >0 bytes, -1 would block, -2 error */
static ssize_t client_send(conn *c, const char *data, size_t size)
{
    if (c->ssl == NULL) {
        for (;;) {
            ssize_t sent = send(c->client.fd, data, size, MSG_NOSIGNAL | MSG_DONTWAIT);
            if (sent > 0) {
                return sent;
            }
            if (sent < 0 && errno == EINTR) {
                continue;
            }
            return sent < 0 && (errno == EAGAIN || errno == EWOULDBLOCK) ? -1 : -2;
        }
    }
    c->write_wants_read = false;
    int sent = SSL_write(c->ssl, data, (int) (size > INT_MAX ? INT_MAX : size));
    if (sent > 0) {
        return sent;
    }
    switch (SSL_get_error(c->ssl, sent)) {
    case SSL_ERROR_WANT_WRITE:
        return -1;
    case SSL_ERROR_WANT_READ:
        c->write_wants_read = true;
        return -1;
    default:
        ERR_clear_error();
        return -2;
    }
}

/* Reads what the client has, up to `limit` buffered bytes. A short read
 * ends it: epoll is level-triggered and reports what is left (TLS records
 * already buffered by OpenSSL are read here). False: error. */
static bool fill_client(conn *c, size_t limit)
{
    while (!c->in_eof && blen(&c->in) < limit) {
        if (!breserve(&c->in, READ_CHUNK)) {
            return false;
        }
        size_t space = c->in.cap - c->in.end;
        ssize_t got = client_recv(c, c->in.data + c->in.end, space);
        if (got == -1) {
            return true;
        }
        if (got < 0) {
            return false;
        }
        if (got == 0) {
            c->in_eof = true;
            return true;
        }
        c->in.end += (size_t) got;
        if ((size_t) got < space && (c->ssl == NULL || !SSL_has_pending(c->ssl))) {
            return true;
        }
    }
    return true;
}

/* Writes c->out. -1: error, else whether everything went out. */
static int flush_client(conn *c)
{
    while (blen(&c->out) > 0) {
        ssize_t sent = client_send(c, c->out.data + c->out.start, blen(&c->out));
        if (sent == -1) {
            return 0;
        }
        if (sent < 0) {
            return -1;
        }
        bconsume(&c->out, (size_t) sent);
    }
    btrim(&c->out);
    return 1;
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
        i++;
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
    if ((size_t) (end - data) >= MAX_HEAD) {
        return -2;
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
            for (const char *q = value; q < value_end; q++) {
                unsigned char c = (unsigned char) *q;
                if ((c < ' ' && c != '\t') || c == 127) {
                    return -1;
                }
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

static bool same_name(const header *a, const header *b)
{
    return a->name_length == b->name_length && strncasecmp(a->name, b->name, a->name_length) == 0;
}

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

static bool parse_length(const char *value, size_t length, uint64_t *out)
{
    if (length == 0 || length > 19) {
        return false;
    }
    uint64_t parsed = 0;
    for (size_t i = 0; i < length; i++) {
        if (value[i] < '0' || value[i] > '9') {
            return false;
        }
        parsed = parsed * 10 + (uint64_t) (value[i] - '0');
    }
    *out = parsed;
    return true;
}

/* Body framing of a head: F_NONE/F_LENGTH/F_CHUNKED/F_CLOSE; false: invalid. */
static bool framing(const head *h, bool request, bool http10, int *mode, uint64_t *length)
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
            if (!parse_length(x->value, x->value_length, &value) || (has_length && value != content_length)) {
                return false;
            }
            has_length = true;
            content_length = value;
        }
    }
    if (has_te) {
        if (request && (http10 || has_length || !chunked)) {
            return false;
        }
        *mode = chunked ? F_CHUNKED : F_CLOSE;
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

/* http::HeaderMap order: one entry per name in first-seen order, values grouped. */
typedef struct entry {
    const header *first;
    const char *insert;         /* HeaderMap::insert value replacing every value */
    bool removed;
} entry;

static size_t build_map(const head *h, entry *entries)
{
    size_t count = 0;
    for (size_t i = 0; i < h->count; i++) {
        bool seen = false;
        for (size_t j = 0; j < count && !seen; j++) {
            seen = same_name(entries[j].first, &h->headers[i]);
        }
        if (!seen) {
            entries[count++] = (entry){&h->headers[i], NULL, false};
        }
    }
    return count;
}

static int find_entry(const entry *entries, size_t count, const char *name)
{
    for (size_t i = 0; i < count; i++) {
        if (entries[i].first != NULL && !entries[i].removed && name_is(entries[i].first, name)) {
            return (int) i;
        }
    }
    return -1;
}

/* HeaderMap::remove(): swap_remove, the last entry takes the slot. */
static size_t remove_entry(entry *entries, size_t count, const char *name)
{
    int index = find_entry(entries, count, name);
    if (index < 0) {
        return count;
    }
    entries[index] = entries[count - 1];
    return count - 1;
}

static bool put_lower(bytes *b, const char *name, size_t length)
{
    if (!breserve(b, length)) {
        return false;
    }
    for (size_t i = 0; i < length; i++) {
        char c = name[i];
        b->data[b->end++] = c >= 'A' && c <= 'Z' ? (char) (c + 32) : c;
    }
    return true;
}

/* Serializes the map; entries with first == NULL are inserted names (name in insert_name). */
typedef struct named_insert {
    const char *name;
    const char *value;
} named_insert;

static bool write_map(bytes *b, const head *h, const entry *entries, size_t count, const named_insert *extra, size_t extra_count)
{
    bool ok = true;
    for (size_t i = 0; ok && i < count; i++) {
        const header *first = entries[i].first;
        if (first == NULL) {
            const named_insert *n = &extra[(size_t) (uintptr_t) entries[i].insert];
            ok = bputs(b, n->name) && bput(b, ": ", 2) && bputs(b, n->value) && bput(b, "\r\n", 2);
            continue;
        }
        if (entries[i].insert != NULL) {
            ok = put_lower(b, first->name, first->name_length) && bput(b, ": ", 2) && bputs(b, entries[i].insert)
                 && bput(b, "\r\n", 2);
            continue;
        }
        for (size_t k = (size_t) (first - h->headers); ok && k < h->count; k++) {
            const header *z = &h->headers[k];
            if (same_name(z, first)) {
                ok = put_lower(b, z->name, z->name_length) && bput(b, ": ", 2) && bput(b, z->value, z->value_length)
                     && bput(b, "\r\n", 2);
            }
        }
    }
    (void) extra_count;
    return ok;
}

/* HeaderMap::insert(name, value): in place when present (other values dropped), else appended. */
static size_t insert_entry(entry *entries, size_t count, const char *name, const char *value, named_insert *extra,
                           size_t *extra_count)
{
    int index = find_entry(entries, count, name);
    if (index >= 0) {
        entries[index].insert = value;
        return count;
    }
    extra[*extra_count] = (named_insert){name, value};
    entries[count] = (entry){NULL, (const char *) (uintptr_t) *extra_count, false};
    (*extra_count)++;
    return count + 1;
}

/* ---- body decoding ---- */

typedef bool (*sink_fn)(upstream *u, const char *data, size_t length);

/* Moves the body bytes of `src` into the sink (decoded when chunked). Returns
 * whether anything moved; sets done/error. `room` bounds what may be emitted. */
static bool decode_body(decoder *d, bytes *src, bool eof, sink_fn sink, upstream *u, size_t room)
{
    bool moved = false;
    while (!d->done && !d->error && room > 0) {
        size_t available = blen(src);
        const char *p = src->data + src->start;
        if (d->mode == F_NONE) {
            d->done = true;
            break;
        }
        if (d->mode == F_LENGTH || d->mode == F_CLOSE) {
            size_t take = available;
            if (d->mode == F_LENGTH && take > d->remaining) {
                take = (size_t) d->remaining;
            }
            if (take > room) {
                take = room;
            }
            if (take > 0) {
                if (!sink(u, p, take)) {
                    d->error = true;
                    break;
                }
                bconsume(src, take);
                room -= take;
                moved = true;
                if (d->mode == F_LENGTH) {
                    d->remaining -= take;
                }
            }
            if (d->mode == F_LENGTH && d->remaining == 0) {
                d->done = true;
            } else if (d->mode == F_CLOSE && eof && blen(src) == 0) {
                d->done = true;
            }
            break;
        }
        /* chunked */
        if (available == 0) {
            break;
        }
        if (d->state == CS_DATA) {
            size_t take = available < d->remaining ? available : (size_t) d->remaining;
            if (take > room) {
                take = room;
            }
            if (!sink(u, p, take)) {
                d->error = true;
                break;
            }
            bconsume(src, take);
            room -= take;
            d->remaining -= take;
            moved = true;
            if (d->remaining == 0) {
                d->state = CS_DATA_CR;
            }
            continue;
        }
        char c = *p;
        bconsume(src, 1);
        moved = true;
        switch (d->state) {
        case CS_SIZE: {
            int digit = c >= '0' && c <= '9' ? c - '0' : c >= 'a' && c <= 'f' ? c - 'a' + 10 : c >= 'A' && c <= 'F' ? c - 'A' + 10 : -1;
            if (digit >= 0) {
                if (d->chunk >> 59) {
                    d->error = true;
                } else {
                    d->chunk = d->chunk * 16 + (uint64_t) digit;
                }
            } else if (c == ';' || c == ' ' || c == '\t') {
                d->state = CS_EXT;
            } else if (c == '\r') {
                d->state = CS_SIZE_LF;
            } else if (c == '\n') {
                d->state = d->chunk == 0 ? CS_TRAILER_START : CS_DATA;
                d->remaining = d->chunk;
            } else {
                d->error = true;
            }
            break;
        }
        case CS_EXT:
            if (c == '\r') {
                d->state = CS_SIZE_LF;
            } else if (c == '\n') {
                d->state = d->chunk == 0 ? CS_TRAILER_START : CS_DATA;
                d->remaining = d->chunk;
            }
            break;
        case CS_SIZE_LF:
            if (c != '\n') {
                d->error = true;
            } else {
                d->state = d->chunk == 0 ? CS_TRAILER_START : CS_DATA;
                d->remaining = d->chunk;
            }
            break;
        case CS_DATA_CR:
            if (c == '\r') {
                d->state = CS_DATA_LF;
            } else if (c == '\n') {
                d->state = CS_SIZE;
                d->chunk = 0;
            } else {
                d->error = true;
            }
            break;
        case CS_DATA_LF:
            if (c != '\n') {
                d->error = true;
            } else {
                d->state = CS_SIZE;
                d->chunk = 0;
            }
            break;
        case CS_TRAILER_START:
            if (c == '\r') {
                d->state = CS_END_LF;
            } else if (c == '\n') {
                d->done = true;
            } else {
                d->state = CS_TRAILER;
            }
            break;
        case CS_TRAILER:
            if (c == '\n') {
                d->state = CS_TRAILER_START;
            }
            break;
        case CS_END_LF:
            if (c != '\n') {
                d->error = true;
            } else {
                d->done = true;
            }
            break;
        default:
            d->error = true;
            break;
        }
    }
    return moved;
}

/* ---- backends ---- */

static void close_backend(upstream *u)
{
    if (u->backend.fd >= 0) {
        forget(&u->backend);
        close(u->backend.fd);
        u->backend.fd = -1;
    }
    u->connecting = false;
}

/* Keeps a finished backend connection for the next request to the same release. */
static void park_backend(upstream *u)
{
    if (u->backend.fd < 0) {
        return;
    }
    if (!u->reusable || blen(&u->from) > 0 || idle_count == POOL_IDLE_MAX || draining) {
        close_backend(u);
        return;
    }
    forget(&u->backend);
    idle_backend *idle = &idle_pool[idle_count++];
    idle->fd = u->backend.fd;
    idle->since = now_ms();
    snprintf(idle->target, sizeof idle->target, "%s", u->target.text);
    u->backend.fd = -1;
}

static bool connect_backend(upstream *u)
{
    if (u->backend.fd >= 0) {
        return true; /* the client's pinned connection (a close shows as an early EOF: retried) */
    }
    for (size_t i = idle_count; i-- > 0;) {
        if (strcmp(idle_pool[i].target, u->target.text) != 0) {
            continue;
        }
        int fd = idle_pool[i].fd;
        idle_pool[i] = idle_pool[--idle_count];
        char probe;
        ssize_t peeked = recv(fd, &probe, 1, MSG_PEEK | MSG_DONTWAIT);
        if (peeked < 0 && (errno == EAGAIN || errno == EWOULDBLOCK)) {
            u->backend = (peer){K_BACKEND, fd, 0};
            u->reused = true;
            u->connecting = false;
            return true;
        }
        close(fd);
    }
    int fd = socket(u->target.sa.ss_family, SOCK_STREAM | SOCK_NONBLOCK | SOCK_CLOEXEC, 0);
    if (fd < 0) {
        return false;
    }
    int rc = connect(fd, (const struct sockaddr *) &u->target.sa, u->target.length);
    if (rc != 0 && errno != EINPROGRESS) {
        close(fd);
        return false;
    }
    u->backend = (peer){K_BACKEND, fd, 0};
    u->reused = false;
    u->connecting = rc != 0;
    return true;
}

static void upstream_free(upstream *u)
{
    if (u->dead) {
        return;
    }
    close_backend(u);
    bfree(&u->to);
    bfree(&u->from);
    bfree(&u->head_copy);
    bfree(&u->body);
    u->dead = true;
    u->next = upstream_graveyard;
    upstream_graveyard = u;
}

static void conn_free(conn *c)
{
    if (c->dead) {
        return;
    }
    if (c->up != NULL) {
        upstream_free(c->up);
        c->up = NULL;
    }
    if (c->spare != NULL) {
        park_backend(c->spare);
        upstream_free(c->spare);
        c->spare = NULL;
    }
    if (c->h2 != NULL) {
        nghttp2_session_del(c->h2); /* stream close callbacks free the upstreams */
        c->h2 = NULL;
    }
    while (c->streams != NULL) {
        upstream *u = c->streams;
        c->streams = u->next;
        upstream_free(u);
    }
    if (c->ssl != NULL) {
        SSL_free(c->ssl);
        c->ssl = NULL;
    }
    if (c->client.fd >= 0) {
        forget(&c->client);
        close(c->client.fd);
        c->client.fd = -1;
    }
    bfree(&c->in);
    bfree(&c->out);
    if (c->prev != NULL) {
        c->prev->next = c->next;
    } else {
        conns = c->next;
    }
    if (c->next != NULL) {
        c->next->prev = c->prev;
    }
    conn_count--;
    trim_pending = true;
    c->dead = true;
    c->next = graveyard;
    graveyard = c;
}

/* traffic_bucket() */
static unsigned bucket(const char *cookie, size_t cookie_length, const char *peer_ip, const char *path, size_t path_length)
{
    EVP_MD_CTX *sha = EVP_MD_CTX_new();
    EVP_DigestInit_ex(sha, EVP_sha256(), NULL);
    const char *affinity = NULL;
    size_t affinity_length = 0;
    bool visible = cookie != NULL;
    for (size_t i = 0; visible && i < cookie_length; i++) {
        unsigned char c = (unsigned char) cookie[i];
        visible = (c >= 0x20 && c < 0x7f) || c == '\t';
    }
    if (visible) {
        const char *p = cookie, *end = cookie + cookie_length;
        while (p <= end && affinity == NULL) {
            const char *semicolon = memchr(p, ';', (size_t) (end - p));
            const char *stop = semicolon != NULL ? semicolon : end;
            const char *a = p, *b = stop;
            while (a < b && (*a == ' ' || *a == '\t' || *a == '\n' || *a == '\r')) {
                a++;
            }
            while (b > a && (b[-1] == ' ' || b[-1] == '\t' || b[-1] == '\n' || b[-1] == '\r')) {
                b--;
            }
            if ((size_t) (b - a) >= 13 && memcmp(a, "pam_affinity=", 13) == 0) {
                affinity = a + 13;
                affinity_length = (size_t) (b - a) - 13;
            }
            if (semicolon == NULL) {
                break;
            }
            p = semicolon + 1;
        }
    }
    if (affinity != NULL) {
        EVP_DigestUpdate(sha, affinity, affinity_length);
    } else {
        EVP_DigestUpdate(sha, peer_ip, strlen(peer_ip));
    }
    EVP_DigestUpdate(sha, path, path_length);
    unsigned char digest[EVP_MAX_MD_SIZE];
    EVP_DigestFinal_ex(sha, digest, NULL);
    EVP_MD_CTX_free(sha);
    return (unsigned) (((unsigned) digest[0] << 8) | digest[1]) % 10000u;
}

static upstream *upstream_new(conn *c, int32_t stream_id, const char *cookie, size_t cookie_length, const char *path,
                              size_t path_length)
{
    /* the config at the time of the request (Rust clones it per request) */
    bool candidate = current.has_candidate && bucket(cookie, cookie_length, c->peer_ip, path, path_length) < current.weight;
    const address *target = candidate ? &current.candidate : &current.stable;
    upstream *u = NULL;
    if (c->spare != NULL) {
        upstream *spare = c->spare;
        c->spare = NULL;
        if (stream_id == 0 && spare->backend.fd >= 0 && same_address(&spare->target, target)) {
            /* the same release again: reuse the exchange and its connection as they are registered */
            peer backend = spare->backend;
            bytes to = spare->to, from = spare->from;
            bfree(&spare->head_copy);
            bfree(&spare->body);
            memset(spare, 0, sizeof *spare);
            spare->backend = backend;
            spare->to = to;
            spare->from = from;
            spare->reused = true;
            u = spare;
        } else {
            park_backend(spare);
            upstream_free(spare);
        }
    }
    if (u == NULL) {
        u = calloc(1, sizeof *u);
        if (u == NULL) {
            return NULL;
        }
        u->backend = (peer){K_BACKEND, -1, 0};
    }
    u->conn = c;
    u->stream_id = stream_id;
    u->candidate = candidate;
    u->target = *target;
    u->generation = current.generation;
    u->started_us = now_us();
    return u;
}

/* x-forwarded-for, x-forwarded-proto inserted, x-pam-release removed, then
 * hyper's client adds host when absent. `line` is the request line. */
static bool build_upstream_head(upstream *u, const char *line, size_t line_length, const head *h, bool chunked_body)
{
    entry entries[MAX_HEADERS + 2];
    named_insert extra[2];
    size_t extra_count = 0;
    size_t count = build_map(h, entries);
    const char *proto = current.tls ? "https" : "http";
    count = insert_entry(entries, count, "x-forwarded-for", u->conn->peer_ip, extra, &extra_count);
    count = insert_entry(entries, count, "x-forwarded-proto", proto, extra, &extra_count);
    count = remove_entry(entries, count, "x-pam-release");
    bytes *b = &u->to;
    bool ok = bput(b, line, line_length) && bput(b, "\r\n", 2) && write_map(b, h, entries, count, extra, extra_count);
    if (ok && find_entry(entries, count, "host") < 0) {
        ok = bputs(b, "host: ") && bputs(b, u->target.text) && bput(b, "\r\n", 2);
    }
    if (ok && chunked_body) {
        ok = bputs(b, "transfer-encoding: chunked\r\n");
    }
    ok = ok && bput(b, "\r\n", 2);
    if (ok) {
        bfree(&u->head_copy);
        ok = bput(&u->head_copy, b->data + b->start, blen(b));
    }
    return ok;
}

static bool sink_upstream_raw(upstream *u, const char *data, size_t length)
{
    u->sent_any = true;
    return bput(&u->to, data, length);
}

static bool sink_upstream_chunked(upstream *u, const char *data, size_t length)
{
    u->sent_any = true;
    char size[24];
    int n = snprintf(size, sizeof size, "%zX\r\n", length);
    return bput(&u->to, size, (size_t) n) && bput(&u->to, data, length) && bput(&u->to, "\r\n", 2);
}

/* Writes u->to to the backend. -1: error, else progress. */
static int flush_backend(upstream *u)
{
    int moved = 0;
    while (blen(&u->to) > 0) {
        ssize_t sent = send(u->backend.fd, u->to.data + u->to.start, blen(&u->to), MSG_NOSIGNAL | MSG_DONTWAIT);
        if (sent < 0 && errno == EINTR) {
            continue;
        }
        if (sent < 0 && (errno == EAGAIN || errno == EWOULDBLOCK)) {
            break;
        }
        if (sent <= 0) {
            return -1;
        }
        bconsume(&u->to, (size_t) sent);
        moved = 1;
    }
    btrim(&u->to);
    return moved;
}

/* Reads what the backend has (bounded). */
static void fill_backend(upstream *u)
{
    while (!u->from_eof && blen(&u->from) < HIGH_WATER) {
        if (!breserve(&u->from, READ_CHUNK)) {
            u->failed = true;
            return;
        }
        size_t space = u->from.cap - u->from.end;
        ssize_t got = recv(u->backend.fd, u->from.data + u->from.end, space, MSG_DONTWAIT);
        if (got < 0 && errno == EINTR) {
            continue;
        }
        if (got < 0 && (errno == EAGAIN || errno == EWOULDBLOCK)) {
            return;
        }
        if (got < 0) {
            u->failed = true;
            u->from_eof = true;
            return;
        }
        if (got == 0) {
            u->from_eof = true;
            return;
        }
        u->from.end += (size_t) got;
        if ((size_t) got < space) {
            return; /* level-triggered: the rest is reported again */
        }
    }
}

/* hyper-util retries a request whose reused connection closed before answering. */
static bool retry_on_fresh_connection(upstream *u)
{
    if (!u->reused || u->retried || u->sent_any || blen(&u->from) > 0 || !u->rq_done || u->head_copy.cap == 0) {
        return false;
    }
    close_backend(u);
    u->retried = true;
    u->failed = false;
    u->from_eof = false;
    bfree(&u->to);
    if (!bput(&u->to, u->head_copy.data + u->head_copy.start, blen(&u->head_copy))
        || (u->rq_chunked_out && !bput(&u->to, "0\r\n\r\n", 5))) {
        return false;
    }
    /* the head is all there is (no body): resend it on a new connection */
    for (size_t i = idle_count; i-- > 0;) {
        if (strcmp(idle_pool[i].target, u->target.text) == 0) {
            close(idle_pool[i].fd);
            idle_pool[i] = idle_pool[--idle_count];
        }
    }
    return connect_backend(u);
}

/* ---- HTTP/1 clients ---- */

static const char UNAVAILABLE_BODY[] = "{\"error\":\"PAM release unavailable\"}";
static const char INVALID_TARGET_BODY[] = "{\"error\":\"invalid PAM release target\"}";

/* A response the ingress writes itself. */
static void local_response(conn *c, int status, const char *reason, const char *body, bool close_connection)
{
    char head_text[256];
    size_t length = strlen(body);
    int n;
    const char *version = c->http10 ? "HTTP/1.0" : "HTTP/1.1";
    if (length > 0) {
        const char *connection = close_connection ? (c->http10 ? "" : "connection: close\r\n")
                                                  : (c->http10 ? "connection: keep-alive\r\n" : "");
        n = snprintf(head_text, sizeof head_text, "%s %d %s\r\ncontent-type: application/json\r\ncontent-length: %zu\r\n%sdate: %s\r\n\r\n",
                     version, status, reason, length, connection, date_header);
    } else {
        n = snprintf(head_text, sizeof head_text, "HTTP/1.1 %d %s\r\nconnection: close\r\ncontent-length: 0\r\ndate: %s\r\n\r\n",
                     status, reason, date_header);
    }
    if (!bput(&c->out, head_text, (size_t) n) || !bput(&c->out, body, length)) {
        close_connection = true;
    }
    c->phase = P_LOCAL;
    c->close_after = c->close_after || close_connection;
}

static void unavailable(conn *c, upstream *u, const char *body)
{
    if (u != NULL) {
        if (body == UNAVAILABLE_BODY) {
            observe(u, true);
        }
        bool consumed = u->rq_done && u->rq.done;
        upstream_free(u);
        c->up = NULL;
        local_response(c, 503, "Service Unavailable", body, !consumed || !c->keep_alive);
        return;
    }
    local_response(c, 503, "Service Unavailable", body, !c->keep_alive);
}

/* The request head is complete: route it and build the upstream request. */
static void begin_request(conn *c, const head *h)
{
    c->close_after = false;
    c->response_started = false;
    const char *line = h->first, *line_end = h->first + h->first_length;
    const char *sp1 = memchr(line, ' ', h->first_length);
    const char *sp2 = sp1 != NULL ? memchr(sp1 + 1, ' ', (size_t) (line_end - sp1 - 1)) : NULL;
    if (sp1 == NULL || sp2 == NULL || sp1 == line || sp2 == sp1 + 1 || line_end - sp2 != 9 || memcmp(sp2 + 1, "HTTP/1.", 7) != 0
        || (sp2[8] != '0' && sp2[8] != '1')) {
        c->http10 = false;
        local_response(c, 400, "Bad Request", "", true);
        return;
    }
    for (const char *q = line; q < sp1; q++) {
        unsigned char ch = (unsigned char) *q;
        if (ch <= ' ' || ch >= 127 || strchr("\"(),/:;<=>?@[\\]{}", ch) != NULL) {
            local_response(c, 400, "Bad Request", "", true);
            return;
        }
    }
    c->http10 = sp2[8] == '0';
    const char *target = sp1 + 1;
    size_t target_length = (size_t) (sp2 - target);
    bool connect_method = (size_t) (sp1 - line) == 7 && memcmp(line, "CONNECT", 7) == 0;
    /* uri.path_and_query(): absolute-form keeps the path and query, authority-form has none */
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
        } else if (*path == '?') {
            target_length -= (size_t) (path - target);
            target = path; /* "?q" -> "/?q" below */
        } else {
            target_length -= (size_t) (path - target);
            target = path;
        }
    } else if (connect_method && target[0] != '/') {
        target = "/";
        target_length = 1;
    } else if (target[0] != '/' && !(target_length == 1 && target[0] == '*')) {
        local_response(c, 400, "Bad Request", "", true);
        return;
    }
    int mode = F_NONE;
    uint64_t length = 0;
    if (!framing(h, true, c->http10, &mode, &length)) {
        local_response(c, 400, "Bad Request", "", true);
        return;
    }
    bool close_requested = false, keep_alive_requested = false, expect = false;
    const header *cookie = NULL;
    for (size_t i = 0; i < h->count; i++) {
        const header *y = &h->headers[i];
        if (name_is(y, "connection")) {
            close_requested |= has_token(y, "close");
            keep_alive_requested |= has_token(y, "keep-alive");
        } else if (name_is(y, "expect")) {
            expect = y->value_length == 12 && strncasecmp(y->value, "100-continue", 12) == 0;
        } else if (cookie == NULL && name_is(y, "cookie")) {
            cookie = y;
        }
    }
    c->keep_alive = !close_requested && (!c->http10 || keep_alive_requested);
    c->head_request = (size_t) (sp1 - line) == 4 && memcmp(line, "HEAD", 4) == 0;
    const char *query = memchr(target, '?', target_length);
    size_t path_length = query != NULL ? (size_t) (query - target) : target_length;
    upstream *u = upstream_new(c, 0, cookie != NULL ? cookie->value : NULL, cookie != NULL ? cookie->value_length : 0, target,
                               path_length);
    if (u == NULL) {
        local_response(c, 503, "Service Unavailable", UNAVAILABLE_BODY, true);
        return;
    }
    u->rq.mode = mode;
    u->rq.remaining = length;
    u->rq.state = CS_SIZE;
    u->rq.done = mode == F_NONE;
    u->rq_chunked_out = mode == F_CHUNKED;
    if (target_length == 1 && target[0] == '*') {
        /* format!("http://{target}*") is no URI */
        c->up = u;
        unavailable(c, u, INVALID_TARGET_BODY);
        return;
    }
    bytes line_text = {0};
    bool ok = bput(&line_text, line, (size_t) (sp1 - line + 1))
              && (target[0] == '?' ? bput(&line_text, "/", 1) : true) && bput(&line_text, target, target_length)
              && bputs(&line_text, " HTTP/1.1");
    ok = ok && build_upstream_head(u, line_text.data, blen(&line_text), h, false);
    bfree(&line_text);
    c->up = u;
    if (!ok) {
        unavailable(c, u, UNAVAILABLE_BODY);
        return;
    }
    u->rq_done = u->rq.done;
    c->expect_continue = expect && !c->http10 && mode != F_NONE;
    if (!connect_backend(u)) {
        unavailable(c, u, UNAVAILABLE_BODY);
        return;
    }
    c->phase = P_PROXY;
}

static bool sink_client_raw(upstream *u, const char *data, size_t length)
{
    return bput(&u->conn->out, data, length);
}

static bool sink_client_chunked(upstream *u, const char *data, size_t length)
{
    char size[24];
    int n = snprintf(size, sizeof size, "%zX\r\n", length);
    return bput(&u->conn->out, size, (size_t) n) && bput(&u->conn->out, data, length) && bput(&u->conn->out, "\r\n", 2);
}

/* Response status line + framing of the backend head. False: not a valid response. */
static bool parse_status(const head *h, int *status, bool *http10)
{
    const char *line = h->first;
    if (h->first_length < 12 || memcmp(line, "HTTP/1.", 7) != 0 || (line[7] != '0' && line[7] != '1') || line[8] != ' ') {
        return false;
    }
    for (int i = 9; i < 12; i++) {
        if (line[i] < '0' || line[i] > '9') {
            return false;
        }
    }
    if (h->first_length > 12 && line[12] != ' ') {
        return false;
    }
    *status = (line[9] - '0') * 100 + (line[10] - '0') * 10 + (line[11] - '0');
    *http10 = line[7] == '0';
    return *status >= 100;
}

/* The response head from the release (HTTP/1 client). False: invalid. */
static bool begin_response(conn *c, upstream *u, const head *h)
{
    int status;
    bool backend_http10;
    if (!parse_status(h, &status, &backend_http10)) {
        return false;
    }
    int mode = F_NONE;
    uint64_t length = 0;
    if (!framing(h, false, false, &mode, &length)) {
        return false;
    }
    if (status >= 100 && status < 200 && status != 101) {
        return true; /* hyper's client skips interim responses */
    }
    observe(u, status >= 500);
    if (c->head_request || status == 204 || status == 304 || status == 101) {
        mode = F_NONE;
    }
    /* hyper's server (Conn::enforce_version): an HTTP/1.0 client gets an
     * HTTP/1.0 head, with `connection: keep-alive` added when it asked for it
     * and the release answered HTTP/1.1; an HTTP/1.1 client whose connection
     * will close gets `connection: close` (inserted). */
    bool version10 = backend_http10 || (c->http10 && mode != F_CHUNKED);
    const char *insert = NULL;
    bool response_keep_alive = false, backend_close = backend_http10, says_close = false;
    for (size_t i = 0; i < h->count; i++) {
        const header *y = &h->headers[i];
        if (name_is(y, "connection")) {
            response_keep_alive |= has_token(y, "keep-alive");
            says_close |= has_token(y, "close");
            backend_close |= has_token(y, "close");
            if (backend_http10 && has_token(y, "keep-alive")) {
                backend_close = false;
            }
        }
    }
    if (c->http10) {
        if (!response_keep_alive) {
            if (backend_http10) {
                c->keep_alive = false;
            } else if (c->keep_alive) {
                insert = "keep-alive";
            }
        }
    } else if (!c->keep_alive) {
        insert = "close";
    }
    entry entries[MAX_HEADERS + 2];
    named_insert extra[2];
    size_t extra_count = 0;
    size_t count = build_map(h, entries);
    count = insert_entry(entries, count, "x-pam-release", u->candidate ? "candidate" : "stable", extra, &extra_count);
    bool has_connection = find_entry(entries, count, "connection") >= 0;
    if (insert != NULL && has_connection) {
        entries[find_entry(entries, count, "connection")].insert = insert;
    }
    bool has_date = find_entry(entries, count, "date") >= 0;
    bool has_te = find_entry(entries, count, "transfer-encoding") >= 0;
    bytes *out = &c->out;
    bool ok = bputs(out, version10 ? "HTTP/1.0" : "HTTP/1.1") && bput(out, h->first + 8, h->first_length - 8)
              && bput(out, "\r\n", 2) && write_map(out, h, entries, count, extra, extra_count);
    if (insert != NULL && !has_connection) {
        ok = ok && bputs(out, "connection: ") && bputs(out, insert) && bput(out, "\r\n", 2);
    }
    if (insert != NULL) {
        says_close = strcmp(insert, "close") == 0;
    }
    u->rs_rechunk = mode == F_CLOSE && !version10 && !has_te;
    u->rs_raw_close = mode == F_CLOSE && !u->rs_rechunk;
    if (ok && u->rs_rechunk) {
        ok = bputs(out, "transfer-encoding: chunked\r\n");
    }
    if (ok && !has_date) {
        ok = bputs(out, "date: ") && bputs(out, date_header) && bput(out, "\r\n", 2);
    }
    ok = ok && bput(out, "\r\n", 2);
    if (!ok) {
        return false;
    }
    c->response_started = true;
    u->head_done = true;
    u->status = status;
    u->rs = (decoder){.mode = mode, .remaining = length, .state = CS_SIZE, .done = mode == F_NONE};
    u->reusable = !backend_close && mode != F_CLOSE;
    if (u->rs_raw_close || says_close) {
        c->close_after = true;
    }
    if (status == 101) {
        u->tunnel = true;
        u->reusable = false;
        c->phase = P_TUNNEL;
    }
    return true;
}

static void update_interest(conn *c);

/* HTTP/1 state machine. False: c was freed. */
static bool pump_h1(conn *c)
{
    for (int round = 0; round < 64; round++) {
        bool progress = false;
        if (c->phase == P_HEAD) {
            if (blen(&c->in) == 0) {
                if (c->in_eof || draining) {
                    conn_free(c);
                    return false;
                }
                break;
            }
            if (!c->served) {
                /* hyper's auto server: the HTTP/2 preface selects h2c */
                size_t have = blen(&c->in);
                size_t compare = have < H2_PREFACE_LENGTH ? have : H2_PREFACE_LENGTH;
                if (memcmp(c->in.data + c->in.start, H2_PREFACE, compare) == 0) {
                    if (have < H2_PREFACE_LENGTH) {
                        if (c->in_eof) {
                            conn_free(c);
                            return false;
                        }
                        break;
                    }
                    c->phase = P_H2;
                    return false; /* the caller switches to HTTP/2 */
                }
            }
            head h;
            int parsed = parse_head(c->in.data + c->in.start, blen(&c->in), &h);
            if (parsed == 0) {
                if (c->in_eof) {
                    conn_free(c);
                    return false;
                }
                break;
            }
            c->served = true;
            if (parsed < 0) {
                local_response(c, parsed == -2 ? 431 : 400, parsed == -2 ? "Request Header Fields Too Large" : "Bad Request", "",
                               true);
                bconsume(&c->in, blen(&c->in));
            } else {
                head copy = h;
                begin_request(c, &copy);
                bconsume(&c->in, h.length);
            }
            progress = true;
        }
        if (c->phase == P_PROXY) {
            upstream *u = c->up;
            /* request body */
            if (!u->rq.done) {
                size_t room = blen(&u->to) < HIGH_WATER ? HIGH_WATER - blen(&u->to) : 0;
                progress |= decode_body(&u->rq, &c->in, c->in_eof, u->rq_chunked_out ? sink_upstream_chunked : sink_upstream_raw, u,
                                        room);
                if (u->rq.error) {
                    if (!c->response_started) {
                        upstream_free(u);
                        c->up = NULL;
                        local_response(c, 400, "Bad Request", "", true);
                        continue;
                    }
                    conn_free(c);
                    return false;
                }
                if (u->rq.done) {
                    if (u->rq_chunked_out && !bput(&u->to, "0\r\n\r\n", 5)) {
                        conn_free(c);
                        return false;
                    }
                    u->rq_done = true;
                } else if (c->in_eof && blen(&c->in) == 0) {
                    conn_free(c); /* the client closed in the middle of its body */
                    return false;
                }
            }
            if (u->backend.fd >= 0 && !u->connecting && !u->failed) {
                if (c->expect_continue) {
                    c->expect_continue = false;
                    if (!c->response_started && !bputs(&c->out, "HTTP/1.1 100 Continue\r\n\r\n")) {
                        conn_free(c);
                        return false;
                    }
                }
                int moved = flush_backend(u);
                if (moved < 0) {
                    u->failed = true;
                }
                progress |= moved > 0;
            }
            /* response head */
            while (!u->head_done && blen(&u->from) > 0) {
                head h;
                int parsed = parse_head(u->from.data + u->from.start, blen(&u->from), &h);
                if (parsed == 0) {
                    break;
                }
                if (parsed < 0 || !begin_response(c, u, &h)) {
                    unavailable(c, u, UNAVAILABLE_BODY);
                    u = NULL;
                    break;
                }
                bconsume(&u->from, h.length);
                progress = true;
            }
            if (u == NULL || c->phase != P_PROXY) {
                continue;
            }
            if (!u->head_done && (u->from_eof || u->failed)) {
                if (retry_on_fresh_connection(u)) {
                    progress = true;
                    continue;
                }
                unavailable(c, u, UNAVAILABLE_BODY); /* closed before a response */
                continue;
            }
            if (u->head_done && !u->rs.done) {
                size_t room = blen(&c->out) < HIGH_WATER ? HIGH_WATER - blen(&c->out) : 0;
                sink_fn sink = u->rs.mode == F_CHUNKED || u->rs_rechunk ? sink_client_chunked : sink_client_raw;
                progress |= decode_body(&u->rs, &u->from, u->from_eof, sink, u, room);
                if (u->rs.error) {
                    conn_free(c);
                    return false;
                }
                if (u->rs.done && (u->rs.mode == F_CHUNKED || u->rs_rechunk) && !bput(&c->out, "0\r\n\r\n", 5)) {
                    conn_free(c);
                    return false;
                }
                if (!u->rs.done && u->from_eof && blen(&u->from) == 0) {
                    conn_free(c); /* truncated response */
                    return false;
                }
            }
            int flushed = flush_client(c);
            if (flushed < 0) {
                conn_free(c);
                return false;
            }
            if (u->head_done && u->rs.done && blen(&c->out) == 0) {
                bool request_done = u->rq_done && blen(&u->to) == 0;
                u->reusable = u->reusable && request_done && !u->failed;
                c->up = NULL;
                bool continuing = request_done && c->keep_alive && !c->close_after && !draining;
                if (continuing && u->reusable && u->backend.fd >= 0 && blen(&u->from) == 0) {
                    c->spare = u;
                } else {
                    park_backend(u);
                    upstream_free(u);
                }
                if (!continuing) {
                    conn_free(c);
                    return false;
                }
                btrim(&c->in);
                c->phase = P_HEAD;
                progress = true;
            }
        }
        if (c->phase == P_TUNNEL) {
            upstream *u = c->up;
            if (blen(&c->in) > 0 && blen(&u->to) < HIGH_WATER) {
                progress |= bput(&u->to, c->in.data + c->in.start, blen(&c->in));
                bconsume(&c->in, blen(&c->in));
            }
            if (blen(&u->from) > 0 && blen(&c->out) < HIGH_WATER) {
                progress |= bput(&c->out, u->from.data + u->from.start, blen(&u->from));
                bconsume(&u->from, blen(&u->from));
            }
            if (u->backend.fd >= 0 && flush_backend(u) < 0) {
                conn_free(c);
                return false;
            }
            if (flush_client(c) < 0) {
                conn_free(c);
                return false;
            }
            if (c->in_eof && blen(&c->in) == 0 && blen(&u->to) == 0 && u->backend.fd >= 0) {
                shutdown(u->backend.fd, SHUT_WR);
            }
            if (u->from_eof && blen(&u->from) == 0 && blen(&c->out) == 0 && c->ssl == NULL) {
                shutdown(c->client.fd, SHUT_WR);
            }
            if ((c->in_eof && u->from_eof && blen(&c->out) == 0 && blen(&u->to) == 0) || (u->failed && blen(&c->out) == 0)
                || (u->from_eof && blen(&u->from) == 0 && blen(&c->out) == 0 && c->ssl != NULL)) {
                conn_free(c);
                return false;
            }
        }
        if (c->phase == P_LOCAL) {
            int flushed = flush_client(c);
            if (flushed < 0) {
                conn_free(c);
                return false;
            }
            if (flushed == 1) {
                if (c->close_after || !c->keep_alive || draining) {
                    conn_free(c);
                    return false;
                }
                btrim(&c->in);
                c->phase = P_HEAD;
                progress = true;
            }
        }
        if (!progress) {
            break;
        }
    }
    update_interest(c);
    return true;
}

/* ---- HTTP/2 clients ---- */

typedef struct h2_request {
    upstream *u;
    bytes fields;           /* "name\0value\0" pairs as received */
    size_t count;
    bool too_many;
    bool has_length;
    bool end_stream;
} h2_request;

static bool h2_pump(conn *c);

static ssize_t h2_read_body(nghttp2_session *session, int32_t stream_id, uint8_t *buf, size_t length, uint32_t *flags,
                            nghttp2_data_source *source, void *user_data)
{
    (void) session;
    (void) stream_id;
    (void) user_data;
    upstream *u = source->ptr;
    size_t available = blen(&u->body);
    if (available == 0 && !u->body_eof) {
        u->deferred = true;
        return NGHTTP2_ERR_DEFERRED;
    }
    size_t n = available < length ? available : length;
    memcpy(buf, u->body.data + u->body.start, n);
    bconsume(&u->body, n);
    if (u->body_eof && blen(&u->body) == 0) {
        *flags |= NGHTTP2_DATA_FLAG_EOF;
    }
    return (ssize_t) n;
}

static void h2_respond_local(conn *c, upstream *u, const char *body)
{
    if (u->answered) {
        return;
    }
    u->answered = true;
    bfree(&u->body);
    bput(&u->body, body, strlen(body));
    u->body_eof = true;
    char length_text[16];
    snprintf(length_text, sizeof length_text, "%zu", strlen(body));
#define NV(n, v) {(uint8_t *) (n), (uint8_t *) (v), sizeof(n) - 1, strlen(v), NGHTTP2_NV_FLAG_NONE}
    nghttp2_nv headers[] = {NV(":status", "503"), NV("content-type", "application/json"), NV("content-length", length_text),
                            NV("date", date_header)};
#undef NV
    nghttp2_data_provider provider = {.source.ptr = u, .read_callback = h2_read_body};
    nghttp2_submit_response(c->h2, u->stream_id, headers, sizeof headers / sizeof headers[0], &provider);
}

static void h2_unavailable(conn *c, upstream *u, const char *body)
{
    if (body == UNAVAILABLE_BODY) {
        observe(u, true);
    }
    close_backend(u);
    h2_respond_local(c, u, body);
}

static bool connection_specific(const char *name, size_t length, const char *value, size_t value_length)
{
    static const char *const names[] = {"connection", "keep-alive", "proxy-connection", "transfer-encoding", "upgrade", NULL};
    for (size_t i = 0; names[i] != NULL; i++) {
        if (strlen(names[i]) == length && strncasecmp(name, names[i], length) == 0) {
            return true;
        }
    }
    return length == 2 && strncasecmp(name, "te", 2) == 0 && !(value_length == 8 && strncasecmp(value, "trailers", 8) == 0);
}

/* The release answered an HTTP/2 stream: HEADERS now, DATA as the body comes. */
static bool h2_begin_response(conn *c, upstream *u, const head *h)
{
    int status;
    bool backend_http10;
    if (!parse_status(h, &status, &backend_http10)) {
        return false;
    }
    int mode = F_NONE;
    uint64_t length = 0;
    if (!framing(h, false, false, &mode, &length)) {
        return false;
    }
    if (status >= 100 && status < 200 && status != 101) {
        return true;
    }
    observe(u, status >= 500);
    h2_request *rq = nghttp2_session_get_stream_user_data(c->h2, u->stream_id);
    bool head_method = false;
    if (rq != NULL) {
        const char *p = rq->fields.data + rq->fields.start;
        for (size_t i = 0; i < rq->count; i++) {
            const char *name = p;
            const char *value = name + strlen(name) + 1;
            if (strcmp(name, ":method") == 0) {
                head_method = strcmp(value, "HEAD") == 0;
            }
            p = value + strlen(value) + 1;
        }
    }
    if (head_method || status == 204 || status == 304 || status == 101) {
        mode = F_NONE;
    }
    bool backend_close = backend_http10;
    for (size_t i = 0; i < h->count; i++) {
        if (name_is(&h->headers[i], "connection")) {
            backend_close |= has_token(&h->headers[i], "close");
            if (backend_http10 && has_token(&h->headers[i], "keep-alive")) {
                backend_close = false;
            }
        }
    }
    entry entries[MAX_HEADERS + 2];
    named_insert extra[2];
    size_t extra_count = 0;
    size_t count = build_map(h, entries);
    count = insert_entry(entries, count, "x-pam-release", u->candidate ? "candidate" : "stable", extra, &extra_count);
    /* lowercase names and values live in one buffer while nghttp2 copies them */
    bytes names = {0};
    nghttp2_nv nva[MAX_HEADERS + 4];
    size_t nv = 0;
    char status_text[4];
    snprintf(status_text, sizeof status_text, "%d", status);
    nva[nv++] = (nghttp2_nv){(uint8_t *) ":status", (uint8_t *) status_text, 7, 3, NGHTTP2_NV_FLAG_NONE};
    bool has_date = false;
    /* first pass sizes the name buffer so pointers stay valid */
    size_t needed = 0;
    for (size_t i = 0; i < h->count; i++) {
        needed += h->headers[i].name_length;
    }
    if (!breserve(&names, needed + 64)) {
        return false;
    }
    for (size_t i = 0; i < count && nv < MAX_HEADERS + 3; i++) {
        const header *first = entries[i].first;
        if (first == NULL) {
            const named_insert *n = &extra[(size_t) (uintptr_t) entries[i].insert];
            nva[nv++] = (nghttp2_nv){(uint8_t *) n->name, (uint8_t *) n->value, strlen(n->name), strlen(n->value),
                                     NGHTTP2_NV_FLAG_NONE};
            continue;
        }
        const char *lower = names.data + names.end;
        put_lower(&names, first->name, first->name_length);
        if (name_is(first, "date")) {
            has_date = true;
        }
        for (size_t k = (size_t) (first - h->headers); k < h->count && nv < MAX_HEADERS + 3; k++) {
            const header *z = &h->headers[k];
            if (!same_name(z, first)) {
                continue;
            }
            const char *value = entries[i].insert != NULL ? entries[i].insert : z->value;
            size_t value_length = entries[i].insert != NULL ? strlen(entries[i].insert) : z->value_length;
            if (connection_specific(lower, first->name_length, value, value_length)) {
                break;
            }
            nva[nv++] = (nghttp2_nv){(uint8_t *) lower, (uint8_t *) value, first->name_length, value_length, NGHTTP2_NV_FLAG_NONE};
            if (entries[i].insert != NULL) {
                break;
            }
        }
    }
    if (!has_date) {
        nva[nv++] = (nghttp2_nv){(uint8_t *) "date", (uint8_t *) date_header, 4, strlen(date_header), NGHTTP2_NV_FLAG_NONE};
    }
    u->head_done = true;
    u->answered = true;
    u->status = status;
    u->rs = (decoder){.mode = mode, .remaining = length, .state = CS_SIZE, .done = mode == F_NONE};
    u->reusable = !backend_close && mode != F_CLOSE;
    u->body_eof = mode == F_NONE;
    nghttp2_data_provider provider = {.source.ptr = u, .read_callback = h2_read_body};
    int rc = nghttp2_submit_response(c->h2, u->stream_id, nva, nv, mode == F_NONE ? NULL : &provider);
    bfree(&names);
    return rc == 0;
}

static bool sink_h2_body(upstream *u, const char *data, size_t length)
{
    return bput(&u->body, data, length);
}

/* Moves one HTTP/2 stream's exchange forward. */
static void h2_pump_stream(conn *c, upstream *u)
{
    if (u->dead || (u->answered && u->head_done && u->rs.done && u->body_eof)) {
        return;
    }
    if (u->backend.fd >= 0 && !u->connecting && !u->failed && blen(&u->to) > 0) {
        if (flush_backend(u) < 0) {
            u->failed = true;
        }
    }
    while (!u->head_done && !u->answered && blen(&u->from) > 0) {
        head h;
        int parsed = parse_head(u->from.data + u->from.start, blen(&u->from), &h);
        if (parsed == 0) {
            break;
        }
        if (parsed < 0 || !h2_begin_response(c, u, &h)) {
            h2_unavailable(c, u, UNAVAILABLE_BODY);
            return;
        }
        bconsume(&u->from, h.length);
    }
    if (!u->head_done && !u->answered && (u->from_eof || u->failed)) {
        if (retry_on_fresh_connection(u)) {
            return;
        }
        h2_unavailable(c, u, UNAVAILABLE_BODY);
        return;
    }
    if (u->head_done && !u->rs.done) {
        size_t room = blen(&u->body) < HIGH_WATER ? HIGH_WATER - blen(&u->body) : 0;
        decode_body(&u->rs, &u->from, u->from_eof, sink_h2_body, u, room);
        if (u->rs.error || (!u->rs.done && u->from_eof && blen(&u->from) == 0)) {
            close_backend(u);
            nghttp2_submit_rst_stream(c->h2, NGHTTP2_FLAG_NONE, u->stream_id, NGHTTP2_INTERNAL_ERROR);
            u->rs.done = true;
            u->body_eof = true;
            return;
        }
        if (u->rs.done) {
            u->body_eof = true;
        }
        if (u->deferred && (blen(&u->body) > 0 || u->body_eof)) {
            u->deferred = false;
            nghttp2_session_resume_data(c->h2, u->stream_id);
        }
    }
    if (u->head_done && u->rs.done && u->backend.fd >= 0) {
        u->reusable = u->reusable && u->rq_done && blen(&u->to) == 0 && !u->failed;
        park_backend(u);
    }
}

static int h2_on_begin_headers(nghttp2_session *session, const nghttp2_frame *frame, void *user_data)
{
    (void) user_data;
    if (frame->hd.type != NGHTTP2_HEADERS || frame->headers.cat != NGHTTP2_HCAT_REQUEST) {
        return 0;
    }
    h2_request *rq = calloc(1, sizeof *rq);
    if (rq == NULL) {
        return NGHTTP2_ERR_TEMPORAL_CALLBACK_FAILURE;
    }
    nghttp2_session_set_stream_user_data(session, frame->hd.stream_id, rq);
    return 0;
}

static int h2_on_header(nghttp2_session *session, const nghttp2_frame *frame, const uint8_t *name, size_t name_length,
                        const uint8_t *value, size_t value_length, uint8_t flags, void *user_data)
{
    (void) flags;
    (void) user_data;
    if (frame->hd.type != NGHTTP2_HEADERS || frame->headers.cat != NGHTTP2_HCAT_REQUEST) {
        return 0;
    }
    h2_request *rq = nghttp2_session_get_stream_user_data(session, frame->hd.stream_id);
    if (rq == NULL) {
        return 0;
    }
    if (rq->count == MAX_HEADERS + 8) {
        rq->too_many = true;
        return 0;
    }
    if (!bput(&rq->fields, name, name_length) || !bput(&rq->fields, "", 1) || !bput(&rq->fields, value, value_length)
        || !bput(&rq->fields, "", 1)) {
        return NGHTTP2_ERR_TEMPORAL_CALLBACK_FAILURE;
    }
    rq->count++;
    return 0;
}

/* An HTTP/2 request head is in: forward it as HTTP/1.1. */
static void h2_begin_request(conn *c, int32_t stream_id, h2_request *rq, bool end_stream)
{
    const char *method = "GET", *path = "/";
    const char *cookie = NULL;
    size_t cookie_length = 0;
    head h;
    h.count = 0;
    h.first = NULL;
    h.first_length = 0;
    h.length = 0;
    bool has_length = false;
    const char *p = rq->fields.data + rq->fields.start;
    for (size_t i = 0; i < rq->count; i++) {
        const char *name = p;
        size_t name_length = strlen(name);
        const char *value = name + name_length + 1;
        size_t value_length = strlen(value);
        p = value + value_length + 1;
        if (name[0] == ':') {
            if (strcmp(name, ":method") == 0) {
                method = value;
            } else if (strcmp(name, ":path") == 0) {
                path = value;
            }
            continue;
        }
        if (h.count < MAX_HEADERS) {
            h.headers[h.count++] = (header){name, value, name_length, value_length};
        }
        if (cookie == NULL && strcmp(name, "cookie") == 0) {
            cookie = value;
            cookie_length = value_length;
        }
        if (strcmp(name, "content-length") == 0) {
            has_length = true;
        }
    }
    size_t path_length = strlen(path);
    const char *query = memchr(path, '?', path_length);
    upstream *u = upstream_new(c, stream_id, cookie, cookie_length, path, query != NULL ? (size_t) (query - path) : path_length);
    if (u == NULL) {
        nghttp2_submit_rst_stream(c->h2, NGHTTP2_FLAG_NONE, stream_id, NGHTTP2_INTERNAL_ERROR);
        return;
    }
    rq->u = u;
    u->next = c->streams;
    c->streams = u;
    if (strcmp(path, "*") == 0) {
        h2_unavailable(c, u, INVALID_TARGET_BODY);
        return;
    }
    u->rq_chunked_out = !end_stream && !has_length;
    u->rq_done = end_stream;
    u->rq.done = true;
    bytes line = {0};
    bool ok = bputs(&line, method) && bput(&line, " ", 1) && bputs(&line, path) && bputs(&line, " HTTP/1.1")
              && build_upstream_head(u, line.data, blen(&line), &h, u->rq_chunked_out);
    bfree(&line);
    if (!ok || !connect_backend(u)) {
        h2_unavailable(c, u, UNAVAILABLE_BODY);
    }
}

static int h2_on_frame_recv(nghttp2_session *session, const nghttp2_frame *frame, void *user_data)
{
    conn *c = user_data;
    h2_request *rq = nghttp2_session_get_stream_user_data(session, frame->hd.stream_id);
    if (rq == NULL) {
        return 0;
    }
    bool end_stream = (frame->hd.flags & NGHTTP2_FLAG_END_STREAM) != 0;
    if (frame->hd.type == NGHTTP2_HEADERS && frame->headers.cat == NGHTTP2_HCAT_REQUEST && rq->u == NULL) {
        h2_begin_request(c, frame->hd.stream_id, rq, end_stream);
        return 0;
    }
    if (end_stream && rq->u != NULL && !rq->u->rq_done) {
        if (rq->u->rq_chunked_out) {
            bput(&rq->u->to, "0\r\n\r\n", 5);
        }
        rq->u->rq_done = true;
    }
    return 0;
}

static int h2_on_data_chunk_recv(nghttp2_session *session, uint8_t flags, int32_t stream_id, const uint8_t *data, size_t length,
                                 void *user_data)
{
    (void) flags;
    (void) user_data;
    h2_request *rq = nghttp2_session_get_stream_user_data(session, stream_id);
    if (rq == NULL || rq->u == NULL || (rq->u->answered && !rq->u->head_done)) {
        return 0;
    }
    upstream *u = rq->u;
    bool ok = u->rq_chunked_out ? sink_upstream_chunked(u, (const char *) data, length)
                                : sink_upstream_raw(u, (const char *) data, length);
    return ok ? 0 : NGHTTP2_ERR_TEMPORAL_CALLBACK_FAILURE;
}

static int h2_on_frame_send(nghttp2_session *session, const nghttp2_frame *frame, void *user_data)
{
    (void) user_data;
    /* answered while the request body is still open: hyper's h2 resets the
     * stream with NO_ERROR (RFC 9113 8.1) once the response ended */
    if ((frame->hd.type == NGHTTP2_DATA || frame->hd.type == NGHTTP2_HEADERS) && (frame->hd.flags & NGHTTP2_FLAG_END_STREAM)) {
        if (nghttp2_session_get_stream_remote_close(session, frame->hd.stream_id) == 0) {
            nghttp2_submit_rst_stream(session, NGHTTP2_FLAG_NONE, frame->hd.stream_id, NGHTTP2_NO_ERROR);
        }
    }
    return 0;
}

static int h2_on_stream_close(nghttp2_session *session, int32_t stream_id, uint32_t error_code, void *user_data)
{
    (void) error_code;
    conn *c = user_data;
    h2_request *rq = nghttp2_session_get_stream_user_data(session, stream_id);
    if (rq == NULL) {
        return 0;
    }
    nghttp2_session_set_stream_user_data(session, stream_id, NULL);
    upstream *u = rq->u;
    if (u != NULL) {
        for (upstream **link = &c->streams; *link != NULL; link = &(*link)->next) {
            if (*link == u) {
                *link = u->next;
                break;
            }
        }
        if (u->head_done && u->rs.done && u->backend.fd >= 0) {
            u->reusable = u->reusable && u->rq_done && blen(&u->to) == 0 && !u->failed;
            park_backend(u);
        }
        upstream_free(u);
    }
    bfree(&rq->fields);
    free(rq);
    return 0;
}

static nghttp2_session_callbacks *h2_callbacks;

static bool h2_start(conn *c)
{
    if (h2_callbacks == NULL) {
        if (nghttp2_session_callbacks_new(&h2_callbacks) != 0) {
            return false;
        }
        nghttp2_session_callbacks_set_on_begin_headers_callback(h2_callbacks, h2_on_begin_headers);
        nghttp2_session_callbacks_set_on_header_callback(h2_callbacks, h2_on_header);
        nghttp2_session_callbacks_set_on_frame_recv_callback(h2_callbacks, h2_on_frame_recv);
        nghttp2_session_callbacks_set_on_data_chunk_recv_callback(h2_callbacks, h2_on_data_chunk_recv);
        nghttp2_session_callbacks_set_on_frame_send_callback(h2_callbacks, h2_on_frame_send);
        nghttp2_session_callbacks_set_on_stream_close_callback(h2_callbacks, h2_on_stream_close);
    }
    nghttp2_option *option = NULL;
    if (nghttp2_option_new(&option) != 0) {
        return false;
    }
    nghttp2_option_set_max_reserved_remote_streams(option, 0);
    int rc = nghttp2_session_server_new2(&c->h2, h2_callbacks, c, option);
    nghttp2_option_del(option);
    if (rc != 0) {
        c->h2 = NULL;
        return false;
    }
    /* hyper 1.x server defaults, in the order the h2 crate writes them */
    nghttp2_settings_entry settings[] = {
        {NGHTTP2_SETTINGS_MAX_CONCURRENT_STREAMS, 200},
        {NGHTTP2_SETTINGS_INITIAL_WINDOW_SIZE, H2_WINDOW},
        {NGHTTP2_SETTINGS_MAX_FRAME_SIZE, 16384},
        {NGHTTP2_SETTINGS_MAX_HEADER_LIST_SIZE, 16384},
        {NGHTTP2_SETTINGS_ENABLE_CONNECT_PROTOCOL, 1},
    };
    nghttp2_submit_settings(c->h2, NGHTTP2_FLAG_NONE, settings, sizeof settings / sizeof settings[0]);
    c->phase = P_H2;
    c->served = true;
    return true;
}

/* Feeds the client's bytes, moves every stream, queues nghttp2's output. False: c was freed. */
static bool h2_pump(conn *c)
{
    if (blen(&c->in) > 0) {
        ssize_t used = nghttp2_session_mem_recv(c->h2, (const uint8_t *) c->in.data + c->in.start, blen(&c->in));
        if (used < 0) {
            conn_free(c);
            return false;
        }
        bconsume(&c->in, (size_t) used);
        btrim(&c->in);
        if (!c->h2_window_sent) {
            /* the connection window grows to 1 MiB after the client's preface (h2 crate) */
            c->h2_window_sent = true;
            nghttp2_session_set_local_window_size(c->h2, NGHTTP2_FLAG_NONE, 0, H2_WINDOW);
        }
    }
    for (upstream *u = c->streams; u != NULL; u = u->next) {
        h2_pump_stream(c, u);
    }
    if (draining && !c->h2_goaway) {
        c->h2_goaway = true;
        nghttp2_submit_goaway(c->h2, NGHTTP2_FLAG_NONE, nghttp2_session_get_last_proc_stream_id(c->h2), NGHTTP2_NO_ERROR, NULL, 0);
    }
    for (;;) {
        while (blen(&c->out) < 64 * 1024) {
            const uint8_t *data = NULL;
            ssize_t n = nghttp2_session_mem_send(c->h2, &data);
            if (n < 0) {
                conn_free(c);
                return false;
            }
            if (n == 0) {
                break;
            }
            if (!bput(&c->out, data, (size_t) n)) {
                conn_free(c);
                return false;
            }
        }
        int flushed = flush_client(c);
        if (flushed < 0) {
            conn_free(c);
            return false;
        }
        if (flushed == 0 || !nghttp2_session_want_write(c->h2)) {
            break;
        }
    }
    if (blen(&c->out) == 0 && (c->in_eof || (!nghttp2_session_want_read(c->h2) && !nghttp2_session_want_write(c->h2)))) {
        conn_free(c);
        return false;
    }
    update_interest(c);
    return true;
}

/* ---- connections ---- */

static void update_interest(conn *c)
{
    uint32_t client = 0;
    bool out_pending = blen(&c->out) > 0;
    switch (c->phase) {
    case P_HANDSHAKE:
        client = EPOLLIN;
        break;
    case P_HEAD:
        client = EPOLLIN;
        break;
    case P_PROXY:
        /* reading on while the request runs: a close is seen at once, a
         * pipelined request waits in c->in (bounded) */
        if (!c->in_eof && c->up != NULL) {
            bool body = !c->up->rq.done;
            client = (body ? blen(&c->up->to) < HIGH_WATER : blen(&c->in) < MAX_HEAD) ? EPOLLIN : EPOLLRDHUP;
        }
        break;
    case P_TUNNEL:
        client = !c->in_eof && (c->up == NULL || blen(&c->up->to) < HIGH_WATER) ? EPOLLIN : 0;
        break;
    case P_H2:
        client = c->in_eof ? 0 : EPOLLIN;
        break;
    case P_LOCAL:
        break;
    }
    if (out_pending || c->read_wants_write) {
        client |= EPOLLOUT;
    }
    if (c->write_wants_read) {
        client |= EPOLLIN;
    }
    watch(&c->client, client);
    if (c->spare != NULL && c->spare->backend.fd >= 0) {
        watch(&c->spare->backend, EPOLLIN | EPOLLRDHUP);
    }
    upstream *list = c->phase == P_H2 ? c->streams : c->up;
    for (upstream *u = list; u != NULL; u = c->phase == P_H2 ? u->next : NULL) {
        if (u->backend.fd < 0) {
            continue;
        }
        uint32_t backend = 0;
        if (u->connecting) {
            backend = EPOLLOUT;
        } else {
            size_t limit_room = c->phase == P_H2 ? blen(&u->body) : blen(&c->out);
            if (!u->from_eof && blen(&u->from) < HIGH_WATER && limit_room < HIGH_WATER) {
                backend = EPOLLIN | EPOLLRDHUP;
            }
            if (blen(&u->to) > 0) {
                backend |= EPOLLOUT;
            }
        }
        watch(&u->backend, backend);
    }
}

/* Moves bytes until nothing more can move. False: c was freed. */
static bool pump(conn *c)
{
    if (c->ssl != NULL && !c->in_eof && c->phase != P_HANDSHAKE && SSL_has_pending(c->ssl) && blen(&c->in) < HIGH_WATER) {
        if (!fill_client(c, HIGH_WATER)) {
            conn_free(c);
            return false;
        }
    }
    if (c->phase == P_H2) {
        return h2_pump(c);
    }
    if (!pump_h1(c)) {
        if (!c->dead && c->phase == P_H2) {
            if (!h2_start(c)) {
                conn_free(c);
                return false;
            }
            return h2_pump(c);
        }
        return false;
    }
    return true;
}

static void handshake(conn *c)
{
    ERR_clear_error();
    int rc = SSL_accept(c->ssl);
    if (rc == 1) {
        const unsigned char *protocol = NULL;
        unsigned int length = 0;
        SSL_get0_alpn_selected(c->ssl, &protocol, &length);
        c->phase = P_HEAD;
        if (length == 2 && memcmp(protocol, "h2", 2) == 0) {
            c->tls_h2 = true;
            if (!h2_start(c)) {
                conn_free(c);
                return;
            }
        }
        if (!fill_client(c, MAX_HEAD)) {
            conn_free(c);
            return;
        }
        pump(c);
        return;
    }
    int error = SSL_get_error(c->ssl, rc);
    ERR_clear_error();
    if (error == SSL_ERROR_WANT_READ) {
        watch(&c->client, EPOLLIN);
    } else if (error == SSL_ERROR_WANT_WRITE) {
        watch(&c->client, EPOLLOUT);
    } else {
        conn_free(c);
    }
}

static void on_client(conn *c, uint32_t events)
{
    if (c->phase == P_HANDSHAKE) {
        handshake(c);
        return;
    }
    if (events & (EPOLLIN | EPOLLRDHUP | EPOLLHUP | EPOLLERR | (c->read_wants_write ? EPOLLOUT : 0))) {
        bool running = c->phase == P_PROXY && c->up != NULL && c->up->rq.done;
        if (c->phase != P_LOCAL) {
            size_t limit = c->phase == P_HEAD ? MAX_HEAD + READ_CHUNK : running ? MAX_HEAD : HIGH_WATER;
            if (!fill_client(c, limit)) {
                conn_free(c);
                return;
            }
        }
        if (running && (c->in_eof || (events & (EPOLLRDHUP | EPOLLHUP | EPOLLERR)))) {
            /* the client left while its request runs: hyper drops the future */
            conn_free(c);
            return;
        }
    }
    pump(c);
}

static void on_backend(upstream *u, uint32_t events)
{
    conn *c = u->conn;
    if (u == c->spare) {
        /* idle pinned connection: a close or stray bytes retire it */
        c->spare = NULL;
        upstream_free(u);
        return;
    }
    if (u->connecting) {
        if (!(events & (EPOLLOUT | EPOLLERR | EPOLLHUP))) {
            return;
        }
        int error = 0;
        socklen_t length = sizeof error;
        getsockopt(u->backend.fd, SOL_SOCKET, SO_ERROR, &error, &length);
        u->connecting = false;
        if (error != 0) {
            u->failed = true;
            u->from_eof = true;
            close_backend(u);
        }
    }
    if (u->backend.fd >= 0 && (events & (EPOLLIN | EPOLLRDHUP | EPOLLHUP | EPOLLERR))) {
        fill_backend(u);
    }
    pump(c);
}

static void on_accept(void)
{
    for (int i = 0; i < 128; i++) {
        struct sockaddr_storage peer_address;
        socklen_t length = sizeof peer_address;
        int fd = accept4(listener.fd, (struct sockaddr *) &peer_address, &length, SOCK_NONBLOCK | SOCK_CLOEXEC);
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
        conn *c = calloc(1, sizeof *c);
        if (c == NULL) {
            close(fd);
            continue;
        }
        c->client = (peer){K_CLIENT, fd, 0};
        c->phase = P_HEAD;
        c->accepted_ms = now_ms();
        if (peer_address.ss_family == AF_INET6) {
            const struct in6_addr *ip = &((struct sockaddr_in6 *) &peer_address)->sin6_addr;
            inet_ntop(AF_INET6, ip, c->peer_ip, sizeof c->peer_ip);
        } else {
            inet_ntop(AF_INET, &((struct sockaddr_in *) &peer_address)->sin_addr, c->peer_ip, sizeof c->peer_ip);
        }
        c->next = conns;
        if (conns != NULL) {
            conns->prev = c;
        }
        conns = c;
        conn_count++;
        if (tls_ctx != NULL) {
            c->ssl = SSL_new(tls_ctx);
            if (c->ssl == NULL || SSL_set_fd(c->ssl, fd) != 1) {
                conn_free(c);
                continue;
            }
            SSL_set_accept_state(c->ssl);
            c->phase = P_HANDSHAKE;
            watch(&c->client, EPOLLIN);
            continue;
        }
        update_interest(c);
    }
}

static void reap(void)
{
    while (graveyard != NULL) {
        conn *c = graveyard;
        graveyard = c->next;
        free(c);
    }
    while (upstream_graveyard != NULL) {
        upstream *u = upstream_graveyard;
        upstream_graveyard = u->next;
        free(u);
    }
}

/* Idle HTTP/1 connections close, HTTP/2 gets GOAWAY. True: nothing in flight. */
static bool drain(void)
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
    conn *c = conns;
    while (c != NULL) {
        conn *next = c->next;
        if ((c->phase == P_HEAD && blen(&c->in) == 0) || c->phase == P_HANDSHAKE) {
            conn_free(c);
        } else if (c->phase == P_H2) {
            if (!c->h2_goaway) {
                h2_pump(c);
            }
            active = true;
        } else if (c->phase != P_TUNNEL) {
            active = true;
        }
        c = next;
    }
    reap();
    return !active;
}

/* ---- TLS identity ---- */

static int select_alpn(SSL *ssl, const unsigned char **out, unsigned char *out_length, const unsigned char *in,
                       unsigned int in_length, void *arg)
{
    (void) ssl;
    (void) arg;
    static const unsigned char protocols[] = "\x02h2\x08http/1.1";
    unsigned char *selected = NULL;
    if (SSL_select_next_proto(&selected, out_length, protocols, sizeof protocols - 1, in, in_length) != OPENSSL_NPN_NEGOTIATED) {
        return SSL_TLSEXT_ERR_NOACK;
    }
    *out = selected;
    return SSL_TLSEXT_ERR_OK;
}

static bool load_tls(const config *c, char *error, size_t size)
{
    SSL_CTX *ctx = SSL_CTX_new(TLS_server_method());
    char reason[256] = "unknown error";
    if (ctx == NULL) {
        snprintf(error, size, "cannot load traffic TLS identity: cannot create a TLS context");
        return false;
    }
    SSL_CTX_set_min_proto_version(ctx, TLS1_2_VERSION);
    SSL_CTX_set_options(ctx, SSL_OP_NO_COMPRESSION | SSL_OP_NO_RENEGOTIATION | SSL_OP_CIPHER_SERVER_PREFERENCE
                                 | SSL_OP_IGNORE_UNEXPECTED_EOF);
    SSL_CTX_set_mode(ctx, SSL_MODE_ENABLE_PARTIAL_WRITE | SSL_MODE_ACCEPT_MOVING_WRITE_BUFFER);
    SSL_CTX_set_read_ahead(ctx, 1);
    /* the rustls suites: ECDHE + AEAD only */
    SSL_CTX_set_cipher_list(ctx, "ECDHE-ECDSA-AES128-GCM-SHA256:ECDHE-RSA-AES128-GCM-SHA256:ECDHE-ECDSA-AES256-GCM-SHA384:"
                                 "ECDHE-RSA-AES256-GCM-SHA384:ECDHE-ECDSA-CHACHA20-POLY1305:ECDHE-RSA-CHACHA20-POLY1305");
    SSL_CTX_set_ciphersuites(ctx, "TLS_AES_128_GCM_SHA256:TLS_AES_256_GCM_SHA384:TLS_CHACHA20_POLY1305_SHA256");
    SSL_CTX_set_alpn_select_cb(ctx, select_alpn, NULL);
    bool ok = SSL_CTX_use_certificate_chain_file(ctx, c->certificate) == 1
              && SSL_CTX_use_PrivateKey_file(ctx, c->private_key, SSL_FILETYPE_PEM) == 1 && SSL_CTX_check_private_key(ctx) == 1;
    if (!ok) {
        unsigned long code = ERR_peek_last_error();
        if (code != 0) {
            ERR_error_string_n(code, reason, sizeof reason);
        }
        ERR_clear_error();
        SSL_CTX_free(ctx);
        /* the reason only: the key path stays out of every message */
        snprintf(error, size, "cannot load traffic TLS identity: %s", reason);
        return false;
    }
    tls_ctx = ctx;
    return true;
}

/* ---- main ---- */

static int bind_listener(const address *a, char *error, size_t size)
{
    int fd = socket(a->sa.ss_family, SOCK_STREAM | SOCK_NONBLOCK | SOCK_CLOEXEC, 0);
    if (fd >= 0) {
        int one = 1;
        setsockopt(fd, SOL_SOCKET, SO_REUSEADDR, &one, sizeof one);
        if (a->sa.ss_family == AF_INET6) {
            setsockopt(fd, IPPROTO_IPV6, IPV6_V6ONLY, &one, sizeof one);
        }
        if (bind(fd, (const struct sockaddr *) &a->sa, a->length) == 0 && listen(fd, SOMAXCONN) == 0) {
            return fd;
        }
    }
    int code = errno;
    if (fd >= 0) {
        close(fd);
    }
    snprintf(error, size, "cannot bind PAM traffic ingress %s: %s (os error %d)", a->text, strerror(code), code);
    return -1;
}

int pamc_traffic_proxy_main(int argc, char **argv)
{
    if (argc != 3) {
        return pamc_fail(PAMC_E_COMMAND, "__traffic_proxy requires config, state and metrics paths");
    }
    config_path = argv[0];
    state_path = argv[1];
    metrics_path = argv[2];
    char error[1024];
    struct stat st;
    if (!load_config(config_path, &current, error, sizeof error)) {
        return pamc_fail(PAMC_E_COMMAND, "%s", error);
    }
    if (stat(config_path, &st) == 0) {
        config_stamp = st;
        config_stamp_valid = true;
    }
    signal(SIGPIPE, SIG_IGN);
    struct sigaction action;
    memset(&action, 0, sizeof action);
    action.sa_handler = on_stop;
    sigaction(SIGTERM, &action, NULL);
    sigaction(SIGINT, &action, NULL);
    int listen_fd = bind_listener(&current.listen, error, sizeof error);
    if (listen_fd < 0) {
        return pamc_fail(PAMC_E_COMMAND, "%s", error);
    }
    if (current.tls && !load_tls(&current, error, sizeof error)) {
        close(listen_fd);
        return pamc_fail(PAMC_E_COMMAND, "%s", error);
    }
    epoll_fd = epoll_create1(EPOLL_CLOEXEC);
    if (epoll_fd < 0) {
        close(listen_fd);
        return pamc_fail(PAMC_E_COMMAND, "cannot create the traffic event loop: %s", strerror(errno));
    }
    reset_counters(current.generation);
    update_date();
    listener.fd = listen_fd;
    watch(&listener, EPOLLIN);
    if (!publish_ready()) {
        return pamc_fail(PAMC_E_COMMAND, "cannot publish traffic ingress state %s: %s", state_path, strerror(errno));
    }
    write_metrics(true);
    uint64_t next_config = now_ms() + CONFIG_INTERVAL_MS, next_metrics = now_ms() + METRICS_INTERVAL_MS;
    uint64_t last_second = now_ms(), drain_deadline = 0;
    struct epoll_event events[256];
    for (;;) {
        uint64_t now = now_ms();
        uint64_t next = next_config < next_metrics ? next_config : next_metrics;
        int timeout = next > now ? (int) (next - now) : 0;
        int n = epoll_wait(epoll_fd, events, 256, timeout);
        for (int i = 0; i < n; i++) {
            peer *p = events[i].data.ptr;
            if (p->kind == K_LISTENER) {
                if (!draining) {
                    on_accept();
                }
            } else if (p->kind == K_CLIENT) {
                conn *c = (conn *) ((char *) p - offsetof(conn, client));
                if (!c->dead && c->client.fd >= 0) {
                    on_client(c, events[i].events);
                }
            } else {
                upstream *u = (upstream *) ((char *) p - offsetof(upstream, backend));
                if (!u->dead && u->backend.fd >= 0 && !u->conn->dead) {
                    on_backend(u, events[i].events);
                }
            }
        }
        reap();
        now = now_ms();
        if (now - last_second >= 1000) {
            last_second = now;
            update_date();
            if (trim_pending && conn_count == 0) {
                trim_pending = false;
                malloc_trim(0);
            }
            if (accept_paused && listener.fd >= 0 && !draining) {
                accept_paused = false;
                watch(&listener, EPOLLIN);
            }
            size_t kept = 0;
            for (size_t i = 0; i < idle_count; i++) {
                if (now - idle_pool[i].since >= POOL_IDLE_MS) {
                    close(idle_pool[i].fd);
                } else {
                    idle_pool[kept++] = idle_pool[i];
                }
            }
            idle_count = kept;
            for (conn *c = conns; c != NULL && tls_ctx != NULL;) {
                conn *next = c->next;
                if (c->phase == P_HANDSHAKE && now - c->accepted_ms >= HANDSHAKE_TIMEOUT_MS) {
                    conn_free(c);
                }
                c = next;
            }
        }
        if (now >= next_config) {
            reload_config();
            next_config = now + CONFIG_INTERVAL_MS;
        }
        if (now >= next_metrics) {
            write_metrics(false);
            next_metrics = now + METRICS_INTERVAL_MS;
        }
        if (stop_requested) {
            if (drain_deadline == 0) {
                drain_deadline = tls_ctx != NULL ? now + SHUTDOWN_GRACE_MS : UINT64_MAX;
            }
            if (drain() || now >= drain_deadline) {
                break;
            }
        }
    }
    while (conns != NULL) {
        conn_free(conns);
    }
    reap();
    for (size_t i = 0; i < idle_count; i++) {
        close(idle_pool[i].fd);
    }
    write_metrics(true);
    unlink(state_path);
    if (tls_ctx != NULL) {
        SSL_CTX_free(tls_ctx);
    }
    close(epoll_fd);
    return 0;
}
