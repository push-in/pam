/*
 * Async native operations that PHP Fibers suspend on (port of
 * execute_php_native_operation in src/server.rs).
 *
 * - DNS, file read and file write run on a small bounded helper pool and
 *   complete on the loop thread through pamc_loop_post();
 * - processes run in ops_process.c (posix_spawn, pipes on the loop);
 * - signal waits run in ops_signal.c.
 *
 * Every pending operation sits in the request's ops slot behind an ops_head
 * whose `request` is cleared on cancellation, so a late completion (after the
 * operation timer, a client abort or the request deadline) is dropped.
 */
#define _GNU_SOURCE
#include <arpa/inet.h>
#include <errno.h>
#include <fcntl.h>
#include <netdb.h>
#include <pthread.h>
#include <signal.h>
#include <stdarg.h>
#include <stdatomic.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/socket.h>
#include <sys/stat.h>
#include <time.h>
#include <unistd.h>

#include "jsondom.h"
#include "ops_internal.h"

#define DEFAULT_OUTPUT_LIMIT (8u << 20)
#define FILE_LIMIT (256u << 20)
#define POOL_THREADS 4
#define POOL_MAX_OUTSTANDING 256 /* queued + running (cancelled ones included) */
#define MAX_DNS_ADDRESSES 256

/* ---- buffers ---- */

void sbuf_reserve(sbuf *b, size_t extra)
{
    if (b->failed || b->capacity - b->length > extra) {
        return;
    }
    if (extra > SIZE_MAX / 2 - b->length) {
        b->failed = true;
        return;
    }
    size_t next = b->capacity == 0 ? 256 : b->capacity;
    while (next - b->length <= extra) {
        next *= 2;
    }
    char *grown = realloc(b->data, next);
    if (grown == NULL) {
        b->failed = true;
        return;
    }
    b->data = grown;
    b->capacity = next;
}

void sbuf_put(sbuf *b, const void *bytes, size_t length)
{
    sbuf_reserve(b, length);
    if (!b->failed) {
        memcpy(b->data + b->length, bytes, length);
        b->length += length;
    }
}

void sbuf_puts(sbuf *b, const char *text)
{
    sbuf_put(b, text, strlen(text));
}

void sbuf_printf(sbuf *b, const char *format, ...)
{
    va_list args;
    va_start(args, format);
    char small[256];
    int needed = vsnprintf(small, sizeof small, format, args);
    va_end(args);
    if (needed < 0) {
        b->failed = true;
        return;
    }
    if ((size_t) needed < sizeof small) {
        sbuf_put(b, small, (size_t) needed);
        return;
    }
    sbuf_reserve(b, (size_t) needed + 1);
    if (b->failed) {
        return;
    }
    va_start(args, format);
    vsnprintf(b->data + b->length, (size_t) needed + 1, format, args);
    va_end(args);
    b->length += (size_t) needed;
}

void sbuf_json_string(sbuf *b, const char *text, size_t length)
{
    static const char hex[] = "0123456789abcdef";
    sbuf_reserve(b, length + 2);
    sbuf_put(b, "\"", 1);
    size_t run = 0;
    for (size_t i = 0; i < length; i++) {
        unsigned char c = (unsigned char) text[i];
        if (c >= 0x20 && c != '"' && c != '\\') {
            continue;
        }
        sbuf_put(b, text + run, i - run);
        run = i + 1;
        switch (c) {
        case '"': sbuf_put(b, "\\\"", 2); break;
        case '\\': sbuf_put(b, "\\\\", 2); break;
        case '\n': sbuf_put(b, "\\n", 2); break;
        case '\r': sbuf_put(b, "\\r", 2); break;
        case '\t': sbuf_put(b, "\\t", 2); break;
        default: {
            char escape[6] = {'\\', 'u', '0', '0', hex[c >> 4], hex[c & 15]};
            sbuf_put(b, escape, sizeof escape);
        }
        }
    }
    sbuf_put(b, text + run, length - run);
    sbuf_put(b, "\"", 1);
}

void sbuf_base64(sbuf *b, const unsigned char *in, size_t length)
{
    static const char alphabet[] = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/";
    if (length > (SIZE_MAX / 4) * 3 - 3) {
        b->failed = true;
        return;
    }
    size_t encoded = (length + 2) / 3 * 4;
    sbuf_reserve(b, encoded);
    if (b->failed) {
        return;
    }
    char *out = b->data + b->length;
    size_t i = 0;
    for (; i + 3 <= length; i += 3) {
        uint32_t v = (uint32_t) in[i] << 16 | (uint32_t) in[i + 1] << 8 | in[i + 2];
        *out++ = alphabet[v >> 18];
        *out++ = alphabet[(v >> 12) & 63];
        *out++ = alphabet[(v >> 6) & 63];
        *out++ = alphabet[v & 63];
    }
    if (i < length) {
        uint32_t v = (uint32_t) in[i] << 16 | (i + 1 < length ? (uint32_t) in[i + 1] << 8 : 0);
        *out++ = alphabet[v >> 18];
        *out++ = alphabet[(v >> 12) & 63];
        *out++ = i + 1 < length ? alphabet[(v >> 6) & 63] : '=';
        *out++ = '=';
    }
    b->length += encoded;
}

char *sbuf_finish(sbuf *b)
{
    sbuf_put(b, "", 1);
    if (b->failed) {
        free(b->data);
        b->data = NULL;
        return NULL;
    }
    char *data = b->data;
    b->data = NULL;
    return data;
}

static signed char decode_value(unsigned char c)
{
    if (c >= 'A' && c <= 'Z') return (signed char) (c - 'A');
    if (c >= 'a' && c <= 'z') return (signed char) (c - 'a' + 26);
    if (c >= '0' && c <= '9') return (signed char) (c - '0' + 52);
    if (c == '+') return 62;
    if (c == '/') return 63;
    return -1;
}

bool ops_base64_decode(const char *in, size_t length, unsigned char *out, size_t *out_length)
{
    /* standard alphabet with canonical padding, like Rust's BASE64 STANDARD */
    if (length % 4 != 0) {
        return false;
    }
    size_t used = 0;
    for (size_t i = 0; i < length; i += 4) {
        bool last = i + 4 == length;
        signed char v[4];
        int pad = 0;
        for (int k = 0; k < 4; k++) {
            unsigned char c = (unsigned char) in[i + k];
            if (c == '=' && last && k >= 2) {
                pad++;
                v[k] = 0;
                continue;
            }
            if (pad > 0 || (v[k] = decode_value(c)) < 0) {
                return false;
            }
        }
        uint32_t value = (uint32_t) v[0] << 18 | (uint32_t) v[1] << 12 | (uint32_t) v[2] << 6 | (uint32_t) v[3];
        if ((pad == 1 && (value & 0xff) != 0) || (pad == 2 && (value & 0xffff) != 0)) {
            return false; /* non-canonical trailing bits */
        }
        out[used++] = (unsigned char) (value >> 16);
        if (pad < 2) out[used++] = (unsigned char) (value >> 8);
        if (pad < 1) out[used++] = (unsigned char) value;
    }
    *out_length = used;
    return true;
}

void ops_os_error(char *out, size_t size, int error)
{
    const char *text = strerrordesc_np(error);
    snprintf(out, size, "%s (os error %d)", text != NULL ? text : "Unknown error", error);
}

char *ops_error_json(const char *format, ...)
{
    char small[512];
    va_list args;
    va_start(args, format);
    int needed = vsnprintf(small, sizeof small, format, args);
    va_end(args);
    if (needed < 0) {
        return NULL;
    }
    char *message = small;
    if ((size_t) needed >= sizeof small) {
        message = malloc((size_t) needed + 1);
        if (message == NULL) {
            return NULL;
        }
        va_start(args, format);
        vsnprintf(message, (size_t) needed + 1, format, args);
        va_end(args);
    }
    sbuf b = {0};
    sbuf_puts(&b, "{\"error\":");
    sbuf_json_string(&b, message, (size_t) needed);
    sbuf_puts(&b, "}");
    if (message != small) {
        free(message);
    }
    return sbuf_finish(&b);
}

static const char out_of_memory_json[] = "{\"error\":\"native operation ran out of memory\"}";

void ops_deliver(pamc_request *request, char *json)
{
    *pamc_request_ops_slot(request) = NULL;
    pamc_request_resume_json(request, json != NULL ? json : out_of_memory_json);
    free(json);
}

const char *ops_json_string(const struct jnode *object, const char *key, size_t *length)
{
    const jnode *node = jobj_get(object, key);
    if (node == NULL || node->type != J_STRING) {
        return NULL;
    }
    *length = node->length;
    return node->string;
}

/* ---- immediate answers ---- */

typedef struct answer {
    ops_head head;
    char *json;
} answer;

static void cancel_answer(ops_head *head)
{
    (void) head; /* freed by its deferred call */
}

static void run_answer(void *data)
{
    answer *a = data;
    pamc_request *request = a->head.request;
    char *json = a->json;
    free(a);
    if (request != NULL) {
        ops_deliver(request, json);
    } else {
        free(json);
    }
}

void ops_answer_later(pamc_request *request, char *json)
{
    answer *a = malloc(sizeof *a);
    if (a == NULL) {
        free(json);
        return; /* the operation timer answers */
    }
    a->head = (ops_head) {.request = request, .cancel = cancel_answer};
    a->json = json;
    *pamc_request_ops_slot(request) = &a->head;
    if (!pamc_defer(run_answer, a)) {
        *pamc_request_ops_slot(request) = NULL;
        free(json);
        free(a);
    }
}

/* ---- helper pool (DNS and files) ---- */

typedef struct job job;
struct job {
    ops_head head;
    atomic_bool cancelled;
    job *next;
    int kind;
    char *text;        /* host or path */
    char *data;        /* base64 contents (writes) */
    size_t data_length;
    size_t limit;
    bool atomic_write;
    char *result;      /* JSON built by the helper thread */
};

static pthread_mutex_t pool_lock = PTHREAD_MUTEX_INITIALIZER;
static pthread_cond_t pool_ready = PTHREAD_COND_INITIALIZER;
static job *queue_head, *queue_tail;
static int pool_threads, pool_idle;
static size_t pool_outstanding; /* loop thread only */
static atomic_uint_fast64_t atomic_file_sequence;

static char *run_dns(const job *j);
static char *run_file_read(const job *j);
static char *run_file_write(const job *j);

static void job_free(job *j)
{
    free(j->text);
    free(j->data);
    free(j->result);
    free(j);
}

static void job_done(void *data)
{
    job *j = data;
    pool_outstanding--;
    pamc_request *request = j->head.request;
    if (request != NULL) {
        char *result = j->result;
        j->result = NULL;
        job_free(j);
        ops_deliver(request, result);
        return;
    }
    job_free(j);
}

static void *pool_main(void *unused)
{
    (void) unused;
    for (;;) {
        pthread_mutex_lock(&pool_lock);
        pool_idle++;
        while (queue_head == NULL) {
            pthread_cond_wait(&pool_ready, &pool_lock);
        }
        pool_idle--;
        job *j = queue_head;
        queue_head = j->next;
        if (queue_head == NULL) {
            queue_tail = NULL;
        }
        pthread_mutex_unlock(&pool_lock);

        if (!atomic_load_explicit(&j->cancelled, memory_order_acquire)) {
            switch (j->kind) {
            case OPS_DNS: j->result = run_dns(j); break;
            case OPS_FILE_READ: j->result = run_file_read(j); break;
            default: j->result = run_file_write(j); break;
            }
        }
        /* the loop owns the job again from here on */
        for (int attempt = 0; !pamc_loop_post(job_done, j); attempt++) {
            if (attempt == 1000) {
                break; /* out of memory for good: the operation timer answers, the job leaks */
            }
            struct timespec pause = {0, 1000000};
            nanosleep(&pause, NULL);
        }
    }
    return NULL;
}

/* Starts another helper when every running one is busy. Lock held. */
static bool pool_grow(void)
{
    if (pool_idle > 0 || pool_threads >= POOL_THREADS) {
        return pool_threads > 0;
    }
    pthread_attr_t attr;
    if (pthread_attr_init(&attr) != 0) {
        return pool_threads > 0;
    }
    pthread_attr_setdetachstate(&attr, PTHREAD_CREATE_DETACHED);
    pthread_attr_setstacksize(&attr, 256 * 1024);
    /* helpers never take process signals: those belong to the loop thread */
    sigset_t all, previous;
    sigfillset(&all);
    pthread_sigmask(SIG_SETMASK, &all, &previous);
    pthread_t thread;
    if (pthread_create(&thread, &attr, pool_main, NULL) == 0) {
        pool_threads++;
    }
    pthread_sigmask(SIG_SETMASK, &previous, NULL);
    pthread_attr_destroy(&attr);
    return pool_threads > 0;
}

static void cancel_job(ops_head *head)
{
    job *j = (job *) head;
    atomic_store_explicit(&j->cancelled, true, memory_order_release); /* freed by job_done */
}

static void pool_submit(pamc_request *request, job *j)
{
    if (pool_outstanding >= POOL_MAX_OUTSTANDING) {
        job_free(j);
        ops_answer_later(request, ops_error_json("native operation queue is full"));
        return;
    }
    j->head = (ops_head) {.request = request, .cancel = cancel_job};
    atomic_init(&j->cancelled, false);
    pthread_mutex_lock(&pool_lock);
    if (!pool_grow()) {
        pthread_mutex_unlock(&pool_lock);
        job_free(j);
        ops_answer_later(request, ops_error_json("cannot start the native operation helper thread"));
        return;
    }
    j->next = NULL;
    if (queue_tail != NULL) {
        queue_tail->next = j;
    } else {
        queue_head = j;
    }
    queue_tail = j;
    pthread_cond_signal(&pool_ready);
    pthread_mutex_unlock(&pool_lock);
    pool_outstanding++;
    *pamc_request_ops_slot(request) = &j->head;
}

/* ---- DNS ---- */

static int compare_strings(const void *a, const void *b)
{
    return strcmp(*(char *const *) a, *(char *const *) b);
}

static char *run_dns(const job *j)
{
    struct addrinfo hints = {.ai_socktype = SOCK_STREAM};
    struct addrinfo *list = NULL;
    int status = getaddrinfo(j->text, NULL, &hints, &list);
    if (status != 0) {
        if (status == EAI_SYSTEM) {
            char reason[160];
            ops_os_error(reason, sizeof reason, errno);
            return ops_error_json("DNS resolution failed: %s", reason);
        }
        return ops_error_json("DNS resolution failed: failed to lookup address information: %s", gai_strerror(status));
    }
    char text[MAX_DNS_ADDRESSES][INET6_ADDRSTRLEN];
    char *sorted[MAX_DNS_ADDRESSES];
    size_t count = 0;
    for (struct addrinfo *a = list; a != NULL && count < MAX_DNS_ADDRESSES; a = a->ai_next) {
        const void *address;
        if (a->ai_family == AF_INET) {
            address = &((const struct sockaddr_in *) a->ai_addr)->sin_addr;
        } else if (a->ai_family == AF_INET6) {
            address = &((const struct sockaddr_in6 *) a->ai_addr)->sin6_addr;
        } else {
            continue;
        }
        if (inet_ntop(a->ai_family, address, text[count], sizeof text[count]) != NULL) {
            sorted[count] = text[count];
            count++;
        }
    }
    freeaddrinfo(list);
    qsort(sorted, count, sizeof *sorted, compare_strings);
    sbuf b = {0};
    sbuf_puts(&b, "{\"addresses\":[");
    for (size_t i = 0, written = 0; i < count; i++) {
        if (i > 0 && strcmp(sorted[i], sorted[i - 1]) == 0) {
            continue;
        }
        if (written++ > 0) {
            sbuf_put(&b, ",", 1);
        }
        sbuf_json_string(&b, sorted[i], strlen(sorted[i]));
    }
    sbuf_puts(&b, "]}");
    return sbuf_finish(&b);
}

/* ---- file read ---- */

static char *run_file_read(const job *j)
{
    const char *path = j->text;
    char reason[160];
    /* O_NONBLOCK: a FIFO without a writer must not pin a helper thread forever */
    int fd = open(path, O_RDONLY | O_CLOEXEC | O_NONBLOCK);
    if (fd < 0) {
        int code = errno;
        ops_os_error(reason, sizeof reason, code);
        /* keep the stat-first wording for a path that does not resolve */
        if (code == ENOENT || code == ENOTDIR || code == ELOOP || code == ENAMETOOLONG) {
            return ops_error_json("cannot inspect %s: %s", path, reason);
        }
        return ops_error_json("cannot read %s: %s", path, reason);
    }
    /* size of the opened file: no stat/open race */
    struct stat info;
    if (fstat(fd, &info) != 0) {
        ops_os_error(reason, sizeof reason, errno);
        close(fd);
        return ops_error_json("cannot inspect %s: %s", path, reason);
    }
    if ((uint64_t) info.st_size > j->limit) {
        close(fd);
        return ops_error_json("file %s exceeds the configured byte limit", path);
    }
    /* read at most limit + 1 bytes: a file that grows (or /dev/zero) is refused, never buffered */
    size_t capacity = (size_t) info.st_size + 1 < j->limit + 1 ? (size_t) info.st_size + 1 : j->limit + 1;
    if (capacity < 4096 && j->limit + 1 >= 4096) {
        capacity = 4096;
    }
    unsigned char *contents = malloc(capacity);
    if (contents == NULL) {
        close(fd);
        return NULL;
    }
    size_t length = 0;
    int error = 0;
    for (;;) {
        if (length == capacity) {
            if (capacity >= j->limit + 1) {
                break;
            }
            size_t next = capacity * 2 < j->limit + 1 ? capacity * 2 : j->limit + 1;
            unsigned char *grown = realloc(contents, next);
            if (grown == NULL) {
                free(contents);
                close(fd);
                return NULL;
            }
            contents = grown;
            capacity = next;
        }
        ssize_t got = read(fd, contents + length, capacity - length);
        if (got < 0) {
            if (errno == EINTR) {
                continue;
            }
            error = errno;
            break;
        }
        if (got == 0) {
            break;
        }
        length += (size_t) got;
    }
    close(fd);
    if (error != 0) {
        free(contents);
        ops_os_error(reason, sizeof reason, error);
        return ops_error_json("cannot read %s: %s", path, reason);
    }
    if (length > j->limit) {
        free(contents);
        return ops_error_json("file %s exceeds the configured byte limit", path);
    }
    sbuf b = {0};
    sbuf_reserve(&b, (length + 2) / 3 * 4 + 16);
    sbuf_puts(&b, "{\"data\":\"");
    sbuf_base64(&b, contents, length);
    sbuf_puts(&b, "\"}");
    free(contents);
    return sbuf_finish(&b);
}

/* ---- file write ---- */

static int write_all(int fd, const unsigned char *bytes, size_t length)
{
    while (length > 0) {
        ssize_t wrote = write(fd, bytes, length > (1u << 30) ? (1u << 30) : length);
        if (wrote < 0) {
            if (errno == EINTR) {
                continue;
            }
            return errno;
        }
        bytes += wrote;
        length -= (size_t) wrote;
    }
    return 0;
}

/* Wall clock of this worker's first atomic write (part of the temporary name). */
static uint64_t process_epoch_millis(void)
{
    static uint64_t epoch;
    uint64_t value = __atomic_load_n(&epoch, __ATOMIC_ACQUIRE);
    if (value != 0) {
        return value;
    }
    struct timespec now;
    clock_gettime(CLOCK_REALTIME, &now);
    value = (uint64_t) now.tv_sec * 1000 + (uint64_t) now.tv_nsec / 1000000;
    uint64_t expected = 0;
    if (!__atomic_compare_exchange_n(&epoch, &expected, value, false, __ATOMIC_ACQ_REL, __ATOMIC_ACQUIRE)) {
        value = expected;
    }
    return value;
}

static char *write_atomic(const char *path, const unsigned char *contents, size_t length)
{
    /* split into parent directory and file name, like Rust's Path::parent / file_name */
    size_t end = strlen(path);
    while (end > 1 && path[end - 1] == '/') {
        end--;
    }
    size_t name_start = end;
    while (name_start > 0 && path[name_start - 1] != '/') {
        name_start--;
    }
    size_t name_length = end - name_start;
    if (name_length == 0 || (name_length == 1 && path[name_start] == '.')
        || (name_length == 2 && path[name_start] == '.' && path[name_start + 1] == '.')) {
        return ops_error_json("atomic file destination has an invalid name");
    }
    sbuf temp = {0};
    if (name_start > 0) {
        sbuf_put(&temp, path, name_start); /* keeps the trailing '/' */
    }
    sbuf_put(&temp, ".", 1);
    sbuf_put(&temp, path + name_start, name_length);
    sbuf_printf(&temp, ".pam-%d-%llu-%llu", (int) getpid(), (unsigned long long) process_epoch_millis(),
                (unsigned long long) atomic_fetch_add(&atomic_file_sequence, 1));
    char *temporary = sbuf_finish(&temp);
    if (temporary == NULL) {
        return NULL;
    }
    char reason[160];
    char *result = NULL;
    /* rename() swaps the inode, so a replaced file would get the new one's 0666 & ~umask: a 0600
     * secret would turn 0644. Keep its permission bits, like file_put_contents() on the same
     * inode, and set them before the first write so the new contents are never more readable.
     * Setuid, setgid and sticky are dropped, as a write by a non-root process clears them; the
     * owner is the writer. The group bits only mean the same thing for the same group: the new
     * inode gets the writer's group (or a setgid directory's), so it takes the old group when
     * the writer belongs to it, and loses the group bits otherwise (a deploy:secrets 0640 file
     * rewritten by deploy must not turn readable by deploy's primary group). */
    struct stat existing;
    bool replaces_file = stat(path, &existing) == 0 && S_ISREG(existing.st_mode);
    int fd = open(temporary, O_WRONLY | O_CREAT | O_EXCL | O_CLOEXEC, replaces_file ? 0600 : 0666);
    if (fd < 0) {
        ops_os_error(reason, sizeof reason, errno);
        result = ops_error_json("cannot create %s: %s", temporary, reason);
        free(temporary);
        return result;
    }
    if (replaces_file) {
        mode_t mode = existing.st_mode & 0777;
        struct stat created;
        bool same_group = fstat(fd, &created) == 0 && created.st_gid == existing.st_gid;
        if (!same_group && fchown(fd, (uid_t) -1, existing.st_gid) != 0) {
            mode &= 0707;
        }
        if (fchmod(fd, mode) != 0) {
            ops_os_error(reason, sizeof reason, errno);
            result = ops_error_json("cannot set the mode of %s: %s", temporary, reason);
            close(fd);
            unlink(temporary);
            free(temporary);
            return result;
        }
    }
    int error = write_all(fd, contents, length);
    if (error == 0 && fsync(fd) != 0) {
        error = errno;
    }
    if (close(fd) != 0 && error == 0 && errno != EINTR) {
        error = errno;
    }
    if (error != 0) {
        ops_os_error(reason, sizeof reason, error);
        result = ops_error_json("cannot persist %s: %s", temporary, reason);
    } else if (rename(temporary, path) != 0) {
        ops_os_error(reason, sizeof reason, errno);
        result = ops_error_json("cannot replace %s: %s", path, reason);
    }
    if (result != NULL) {
        unlink(temporary);
    }
    free(temporary);
    return result;
}

static char *run_file_write(const job *j)
{
    unsigned char *contents = malloc(j->data_length / 4 * 3 + 1);
    if (contents == NULL) {
        return NULL;
    }
    size_t length = 0;
    if (!ops_base64_decode(j->data, j->data_length, contents, &length)) {
        free(contents);
        return ops_error_json("native file write data is invalid: Invalid input");
    }
    if (length > FILE_LIMIT) {
        free(contents);
        return ops_error_json("native file write exceeds the 256 MiB limit");
    }
    char *error;
    if (j->atomic_write) {
        error = write_atomic(j->text, contents, length);
    } else {
        error = NULL;
        /* O_NONBLOCK: a FIFO without a reader fails (ENXIO) instead of pinning a helper thread */
        int fd = open(j->text, O_WRONLY | O_CREAT | O_TRUNC | O_CLOEXEC | O_NONBLOCK, 0666);
        int code = fd < 0 ? errno : write_all(fd, contents, length);
        if (fd >= 0 && close(fd) != 0 && code == 0 && errno != EINTR) {
            code = errno;
        }
        if (code != 0) {
            char reason[160];
            ops_os_error(reason, sizeof reason, code);
            error = ops_error_json("cannot write %s: %s", j->text, reason);
            if (error == NULL) {
                free(contents);
                return NULL;
            }
        }
    }
    free(contents);
    if (error != NULL) {
        return error;
    }
    sbuf b = {0};
    sbuf_printf(&b, "{\"bytesWritten\":%zu}", length);
    return sbuf_finish(&b);
}

/* ---- dispatch ---- */

static char *copy_text(const char *text, size_t length)
{
    char *copy = malloc(length + 1);
    if (copy != NULL) {
        memcpy(copy, text, length);
        copy[length] = '\0';
    }
    return copy;
}

static size_t output_limit(const jnode *operation, size_t maximum)
{
    const jnode *node = jobj_get(operation, "maxOutputBytes");
    if (node == NULL || node->type != J_NUMBER) {
        /* PHP's File::read sends its limit as maxBytes */
        node = jobj_get(operation, "maxBytes");
    }
    int64_t value = node != NULL && node->type == J_NUMBER ? node->integer : DEFAULT_OUTPUT_LIMIT;
    if (value < 1) {
        return 1;
    }
    return (uint64_t) value > maximum ? maximum : (size_t) value;
}

static void start_pool_operation(pamc_request *request, int kind, const jnode *operation)
{
    size_t length = 0;
    const char *text = ops_json_string(operation, kind == OPS_DNS ? "host" : "path", &length);
    if (text == NULL) {
        ops_answer_later(request, ops_error_json(kind == OPS_DNS ? "native DNS operation requires a host"
                                                 : kind == OPS_FILE_READ ? "native file read requires a path"
                                                                         : "native file write requires a path"));
        return;
    }
    if (kind == OPS_DNS && (length == 0 || length > 253 || memchr(text, '\0', length) != NULL)) {
        ops_answer_later(request, ops_error_json("native DNS host is invalid"));
        return;
    }
    if (kind != OPS_DNS && memchr(text, '\0', length) != NULL) {
        ops_answer_later(request, ops_error_json("cannot %s %s: file name contained an unexpected NUL byte",
                                                 kind == OPS_FILE_READ ? "inspect" : "write", text));
        return;
    }
    job *j = calloc(1, sizeof *j);
    if (j == NULL || (j->text = copy_text(text, length)) == NULL) {
        free(j);
        return; /* the operation timer answers */
    }
    j->kind = kind;
    if (kind == OPS_FILE_READ) {
        j->limit = output_limit(operation, FILE_LIMIT);
    } else if (kind == OPS_FILE_WRITE) {
        size_t data_length = 0;
        const char *data = ops_json_string(operation, "data", &data_length);
        if (data == NULL) {
            job_free(j);
            ops_answer_later(request, ops_error_json("native file write requires data"));
            return;
        }
        if ((j->data = copy_text(data, data_length)) == NULL) {
            job_free(j);
            return;
        }
        j->data_length = data_length;
        const jnode *atomic_flag = jobj_get(operation, "atomic");
        j->atomic_write = atomic_flag != NULL && atomic_flag->type == J_TRUE;
    }
    pool_submit(request, j);
}

void pamc_ops_start(pamc_request *request, int kind, const struct jnode *operation, uint64_t timeout_ms)
{
    switch (kind) {
    case OPS_DNS:
    case OPS_FILE_READ:
    case OPS_FILE_WRITE:
        start_pool_operation(request, kind, operation);
        break;
    case OPS_PROCESS:
        ops_process_start(request, operation, timeout_ms);
        break;
    case OPS_SIGNAL:
        ops_signal_start(request, operation);
        break;
    default:
        ops_answer_later(request, ops_error_json("invalid generic native operation kind"));
        break;
    }
}

void pamc_ops_cancel(pamc_request *request)
{
    void **slot = pamc_request_ops_slot(request);
    ops_head *head = *slot;
    if (head != NULL) {
        *slot = NULL;
        head->request = NULL;
        head->cancel(head);
    }
}
