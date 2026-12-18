/*
 * Master side of the control planes: the admin token (admin_auth.rs), the
 * cluster snapshot (set_cluster_health), the admin HTTP endpoint
 * (control_plane.rs ControlPlane) and the services thread that also drives
 * the pool ingress (ingress.c).
 *
 * Differences from the Rust implementation, all on the safe side: the admin
 * endpoint serves connections concurrently on epoll (Rust accepts one at a
 * time, polling every 20 ms) and waits for the whole request head (Rust
 * parses whatever its single read() returned).
 *
 * Worker records follow Rust: each worker publishes its own (control_worker.c,
 * the WorkerStateReporter port) into a MAP_SHARED slot, the master copies the
 * published ones into the snapshot on its 100 ms supervision tick
 * (set_cluster_health; a worker without a record is not listed), and
 * "deadline exceeded" is Busy with the oldest PHP execution's deadline passed
 * when the admin request comes. desiredWorkers counts the HTTP and the task
 * workers, so /ready answers 200 once all of them are up (PAM 2.2.28).
 */
#define _GNU_SOURCE
#include <arpa/inet.h>
#include <errno.h>
#include <fcntl.h>
#include <pthread.h>
#include <stdarg.h>
#include <stdatomic.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/epoll.h>
#include <sys/eventfd.h>
#include <sys/mman.h>
#include <sys/socket.h>
#include <sys/uio.h>
#include <netinet/in.h>
#include <netinet/tcp.h>
#include <sys/stat.h>
#include <unistd.h>

#include "control.h"

/* ---- admin token ---- */

static uint8_t token_digest[32];
static bool token_configured;

static bool valid_token(const char *token, size_t length)
{
    if (length < 32 || length > 256) {
        return false;
    }
    for (size_t i = 0; i < length; i++) {
        if (token[i] <= 0x20 || token[i] >= 0x7f) {
            return false;
        }
    }
    return true;
}

static bool valid_utf8(const unsigned char *p, size_t length)
{
    size_t i = 0;
    while (i < length) {
        unsigned char c = p[i];
        size_t extra;
        if (c < 0x80) {
            extra = 0;
        } else if (c >= 0xc2 && c <= 0xdf) {
            extra = 1;
        } else if ((c & 0xf0) == 0xe0) {
            extra = 2;
        } else if (c >= 0xf0 && c <= 0xf4) {
            extra = 3;
        } else {
            return false;
        }
        if (i + extra >= length + (extra == 0 ? 1 : 0) && extra > 0) {
            return false;
        }
        for (size_t k = 1; k <= extra; k++) {
            if ((p[i + k] & 0xc0) != 0x80) {
                return false;
            }
        }
        i += extra + 1;
    }
    return true;
}

static bool token_fail(char *error, size_t size, const char *format, ...) __attribute__((format(printf, 3, 4)));
static bool token_fail(char *error, size_t size, const char *format, ...)
{
    va_list arguments;
    va_start(arguments, format);
    vsnprintf(error, size, format, arguments);
    va_end(arguments);
    return false;
}

#define TOKEN_FILE "PAM_ADMIN_TOKEN_FILE"
#define TOKEN_INVALID "admin token must contain 32 to 256 non-whitespace ASCII characters"

static bool read_token_file(const char *path, char *error, size_t size)
{
    struct stat link;
    if (lstat(path, &link) != 0) {
        return token_fail(error, size, "cannot inspect " TOKEN_FILE " %s: %s (os error %d)", path, strerror(errno), errno);
    }
    if (S_ISLNK(link.st_mode) || !S_ISREG(link.st_mode)) {
        return token_fail(error, size, TOKEN_FILE " must reference a regular non-symlink file");
    }
    if (link.st_size > 258) {
        return token_fail(error, size, TOKEN_FILE " exceeds the 258-byte limit");
    }
    int fd = open(path, O_RDONLY | O_NOFOLLOW | O_CLOEXEC);
    if (fd < 0) {
        return token_fail(error, size, "cannot open " TOKEN_FILE " %s: %s (os error %d)", path, strerror(errno), errno);
    }
    struct stat opened;
    if (fstat(fd, &opened) != 0) {
        int code = errno;
        close(fd);
        return token_fail(error, size, "cannot inspect opened " TOKEN_FILE " %s: %s (os error %d)", path, strerror(code), code);
    }
    if (!S_ISREG(opened.st_mode) || opened.st_dev != link.st_dev || opened.st_ino != link.st_ino) {
        close(fd);
        return token_fail(error, size, TOKEN_FILE " changed while it was being opened");
    }
    char bytes[260];
    size_t length = 0;
    for (;;) {
        ssize_t got = read(fd, bytes + length, 259 - length);
        if (got < 0 && errno == EINTR) {
            continue;
        }
        if (got < 0) {
            int code = errno;
            close(fd);
            explicit_bzero(bytes, sizeof bytes);
            return token_fail(error, size, "cannot read " TOKEN_FILE " %s: %s (os error %d)", path, strerror(code), code);
        }
        if (got == 0 || length + (size_t) got >= 259) {
            length += (size_t) got;
            break;
        }
        length += (size_t) got;
    }
    close(fd);
    bool ok;
    if (length > 258) {
        ok = token_fail(error, size, TOKEN_FILE " exceeds the 258-byte limit");
    } else {
        if (length >= 2 && bytes[length - 2] == '\r' && bytes[length - 1] == '\n') {
            length -= 2;
        } else if (length >= 1 && bytes[length - 1] == '\n') {
            length -= 1;
        }
        if (!valid_utf8((const unsigned char *) bytes, length)) {
            ok = token_fail(error, size, TOKEN_FILE " must contain valid ASCII");
        } else if (!valid_token(bytes, length)) {
            ok = token_fail(error, size, TOKEN_INVALID);
        } else {
            pamc_admin_sha256(bytes, length, token_digest);
            ok = true;
        }
    }
    explicit_bzero(bytes, sizeof bytes);
    return ok;
}

bool pamc_admin_token_load(bool *present, char *error, size_t size)
{
    const char *direct = getenv("PAM_ADMIN_TOKEN");
    const char *file = getenv(TOKEN_FILE);
    *present = false;
    token_configured = false;
    if (direct != NULL && !valid_utf8((const unsigned char *) direct, strlen(direct))) {
        return token_fail(error, size, "PAM_ADMIN_TOKEN must be valid UTF-8");
    }
    if (file != NULL && !valid_utf8((const unsigned char *) file, strlen(file))) {
        return token_fail(error, size, TOKEN_FILE " must be valid UTF-8");
    }
    if (direct != NULL && file != NULL) {
        return token_fail(error, size, "set only one of PAM_ADMIN_TOKEN or " TOKEN_FILE);
    }
    if (direct != NULL) {
        if (!valid_token(direct, strlen(direct))) {
            return token_fail(error, size, TOKEN_INVALID);
        }
        pamc_admin_sha256(direct, strlen(direct), token_digest);
    } else if (file != NULL) {
        if (!read_token_file(file, error, size)) {
            return false;
        }
    } else {
        return true;
    }
    token_configured = true;
    *present = true;
    return true;
}

/* ---- addresses ---- */

bool pamc_cp_parse_address(const char *text, struct sockaddr_storage *out, socklen_t *length)
{
    memset(out, 0, sizeof *out);
    char host[64];
    const char *port;
    if (text[0] == '[') {
        const char *close = strchr(text, ']');
        if (close == NULL || close[1] != ':' || (size_t) (close - text - 1) >= sizeof host) {
            return false;
        }
        memcpy(host, text + 1, (size_t) (close - text - 1));
        host[close - text - 1] = '\0';
        port = close + 2;
        struct sockaddr_in6 *v6 = (struct sockaddr_in6 *) out;
        v6->sin6_family = AF_INET6;
        v6->sin6_port = htons((uint16_t) strtoul(port, NULL, 10));
        *length = sizeof *v6;
        return inet_pton(AF_INET6, host, &v6->sin6_addr) == 1;
    }
    const char *colon = strrchr(text, ':');
    if (colon == NULL || (size_t) (colon - text) >= sizeof host) {
        return false;
    }
    memcpy(host, text, (size_t) (colon - text));
    host[colon - text] = '\0';
    struct sockaddr_in *v4 = (struct sockaddr_in *) out;
    v4->sin_family = AF_INET;
    v4->sin_port = htons((uint16_t) strtoul(colon + 1, NULL, 10));
    *length = sizeof *v4;
    return inet_pton(AF_INET, host, &v4->sin_addr) == 1;
}

void pamc_cp_format_address(const struct sockaddr *address, char *out, size_t size)
{
    char host[INET6_ADDRSTRLEN] = "?";
    if (address->sa_family == AF_INET6) {
        const struct sockaddr_in6 *v6 = (const struct sockaddr_in6 *) address;
        inet_ntop(AF_INET6, &v6->sin6_addr, host, sizeof host);
        snprintf(out, size, "[%s]:%u", host, ntohs(v6->sin6_port));
    } else {
        const struct sockaddr_in *v4 = (const struct sockaddr_in *) address;
        inet_ntop(AF_INET, &v4->sin_addr, host, sizeof host);
        snprintf(out, size, "%s:%u", host, ntohs(v4->sin_port));
    }
}

/* ---- shared metrics slots and the snapshot ---- */

static pamc_cp_metrics *metrics_slots; /* MAP_SHARED, inherited by every worker */
static size_t metrics_capacity;

static pthread_mutex_t snapshot_lock = PTHREAD_MUTEX_INITIALIZER;
static bool snap_live, snap_startup;
static uint64_t snap_generation;
static size_t snap_desired;
/* records as of the last publish (set_cluster_health): workers that have
 * published one (Rust's worker_record() finds a state file) */
static pamc_cp_record *snap_records;
static uint64_t *snap_deadlines;
static size_t snap_count, snap_capacity;

bool pamc_control_prepare(bool admin, size_t capacity, pamc_worker_slot *heartbeats)
{
    (void) heartbeats; /* the deadline comes from the worker's record, like Rust */
    if (!admin) {
        return true;
    }
    void *memory = mmap(NULL, capacity * sizeof(pamc_cp_metrics), PROT_READ | PROT_WRITE, MAP_SHARED | MAP_ANONYMOUS, -1, 0);
    if (memory == MAP_FAILED) {
        return false;
    }
    metrics_slots = memory;
    metrics_capacity = capacity;
    return true;
}

/* The master hands slot `index` to a new worker incarnation. */
void pamc_control_reset_slot(size_t index)
{
    if (metrics_slots != NULL && index < metrics_capacity) {
        for (int i = 0; i < CPM_COUNT; i++) {
            __atomic_store_n(&metrics_slots[index].v[i], 0, __ATOMIC_RELAXED);
        }
    }
}

/* Worker side (control_worker.c): this process's slot, or NULL. */
pamc_cp_metrics *pamc_control_metrics_slot(uint32_t slot)
{
    return metrics_slots != NULL && slot < metrics_capacity ? &metrics_slots[slot] : NULL;
}

/* A consistent copy of a worker's record (the worker's publisher thread
 * writes it under a sequence counter). False: no record yet. */
static bool read_record(uint32_t slot, pamc_cp_metrics *out)
{
    if (metrics_slots == NULL || slot >= metrics_capacity) {
        return false;
    }
    const pamc_cp_metrics *source = &metrics_slots[slot];
    for (int attempt = 0; attempt < 1000; attempt++) {
        uint64_t before = __atomic_load_n(&source->v[CPM_SEQUENCE], __ATOMIC_ACQUIRE);
        if (before & 1) {
            continue;
        }
        for (int k = 0; k < CPM_COUNT; k++) {
            out->v[k] = __atomic_load_n(&source->v[k], __ATOMIC_RELAXED);
        }
        __atomic_thread_fence(__ATOMIC_ACQUIRE);
        if (__atomic_load_n(&source->v[CPM_SEQUENCE], __ATOMIC_RELAXED) == before) {
            return out->v[CPM_STATE] != 0;
        }
    }
    return false;
}

bool pamc_control_slot_published(size_t index)
{
    if (metrics_slots == NULL) {
        return true;
    }
    pamc_cp_metrics record;
    return index < metrics_capacity && read_record((uint32_t) index, &record) && record.v[CPM_STATE] != CP_STARTING;
}

void pamc_control_publish(bool live, bool startup_complete, uint64_t generation, size_t desired, const pamc_cp_worker *workers,
                          size_t count)
{
    pthread_mutex_lock(&snapshot_lock);
    if (count > snap_capacity) {
        size_t next = count < 16 ? 16 : count * 2;
        pamc_cp_record *records = realloc(snap_records, next * sizeof *records);
        if (records != NULL) {
            snap_records = records;
        }
        uint64_t *deadlines = records != NULL ? realloc(snap_deadlines, next * sizeof *deadlines) : NULL;
        if (deadlines != NULL) {
            snap_deadlines = deadlines;
        }
        if (records == NULL || deadlines == NULL) {
            pthread_mutex_unlock(&snapshot_lock);
            return;
        }
        snap_capacity = next;
    }
    size_t kept = 0;
    for (size_t i = 0; i < count; i++) {
        const pamc_cp_worker *w = &workers[i];
        pamc_cp_record *r = &snap_records[kept];
        memset(r, 0, sizeof *r);
        if (!read_record(w->slot, &r->metrics)) {
            continue;
        }
        r->id = w->id;
        r->generation = w->generation;
        r->pid = (uint32_t) w->pid;
        r->pool = pamc_pool_name(w->pool);
        r->state = (uint8_t) (r->metrics.v[CPM_STATE] > 255 ? 255 : r->metrics.v[CPM_STATE]);
        snap_deadlines[kept] = r->metrics.v[CPM_DEADLINE_MS];
        kept++;
    }
    snap_count = kept;
    snap_live = live;
    snap_startup = startup_complete;
    snap_generation = generation;
    snap_desired = desired;
    pthread_mutex_unlock(&snapshot_lock);
}

/* Builds the records the renderers read (caller frees snapshot->workers). */
static bool take_snapshot(pamc_cp_snapshot *out)
{
    memset(out, 0, sizeof *out);
    pthread_mutex_lock(&snapshot_lock);
    out->live = snap_live;
    out->startup_complete = snap_startup;
    out->generation = snap_generation;
    out->desired_workers = snap_desired;
    out->count = snap_count;
    /* one reusable buffer: only the services thread takes snapshots */
    static pamc_cp_record *records;
    static size_t records_capacity;
    if (snap_count > records_capacity) {
        pamc_cp_record *grown = realloc(records, snap_count * sizeof *records);
        if (grown == NULL) {
            pthread_mutex_unlock(&snapshot_lock);
            return false;
        }
        records = grown;
        records_capacity = snap_count;
    }
    out->workers = snap_count > 0 ? records : NULL;
    if (snap_count > 0) {
        memcpy(records, snap_records, snap_count * sizeof *records);
    }
    /* WorkerRuntimeRecord::deadline_exceeded, evaluated when the request comes */
    struct timespec wall;
    clock_gettime(CLOCK_REALTIME, &wall);
    uint64_t now = (uint64_t) wall.tv_sec * 1000u + (uint64_t) wall.tv_nsec / 1000000u;
    for (size_t i = 0; i < snap_count; i++) {
        records[i].deadline_exceeded = pamc_cp_deadline_exceeded(records[i].state, snap_deadlines[i], now);
    }
    pthread_mutex_unlock(&snapshot_lock);
    return true;
}

/* ---- services thread ---- */

#define ADMIN_READ_TIMEOUT_MS 250
#define ADMIN_WRITE_TIMEOUT_MS 1000
#define ADMIN_MAX_CONNECTIONS 1024
#define INGRESS_DRAIN_MS 5000

typedef struct admin_conn {
    cp_handle handle;
    int fd;
    struct admin_conn *next, *prev;
    uint64_t deadline;
    bool writing;
    bool registered; /* in the epoll set (only when a read or write would block) */
    size_t length;
    char *out;
    size_t out_length, sent;
    char request[8 * 1024];
} admin_conn;

static int epoll_fd = -1;
static int wake_fd = -1;
static int admin_fd = -1;
static int ingress_fd = -1;
static cp_handle wake_handle = {CP_KIND_WAKE};
static cp_handle admin_handle = {CP_KIND_ADMIN_LISTENER};
static admin_conn *admin_connections;
static size_t admin_connection_count;
static char admin_text[80];
static pthread_t services;
static bool services_running;
static atomic_int stop_phase;

static uint64_t mono_ms(void)
{
    return pamc_cluster_monotonic_ms();
}

static admin_conn *admin_spare[16]; /* recycled connection records (8 KiB each) */
static size_t admin_spare_count;

static void admin_watch(admin_conn *c, uint32_t events)
{
    struct epoll_event event = {.events = events, .data.ptr = c};
    if (epoll_ctl(epoll_fd, c->registered ? EPOLL_CTL_MOD : EPOLL_CTL_ADD, c->fd, &event) == 0) {
        c->registered = true;
    }
}

static void admin_close(admin_conn *c)
{
    if (c->registered) {
        epoll_ctl(epoll_fd, EPOLL_CTL_DEL, c->fd, NULL);
    }
    close(c->fd);
    if (c->prev != NULL) {
        c->prev->next = c->next;
    } else {
        admin_connections = c->next;
    }
    if (c->next != NULL) {
        c->next->prev = c->prev;
    }
    admin_connection_count--;
    free(c->out);
    if (admin_spare_count < sizeof admin_spare / sizeof admin_spare[0]) {
        admin_spare[admin_spare_count++] = c;
    } else {
        free(c);
    }
}

static const char *reason_phrase(int status)
{
    switch (status) {
    case 200: return "OK";
    case 401: return "Unauthorized";
    case 404: return "Not Found";
    case 405: return "Method Not Allowed";
    default: return "Service Unavailable";
    }
}

/* control_plane.rs respond(): one request per connection, then close. */
static void admin_respond(admin_conn *c)
{
    char *request = c->request;
    request[c->length] = '\0';
    /* only the valid UTF-8 prefix counts (Rust: from_utf8 or empty) */
    if (!valid_utf8((const unsigned char *) request, c->length)) {
        request[0] = '\0';
    }
    char *line_end = strstr(request, "\n");
    size_t first_length = line_end != NULL ? (size_t) (line_end - request) : strlen(request);
    char first[1024];
    snprintf(first, sizeof first, "%.*s", (int) (first_length < sizeof first ? first_length : sizeof first - 1), request);
    char *save = NULL;
    char *method = strtok_r(first, " \t\r\f\v", &save);
    char *path = method != NULL ? strtok_r(NULL, " \t\r\f\v", &save) : NULL;
    /* bearer: the first `authorization` header line that has a "Bearer " value */
    const char *bearer = NULL;
    size_t bearer_length = 0;
    char *cursor = line_end != NULL ? line_end + 1 : NULL;
    while (cursor != NULL && *cursor != '\0') {
        char *next = strchr(cursor, '\n');
        size_t length = next != NULL ? (size_t) (next - cursor) : strlen(cursor);
        if (length > 0 && cursor[length - 1] == '\r') {
            length--;
        }
        char *colon = memchr(cursor, ':', length);
        if (colon != NULL && (size_t) (colon - cursor) == 13 && strncasecmp(cursor, "authorization", 13) == 0) {
            const char *value = colon + 1;
            const char *end = cursor + length;
            while (value < end && (*value == ' ' || *value == '\t')) {
                value++;
            }
            while (end > value && (end[-1] == ' ' || end[-1] == '\t')) {
                end--;
            }
            if ((size_t) (end - value) >= 7 && memcmp(value, "Bearer ", 7) == 0) {
                bearer = value + 7;
                bearer_length = (size_t) (end - bearer);
                break;
            }
        }
        cursor = next != NULL ? next + 1 : NULL;
    }
    pamc_cp_snapshot snapshot;
    pamc_cp_response response;
    if (!take_snapshot(&snapshot)) {
        admin_close(c);
        return;
    }
    pamc_cp_route(method != NULL ? method : "", path != NULL ? path : "", &snapshot, token_configured ? token_digest : NULL,
                  bearer, bearer_length, &response);
    /* HTTP/1.1 %d %s\r\nContent-Type: %s\r\nContent-Length: %zu\r\nCache-Control: no-store\r\n[WWW-Authenticate]
     * Connection: close\r\n\r\n, assembled without printf (every probe pays for it) */
    char head[320];
    int head_length = 0;
    {
        static const char challenge[] = "WWW-Authenticate: Bearer realm=\"pam-control-plane\"\r\n";
        const char *reason = reason_phrase(response.status);
        size_t type_length = strlen(response.content_type);
        if (type_length > 128) {
            type_length = 128;
        }
        char digits[24];
        int n = 0;
        size_t value = response.length;
        do {
            digits[sizeof digits - 1 - n++] = (char) ('0' + value % 10);
            value /= 10;
        } while (value != 0);
        size_t at = 0;
#define HEAD_ADD(text, size) (memcpy(head + at, (text), (size)), at += (size))
        HEAD_ADD("HTTP/1.1 ", 9);
        head[at++] = (char) ('0' + response.status / 100 % 10);
        head[at++] = (char) ('0' + response.status / 10 % 10);
        head[at++] = (char) ('0' + response.status % 10);
        head[at++] = ' ';
        HEAD_ADD(reason, strlen(reason));
        HEAD_ADD("\r\nContent-Type: ", 16);
        HEAD_ADD(response.content_type, type_length);
        HEAD_ADD("\r\nContent-Length: ", 18);
        HEAD_ADD(digits + sizeof digits - n, (size_t) n);
        HEAD_ADD("\r\nCache-Control: no-store\r\n", 27);
        if (response.status == 401) {
            HEAD_ADD(challenge, sizeof challenge - 1);
        }
        HEAD_ADD("Connection: close\r\n\r\n", 21);
#undef HEAD_ADD
        head_length = (int) at;
    }
    /* write now: the socket buffer almost always takes the whole answer */
    struct iovec iov[2] = {{head, (size_t) head_length}, {response.body, response.length}};
    size_t total = (size_t) head_length + response.length;
    ssize_t written;
    do {
        written = writev(c->fd, iov, response.length > 0 ? 2 : 1);
    } while (written < 0 && errno == EINTR);
    if (written == (ssize_t) total || (written < 0 && errno != EAGAIN && errno != EWOULDBLOCK)) {
        free(response.body);
        admin_close(c);
        return;
    }
    size_t done = written > 0 ? (size_t) written : 0;
    c->out = malloc(total - done);
    if (c->out == NULL) {
        free(response.body);
        admin_close(c);
        return;
    }
    size_t at = 0;
    if (done < (size_t) head_length) {
        memcpy(c->out, head + done, (size_t) head_length - done);
        at = (size_t) head_length - done;
        done = 0;
    } else {
        done -= (size_t) head_length;
    }
    if (response.length > done) {
        memcpy(c->out + at, response.body + done, response.length - done);
        at += response.length - done;
    }
    free(response.body);
    c->out_length = at;
    c->sent = 0;
    c->writing = true;
    c->deadline = mono_ms() + ADMIN_WRITE_TIMEOUT_MS;
    admin_watch(c, EPOLLOUT);
}

static void admin_write(admin_conn *c)
{
    while (c->sent < c->out_length) {
        ssize_t written = send(c->fd, c->out + c->sent, c->out_length - c->sent, MSG_NOSIGNAL);
        if (written < 0 && errno == EINTR) {
            continue;
        }
        if (written < 0 && (errno == EAGAIN || errno == EWOULDBLOCK)) {
            return;
        }
        if (written <= 0) {
            break;
        }
        c->sent += (size_t) written;
    }
    admin_close(c);
}

static void admin_read(admin_conn *c)
{
    for (;;) {
        ssize_t got = recv(c->fd, c->request + c->length, sizeof c->request - 1 - c->length, 0);
        if (got < 0 && errno == EINTR) {
            continue;
        }
        if (got < 0 && (errno == EAGAIN || errno == EWOULDBLOCK)) {
            if (!c->registered) {
                admin_watch(c, EPOLLIN);
            }
            break;
        }
        if (got <= 0) {
            if (c->length == 0) {
                admin_close(c);
            } else {
                admin_respond(c);
            }
            return;
        }
        c->length += (size_t) got;
        c->request[c->length] = '\0';
        if (c->length == sizeof c->request - 1 || strstr(c->request, "\r\n\r\n") != NULL
            || strstr(c->request, "\n\n") != NULL) {
            admin_respond(c);
            return;
        }
    }
}

static void admin_accept(void)
{
    for (int i = 0; i < 64; i++) {
        int fd = accept4(admin_fd, NULL, NULL, SOCK_NONBLOCK | SOCK_CLOEXEC);
        if (fd < 0) {
            if (errno == EINTR || errno == ECONNABORTED) {
                continue;
            }
            if (errno != EAGAIN && errno != EWOULDBLOCK) {
                fprintf(stderr, "pam: control plane accept failed: %s (os error %d)\n", strerror(errno), errno);
            }
            return;
        }
        admin_conn *c = admin_connection_count >= ADMIN_MAX_CONNECTIONS ? NULL
                        : admin_spare_count > 0                    ? admin_spare[--admin_spare_count]
                                                                   : malloc(sizeof *c);
        if (c == NULL) {
            close(fd);
            continue;
        }
        c->handle.kind = CP_KIND_ADMIN_CONNECTION;
        c->fd = fd;
        c->length = 0;
        c->out = NULL;
        c->writing = false;
        c->registered = false;
        c->deadline = mono_ms() + ADMIN_READ_TIMEOUT_MS;
        c->prev = NULL;
        c->next = admin_connections;
        if (admin_connections != NULL) {
            admin_connections->prev = c;
        }
        admin_connections = c;
        admin_connection_count++;
        admin_read(c); /* the request is usually there already: epoll only if it is not */
    }
}

static void admin_sweep(uint64_t now)
{
    admin_conn *c = admin_connections;
    while (c != NULL) {
        admin_conn *next = c->next;
        if (now >= c->deadline) {
            if (!c->writing && c->length > 0) {
                admin_respond(c); /* read timeout with a partial request: answer what came */
            } else {
                admin_close(c);
            }
        }
        c = next;
    }
}

static void admin_shutdown(void)
{
    while (admin_connections != NULL) {
        admin_close(admin_connections);
    }
    while (admin_spare_count > 0) {
        free(admin_spare[--admin_spare_count]);
    }
    if (admin_fd >= 0) {
        epoll_ctl(epoll_fd, EPOLL_CTL_DEL, admin_fd, NULL);
        close(admin_fd);
        admin_fd = -1;
    }
}

static void *services_main(void *unused)
{
    (void) unused;
    struct epoll_event events[128];
    uint64_t last_sweep = mono_ms();
    uint64_t drain_deadline = 0;
    for (;;) {
        int phase = atomic_load(&stop_phase);
        if (phase == 1) {
            uint64_t now = mono_ms();
            if (drain_deadline == 0) {
                drain_deadline = now + INGRESS_DRAIN_MS;
            }
            if (ingress_fd < 0 || pamc_ingress_drain() || now >= drain_deadline) {
                break;
            }
        }
        int timeout = admin_connections != NULL || phase == 1 ? 50 : 100;
        int count = epoll_wait(epoll_fd, events, 128, timeout);
        for (int i = 0; i < count; i++) {
            cp_handle *handle = events[i].data.ptr;
            switch (handle->kind) {
            case CP_KIND_WAKE: {
                uint64_t value;
                ssize_t ignored = read(wake_fd, &value, sizeof value);
                (void) ignored;
                break;
            }
            case CP_KIND_ADMIN_LISTENER:
                admin_accept();
                break;
            case CP_KIND_ADMIN_CONNECTION: {
                admin_conn *c = (admin_conn *) handle;
                if (c->writing) {
                    admin_write(c);
                } else {
                    admin_read(c);
                }
                break;
            }
            default:
                pamc_ingress_event(handle, events[i].events);
                break;
            }
        }
        if (ingress_fd >= 0) {
            pamc_ingress_reap();
        }
        uint64_t now = mono_ms();
        if (now - last_sweep >= 50) {
            last_sweep = now;
            admin_sweep(now);
            if (ingress_fd >= 0) {
                pamc_ingress_tick(now);
            }
        }
    }
    if (ingress_fd >= 0) {
        pamc_ingress_close_all();
        ingress_fd = -1;
    }
    admin_shutdown();
    return NULL;
}

static int bind_listener(const char *text, struct sockaddr_storage *address, socklen_t *length)
{
    if (!pamc_cp_parse_address(text, address, length)) {
        errno = EINVAL;
        return -1;
    }
    int fd = socket(address->ss_family, SOCK_STREAM | SOCK_NONBLOCK | SOCK_CLOEXEC, 0);
    if (fd < 0) {
        return -1;
    }
    int one = 1;
    setsockopt(fd, SOL_SOCKET, SO_REUSEADDR, &one, sizeof one);
    /* wake on the request bytes, not on the handshake: the request is then read without an epoll round */
    setsockopt(fd, IPPROTO_TCP, TCP_DEFER_ACCEPT, &one, sizeof one);
    if (bind(fd, (struct sockaddr *) address, *length) != 0 || listen(fd, 1024) != 0) {
        int code = errno;
        close(fd);
        errno = code;
        return -1;
    }
    *length = sizeof *address;
    getsockname(fd, (struct sockaddr *) address, length);
    return fd;
}

bool pamc_control_start(const char *admin_address, const char *ingress_address, char *error, size_t size)
{
    if (admin_address == NULL && ingress_address == NULL) {
        return true;
    }
    epoll_fd = epoll_create1(EPOLL_CLOEXEC);
    wake_fd = eventfd(0, EFD_NONBLOCK | EFD_CLOEXEC);
    if (epoll_fd < 0 || wake_fd < 0) {
        snprintf(error, size, "cannot start the control plane: %s (os error %d)", strerror(errno), errno);
        return false;
    }
    struct epoll_event wake = {.events = EPOLLIN, .data.ptr = &wake_handle};
    epoll_ctl(epoll_fd, EPOLL_CTL_ADD, wake_fd, &wake);
    if (ingress_address != NULL) {
        struct sockaddr_storage address;
        socklen_t length;
        if (!pamc_cp_parse_address(ingress_address, &address, &length)) {
            snprintf(error, size, "cannot bind PAM pool ingress %s: invalid address", ingress_address);
            return false;
        }
        char text[80];
        pamc_cp_format_address((struct sockaddr *) &address, text, sizeof text);
        ingress_fd = pamc_ingress_bind((struct sockaddr *) &address, length);
        if (ingress_fd < 0) {
            snprintf(error, size, "cannot bind PAM pool ingress %s: %s (os error %d)", text, strerror(errno), errno);
            return false;
        }
        if (!pamc_ingress_start(epoll_fd, ingress_fd)) {
            snprintf(error, size, "cannot start PAM pool ingress: out of memory");
            return false;
        }
    }
    if (admin_address != NULL) {
        struct sockaddr_storage address;
        socklen_t length;
        admin_fd = bind_listener(admin_address, &address, &length);
        if (admin_fd < 0) {
            struct sockaddr_storage requested;
            socklen_t requested_length;
            char text[80] = "";
            if (pamc_cp_parse_address(admin_address, &requested, &requested_length)) {
                pamc_cp_format_address((struct sockaddr *) &requested, text, sizeof text);
            }
            snprintf(error, size, "cannot bind control plane on %s: %s (os error %d)", text, strerror(errno), errno);
            return false;
        }
        pamc_cp_format_address((struct sockaddr *) &address, admin_text, sizeof admin_text);
        struct epoll_event event = {.events = EPOLLIN, .data.ptr = &admin_handle};
        epoll_ctl(epoll_fd, EPOLL_CTL_ADD, admin_fd, &event);
    }
    if (pthread_create(&services, NULL, services_main, NULL) != 0) {
        snprintf(error, size, "cannot start control plane: %s", strerror(errno));
        return false;
    }
    services_running = true;
    if (admin_fd >= 0) {
        fprintf(stderr, "Pam control plane listening on http://%s\n", admin_text);
    }
    return true;
}

const char *pamc_control_admin_address(void)
{
    return admin_text[0] != '\0' ? admin_text : NULL;
}

void pamc_control_stop(void)
{
    if (!services_running) {
        return;
    }
    atomic_store(&stop_phase, 1);
    uint64_t one = 1;
    ssize_t ignored = write(wake_fd, &one, sizeof one);
    (void) ignored;
    pthread_join(services, NULL);
    services_running = false;
    close(wake_fd);
    close(epoll_fd);
    wake_fd = epoll_fd = -1;
    admin_text[0] = '\0';
}
