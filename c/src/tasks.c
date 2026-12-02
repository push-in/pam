/*
 * Task client of `pam start --task-workers N` (port of src/task_workers.rs).
 *
 * HTTP workers send serialized tasks to the cluster's task pool (a private
 * loopback address shared by the task workers with SO_REUSEPORT, every request
 * carrying the cluster token). These are the strong definitions of the
 * task_* entries of pam_shared_ops (native/pam_shared.h); the shared tables
 * module registers the ops table and keeps weak "no task workers" defaults.
 *
 * Requests run concurrently on one helper thread that is started on first
 * use, so a worker that never dispatches a task pays nothing:
 *  - resolve: runs every payload and waits up to wait_ms; a task still
 *    running then is reported as pending and finishes in the background;
 *  - dispatch: returns once every request is connected; delivery continues
 *    in the background (counted for flush);
 *  - flush: waits for dispatched tasks to be delivered.
 * Bounds: at most TASK_MAX_JOBS requests in flight, results up to 256 MiB.
 */
#define _GNU_SOURCE
#include <arpa/inet.h>
#include <errno.h>
#include <fcntl.h>
#include <netinet/in.h>
#include <netinet/tcp.h>
#include <poll.h>
#include <pthread.h>
#include <stdarg.h>
#include <stdbool.h>
#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <strings.h>
#include <sys/eventfd.h>
#include <sys/socket.h>
#include <time.h>
#include <unistd.h>

#include "../../native/pam_shared.h"

#define TASK_MAX_JOBS 1024u
#define TASK_MAX_RESULT_BYTES (256u * 1024u * 1024u)
#define TASK_MAX_HEAD_BYTES (64u * 1024u)
#define TASK_CONNECT_RETRY_MS 1000u
#define TASK_DISPATCH_CONNECT_MS 5000u

int pamc_tasks_available(void);
int pamc_tasks_resolve(const pam_shared_bytes *payloads, size_t count, uint64_t wait_ms, pam_shared_bytes *results,
                       char **error);
int pamc_tasks_dispatch(const pam_shared_bytes *payloads, size_t count, char **error);
size_t pamc_tasks_flush(uint64_t timeout_ms);

typedef enum { OUTCOME_PENDING = 0, OUTCOME_FINISHED, OUTCOME_FAILED } outcome_kind;

typedef struct outcome {
    outcome_kind kind;
    unsigned char *data; /* finished: the body (malloc'd, never NULL) */
    size_t length;
    char *error;         /* failed: message (malloc'd) */
} outcome;

/* One resolve() or dispatch() call; freed by whoever drops the last reference. */
typedef struct batch {
    size_t count;
    size_t remaining;  /* resolve: outcomes not yet known */
    size_t reached;    /* dispatch: connected or failed to connect */
    char *reach_error; /* dispatch: first connection failure */
    unsigned refs;     /* the caller (until it returns) + unfinished jobs */
    bool abandoned;
    bool dispatch;
    outcome outcomes[];
} batch;

typedef enum { JOB_START, JOB_RETRY, JOB_CONNECTING, JOB_SENDING, JOB_RECEIVING } job_state;

typedef struct job {
    struct job *next;
    batch *owner;
    size_t index;
    job_state state;
    int fd;
    char *request;
    size_t request_length;
    size_t sent;
    unsigned char *response;
    size_t response_length;
    size_t response_capacity;
    uint64_t connect_deadline;
    uint64_t pause_ms;
    uint64_t retry_at;
    bool connected;
} job;

static pthread_mutex_t lock = PTHREAD_MUTEX_INITIALIZER;
static pthread_cond_t changed = PTHREAD_COND_INITIALIZER;
static job *submitted; /* handed to the helper, under `lock` */
static size_t live_jobs;  /* submitted + running, under `lock` */
static size_t in_flight;  /* dispatched and not delivered, under `lock` */
static bool helper_started;
static int wake_fd = -1;

static struct {
    bool resolved;
    bool available;
    struct sockaddr_storage address;
    socklen_t address_length;
    char token[257];
} endpoint;

static uint64_t monotonic_ms(void)
{
    struct timespec now;
    clock_gettime(CLOCK_MONOTONIC, &now);
    return (uint64_t) now.tv_sec * 1000u + (uint64_t) now.tv_nsec / 1000000u;
}

static char *message(const char *format, ...) __attribute__((format(printf, 1, 2)));
static char *message(const char *format, ...)
{
    char buffer[512];
    va_list arguments;
    va_start(arguments, format);
    vsnprintf(buffer, sizeof buffer, format, arguments);
    va_end(arguments);
    return strdup(buffer);
}

static void report(char **error, char *text)
{
    if (error != NULL) {
        *error = text;
    } else {
        free(text);
    }
}

/* The task pool of this worker's cluster; task workers never send tasks to
 * themselves (no self-deadlock). */
static bool resolve_endpoint(void)
{
    pthread_mutex_lock(&lock);
    if (!endpoint.resolved) {
        endpoint.resolved = true;
        const char *address = getenv("PAM_TASK_ADDRESS");
        const char *token = getenv("PAM_TASK_TOKEN");
        if (getenv("PAM_TASK_WORKER") == NULL && address != NULL && token != NULL && strlen(token) >= 32
            && strlen(token) < sizeof endpoint.token) {
            const char *colon = strrchr(address, ':');
            char host[64];
            if (colon != NULL && (size_t) (colon - address) < sizeof host) {
                size_t length = (size_t) (colon - address);
                memcpy(host, address, length);
                host[length] = '\0';
                char *end;
                unsigned long port = strtoul(colon + 1, &end, 10);
                if (*end == '\0' && port > 0 && port <= 65535) {
                    struct sockaddr_in *v4 = (struct sockaddr_in *) &endpoint.address;
                    struct sockaddr_in6 *v6 = (struct sockaddr_in6 *) &endpoint.address;
                    if (inet_pton(AF_INET, host, &v4->sin_addr) == 1) {
                        v4->sin_family = AF_INET;
                        v4->sin_port = htons((uint16_t) port);
                        endpoint.address_length = sizeof *v4;
                        endpoint.available = true;
                    } else if (length > 2 && host[0] == '[' && host[length - 1] == ']') {
                        host[length - 1] = '\0';
                        if (inet_pton(AF_INET6, host + 1, &v6->sin6_addr) == 1) {
                            v6->sin6_family = AF_INET6;
                            v6->sin6_port = htons((uint16_t) port);
                            endpoint.address_length = sizeof *v6;
                            endpoint.available = true;
                        }
                    }
                    snprintf(endpoint.token, sizeof endpoint.token, "%s", token);
                }
            }
        }
    }
    bool available = endpoint.available;
    pthread_mutex_unlock(&lock);
    return available;
}

/* ---- helper thread ------------------------------------------------------------- */

static void batch_release(batch *b)
{
    if (--b->refs > 0) {
        return;
    }
    for (size_t i = 0; i < b->count; i++) {
        free(b->outcomes[i].data);
        free(b->outcomes[i].error);
    }
    free(b->reach_error);
    free(b);
}

static void job_free(job *j)
{
    if (j->fd >= 0) {
        close(j->fd);
    }
    free(j->request);
    free(j->response);
    free(j);
}

/* Under `lock`: a dispatched request reached (or failed to reach) the pool. */
static void job_reached(job *j, const char *failure)
{
    batch *b = j->owner;
    if (!b->dispatch || j->connected) {
        return;
    }
    j->connected = true;
    b->reached++;
    if (failure != NULL && b->reach_error == NULL) {
        b->reach_error = strdup(failure);
    }
    pthread_cond_broadcast(&changed);
}

/* Records the outcome and frees the job. `data` (malloc'd) or `failure`. */
static void job_finish(job *j, unsigned char *data, size_t length, char *failure)
{
    pthread_mutex_lock(&lock);
    batch *b = j->owner;
    if (b->dispatch) {
        job_reached(j, failure);
        if (failure != NULL && strncmp(failure, "cannot reach", 12) != 0) {
            fprintf(stderr, "pam: dispatched task failed: %s\n", failure);
        }
        free(data);
        free(failure);
        in_flight--;
    } else if (b->abandoned) {
        free(data); /* nobody waits for this result any more */
        free(failure);
    } else {
        outcome *o = &b->outcomes[j->index];
        o->kind = failure == NULL ? OUTCOME_FINISHED : OUTCOME_FAILED;
        o->data = data;
        o->length = length;
        o->error = failure;
        b->remaining--;
    }
    live_jobs--;
    batch_release(b);
    pthread_cond_broadcast(&changed);
    pthread_mutex_unlock(&lock);
    j->owner = NULL;
    job_free(j);
}

static void job_fail(job *j, char *failure)
{
    job_finish(j, NULL, 0, failure);
}

/* Returns false when the job finished (it was freed). */
static bool job_connect(job *j, uint64_t now)
{
    j->fd = socket(endpoint.address.ss_family, SOCK_STREAM | SOCK_NONBLOCK | SOCK_CLOEXEC, 0);
    if (j->fd < 0) {
        job_fail(j, message("cannot reach the task workers: %s (os error %d)", strerror(errno), errno));
        return false;
    }
    int one = 1;
    setsockopt(j->fd, IPPROTO_TCP, TCP_NODELAY, &one, sizeof one);
    if (connect(j->fd, (struct sockaddr *) &endpoint.address, endpoint.address_length) == 0 || errno == EINPROGRESS) {
        j->state = JOB_CONNECTING;
        return true;
    }
    int error = errno;
    if ((error == ECONNREFUSED || error == ECONNRESET) && now + j->pause_ms < j->connect_deadline) {
        close(j->fd);
        j->fd = -1;
        j->state = JOB_RETRY;
        j->retry_at = now + j->pause_ms;
        j->pause_ms = j->pause_ms * 2 > 200 ? 200 : j->pause_ms * 2;
        return true;
    }
    job_fail(j, message("cannot reach the task workers: %s (os error %d)", strerror(error), error));
    return false;
}

static const unsigned char *find_bytes(const unsigned char *data, size_t length, const char *needle)
{
    size_t n = strlen(needle);
    for (size_t i = 0; i + n <= length; i++) {
        if (memcmp(data + i, needle, n) == 0) {
            return data + i;
        }
    }
    return NULL;
}

/* Parses the response once it may be complete. Returns 1 done (data or
 * failure set), 0 need more bytes, and handles EOF when `eof`. */
static int parse_response(job *j, bool eof, unsigned char **data, size_t *length, char **failure)
{
    const unsigned char *head_end = find_bytes(j->response, j->response_length, "\r\n\r\n");
    if (head_end == NULL) {
        if (j->response_length > TASK_MAX_HEAD_BYTES) {
            *failure = message("task request failed: response head too large");
            return 1;
        }
        if (eof) {
            *failure = message("task request failed: connection closed before message completed");
            return 1;
        }
        return 0;
    }
    size_t head_length = (size_t) (head_end - j->response) + 4;
    if (j->response_length < 12 || memcmp(j->response, "HTTP/1.", 7) != 0) {
        *failure = message("task worker handshake failed: invalid HTTP response");
        return 1;
    }
    int status = atoi((const char *) j->response + 9);
    bool chunked = false;
    long long content_length = -1;
    const char *line = memchr(j->response, '\n', head_length);
    while (line != NULL && (const unsigned char *) line + 1 < j->response + head_length - 2) {
        line++;
        const char *end = memchr(line, '\n', (size_t) ((const char *) j->response + head_length - line));
        if (end == NULL) {
            break;
        }
        if (strncasecmp(line, "content-length:", 15) == 0) {
            content_length = strtoll(line + 15, NULL, 10);
        } else if (strncasecmp(line, "transfer-encoding:", 18) == 0) {
            for (const char *p = line + 18; p + 7 <= end; p++) {
                if (strncasecmp(p, "chunked", 7) == 0) {
                    chunked = true;
                }
            }
        }
        line = end;
    }
    unsigned char *body = j->response + head_length;
    size_t available = j->response_length - head_length;
    size_t body_length;
    if (chunked) {
        /* decode in place once the terminal chunk arrived */
        size_t in = 0, out = 0;
        for (;;) {
            const unsigned char *crlf = find_bytes(body + in, available - in, "\r\n");
            if (crlf == NULL) {
                goto incomplete;
            }
            unsigned long long size = strtoull((const char *) body + in, NULL, 16);
            size_t data_start = (size_t) (crlf - body) + 2;
            if (size == 0) {
                break;
            }
            if (size > TASK_MAX_RESULT_BYTES || data_start + size + 2 > available) {
                if (size > TASK_MAX_RESULT_BYTES) {
                    *failure = message("cannot read the task result: length limit exceeded");
                    return 1;
                }
                goto incomplete;
            }
            memmove(body + out, body + data_start, size);
            out += size;
            in = data_start + size + 2;
        }
        body_length = out;
    } else if (content_length >= 0) {
        if ((size_t) content_length > available) {
            goto incomplete;
        }
        body_length = (size_t) content_length;
    } else {
        if (!eof) {
            return 0;
        }
        body_length = available;
    }
    if (status < 200 || status > 299) {
        const unsigned char *reason_end = find_bytes(j->response, head_length, "\r\n");
        int reason_length = reason_end != NULL && reason_end - j->response > 9 ? (int) (reason_end - j->response - 9) : 3;
        *failure = message("task worker answered %.*s", reason_length, (const char *) j->response + 9);
        return 1;
    }
    *data = malloc(body_length > 0 ? body_length : 1);
    if (*data == NULL) {
        *failure = message("cannot read the task result: out of memory");
        return 1;
    }
    memcpy(*data, body, body_length);
    *length = body_length;
    return 1;

incomplete:
    if (eof) {
        *failure = message("cannot read the task result: connection closed before message completed");
        return 1;
    }
    return 0;
}

/* Returns false when the job finished (it was freed). */
static bool job_progress(job *j, short revents)
{
    if (j->state == JOB_CONNECTING) {
        int error = 0;
        socklen_t length = sizeof error;
        getsockopt(j->fd, SOL_SOCKET, SO_ERROR, &error, &length);
        if (error == EINPROGRESS || (error == 0 && (revents & POLLOUT) == 0 && (revents & (POLLERR | POLLHUP)) == 0)) {
            return true;
        }
        if (error != 0) {
            uint64_t now = monotonic_ms();
            if ((error == ECONNREFUSED || error == ECONNRESET) && now + j->pause_ms < j->connect_deadline) {
                close(j->fd);
                j->fd = -1;
                j->state = JOB_RETRY;
                j->retry_at = now + j->pause_ms;
                j->pause_ms = j->pause_ms * 2 > 200 ? 200 : j->pause_ms * 2;
                return true;
            }
            job_fail(j, message("cannot reach the task workers: %s (os error %d)", strerror(error), error));
            return false;
        }
        pthread_mutex_lock(&lock);
        job_reached(j, NULL);
        pthread_mutex_unlock(&lock);
        j->state = JOB_SENDING;
    }
    if (j->state == JOB_SENDING) {
        while (j->sent < j->request_length) {
            ssize_t sent = send(j->fd, j->request + j->sent, j->request_length - j->sent, MSG_NOSIGNAL);
            if (sent < 0) {
                if (errno == EAGAIN || errno == EINTR) {
                    return true;
                }
                job_fail(j, message("task request failed: %s", strerror(errno)));
                return false;
            }
            j->sent += (size_t) sent;
        }
        free(j->request);
        j->request = NULL;
        j->state = JOB_RECEIVING;
        return true;
    }
    if (j->state != JOB_RECEIVING) {
        return true;
    }
    for (;;) {
        if (j->response_capacity - j->response_length < 16 * 1024) {
            size_t capacity = j->response_capacity == 0 ? 16 * 1024 : j->response_capacity * 2;
            if (capacity > TASK_MAX_RESULT_BYTES + TASK_MAX_HEAD_BYTES + 64 * 1024) {
                job_fail(j, message("cannot read the task result: length limit exceeded"));
                return false;
            }
            unsigned char *grown = realloc(j->response, capacity);
            if (grown == NULL) {
                job_fail(j, message("cannot read the task result: out of memory"));
                return false;
            }
            j->response = grown;
            j->response_capacity = capacity;
        }
        ssize_t got = recv(j->fd, j->response + j->response_length, j->response_capacity - j->response_length, 0);
        if (got < 0 && (errno == EAGAIN || errno == EINTR)) {
            break;
        }
        bool eof = got <= 0;
        if (got > 0) {
            j->response_length += (size_t) got;
        }
        unsigned char *data = NULL;
        size_t length = 0;
        char *failure = NULL;
        if (got < 0) {
            failure = message("task request failed: %s", strerror(errno));
        } else if (parse_response(j, eof, &data, &length, &failure) == 0) {
            if (eof) {
                break;
            }
            continue;
        }
        job_finish(j, data, length, failure);
        return false;
    }
    return true;
}

static void *helper_main(void *unused)
{
    (void) unused;
    job *running = NULL;
    size_t capacity = 0;
    struct pollfd *descriptors = NULL;
    job **owners = NULL;
    for (;;) {
        pthread_mutex_lock(&lock);
        while (submitted != NULL) {
            job *j = submitted;
            submitted = j->next;
            j->next = running;
            running = j;
        }
        size_t live = live_jobs;
        pthread_mutex_unlock(&lock);
        if (live + 1 > capacity) {
            size_t grown = live + 1 > TASK_MAX_JOBS + 1 ? live + 1 : TASK_MAX_JOBS + 1;
            struct pollfd *d = realloc(descriptors, grown * sizeof *d);
            job **o = realloc(owners, grown * sizeof *o);
            if (d != NULL) {
                descriptors = d;
            }
            if (o != NULL) {
                owners = o;
            }
            if (d == NULL || o == NULL) {
                struct timespec pause = {0, 10 * 1000 * 1000};
                nanosleep(&pause, NULL);
                continue;
            }
            capacity = grown;
        }
        uint64_t now = monotonic_ms();
        int timeout = -1;
        size_t count = 0;
        descriptors[count++] = (struct pollfd){.fd = wake_fd, .events = POLLIN};
        for (job **link = &running; *link != NULL;) {
            job *j = *link;
            if (j->state == JOB_START || (j->state == JOB_RETRY && now >= j->retry_at)) {
                *link = j->next;
                j->next = NULL;
                if (job_connect(j, now)) { /* false: finished and freed */
                    j->next = *link;
                    *link = j;
                    continue; /* revisit: it now waits for the connection */
                }
                continue;
            }
            if (j->state == JOB_RETRY) {
                int wait = (int) (j->retry_at - now);
                timeout = timeout < 0 || wait < timeout ? wait : timeout;
            } else if (count < capacity) {
                descriptors[count] = (struct pollfd){
                    .fd = j->fd, .events = j->state == JOB_RECEIVING ? POLLIN : POLLOUT};
                owners[count++] = j;
            }
            link = &j->next;
        }
        if (poll(descriptors, (nfds_t) count, timeout) < 0 && errno != EINTR) {
            continue;
        }
        if (descriptors[0].revents != 0) {
            uint64_t value;
            if (read(wake_fd, &value, sizeof value) < 0) {
                /* nothing to drain */
            }
        }
        for (size_t i = 1; i < count; i++) {
            if (descriptors[i].revents == 0) {
                continue;
            }
            job *j = owners[i];
            /* unlink first: job_progress may free it */
            for (job **link = &running; *link != NULL; link = &(*link)->next) {
                if (*link == j) {
                    *link = j->next;
                    break;
                }
            }
            j->next = NULL;
            if (job_progress(j, descriptors[i].revents)) { /* false: finished and freed */
                j->next = running;
                running = j;
            }
        }
    }
    return NULL;
}

/* Under `lock`. */
static bool ensure_helper(char **error)
{
    if (helper_started) {
        return true;
    }
    wake_fd = eventfd(0, EFD_CLOEXEC | EFD_NONBLOCK);
    if (wake_fd < 0) {
        report(error, message("cannot start the task client: %s", strerror(errno)));
        return false;
    }
    pthread_attr_t attributes;
    pthread_attr_init(&attributes);
    pthread_attr_setdetachstate(&attributes, PTHREAD_CREATE_DETACHED);
    pthread_attr_setstacksize(&attributes, 256 * 1024);
    pthread_t thread;
    int failed = pthread_create(&thread, &attributes, helper_main, NULL);
    pthread_attr_destroy(&attributes);
    if (failed != 0) {
        close(wake_fd);
        wake_fd = -1;
        report(error, message("cannot start the task client: %s", strerror(failed)));
        return false;
    }
    helper_started = true;
    return true;
}

static job *job_create(batch *b, size_t index, const char *kind, const pam_shared_bytes *payload, uint64_t now)
{
    job *j = calloc(1, sizeof *j);
    if (j == NULL) {
        return NULL;
    }
    char head[512];
    int head_length = snprintf(head, sizeof head,
                               "POST / HTTP/1.1\r\nhost: pam-task-workers\r\nx-pam-task: %s\r\nx-pam-task-token: %s\r\n"
                               "content-type: application/octet-stream\r\ncontent-length: %zu\r\nconnection: close\r\n\r\n",
                               kind, endpoint.token, payload->length);
    j->request = malloc((size_t) head_length + payload->length);
    if (j->request == NULL) {
        free(j);
        return NULL;
    }
    memcpy(j->request, head, (size_t) head_length);
    if (payload->length > 0) {
        memcpy(j->request + head_length, payload->data, payload->length);
    }
    j->request_length = (size_t) head_length + payload->length;
    j->owner = b;
    j->index = index;
    j->fd = -1;
    j->state = JOB_START;
    j->pause_ms = 5;
    j->connect_deadline = now + TASK_CONNECT_RETRY_MS;
    return j;
}

/* Builds the batch and hands its jobs to the helper. NULL on error. */
static batch *submit(const pam_shared_bytes *payloads, size_t count, bool dispatch, char **error)
{
    if (!resolve_endpoint()) {
        report(error, strdup("this PAM cluster has no task workers (--task-workers)"));
        return NULL;
    }
    batch *b = calloc(1, sizeof *b + count * sizeof(outcome));
    if (b == NULL) {
        report(error, strdup("cannot run the tasks: out of memory"));
        return NULL;
    }
    b->count = count;
    b->remaining = count;
    b->dispatch = dispatch;
    b->refs = 1;
    job *list = NULL;
    uint64_t now = monotonic_ms();
    for (size_t i = 0; i < count; i++) {
        job *j = job_create(b, i, dispatch ? "dispatch" : "run", &payloads[i], now);
        if (j == NULL) {
            while (list != NULL) {
                job *next = list->next;
                job_free(list);
                list = next;
            }
            free(b);
            report(error, strdup("cannot run the tasks: out of memory"));
            return NULL;
        }
        j->next = list;
        list = j;
    }
    pthread_mutex_lock(&lock);
    if (live_jobs + count > TASK_MAX_JOBS || !ensure_helper(error)) {
        pthread_mutex_unlock(&lock);
        if (live_jobs + count > TASK_MAX_JOBS) {
            report(error, message("too many tasks in flight (at most %u)", TASK_MAX_JOBS));
        }
        while (list != NULL) {
            job *next = list->next;
            job_free(list);
            list = next;
        }
        free(b);
        return NULL;
    }
    while (list != NULL) {
        job *next = list->next;
        list->next = submitted;
        submitted = list;
        list = next;
    }
    live_jobs += count;
    b->refs += (unsigned) count;
    if (dispatch) {
        in_flight += count;
    }
    pthread_mutex_unlock(&lock);
    uint64_t one = 1;
    if (write(wake_fd, &one, sizeof one) < 0) {
        /* the counter is saturated: the helper is awake anyway */
    }
    return b;
}

static void wait_until(uint64_t deadline)
{
    struct timespec at;
    clock_gettime(CLOCK_MONOTONIC, &at);
    uint64_t now = monotonic_ms();
    uint64_t wait = deadline > now ? deadline - now : 0;
    at.tv_sec += (time_t) (wait / 1000);
    at.tv_nsec += (long) (wait % 1000) * 1000000L;
    if (at.tv_nsec >= 1000000000L) {
        at.tv_sec++;
        at.tv_nsec -= 1000000000L;
    }
    pthread_cond_timedwait(&changed, &lock, &at);
}

static pthread_once_t clock_once = PTHREAD_ONCE_INIT;

static void use_monotonic_clock(void)
{
    pthread_condattr_t attributes;
    pthread_condattr_init(&attributes);
    pthread_condattr_setclock(&attributes, CLOCK_MONOTONIC);
    pthread_cond_init(&changed, &attributes);
    pthread_condattr_destroy(&attributes);
}

int pamc_tasks_available(void)
{
    return resolve_endpoint() ? 1 : 0;
}

int pamc_tasks_resolve(const pam_shared_bytes *payloads, size_t count, uint64_t wait_ms, pam_shared_bytes *results,
                       char **error)
{
    pthread_once(&clock_once, use_monotonic_clock);
    batch *b = submit(payloads, count, false, error);
    if (b == NULL) {
        return -1;
    }
    uint64_t deadline = monotonic_ms() + wait_ms;
    pthread_mutex_lock(&lock);
    while (b->remaining > 0 && monotonic_ms() < deadline) {
        wait_until(deadline);
    }
    char *failure = NULL;
    for (size_t i = 0; i < count; i++) {
        outcome *o = &b->outcomes[i];
        if (o->kind == OUTCOME_FAILED && failure == NULL) {
            failure = o->error;
            o->error = NULL;
        }
    }
    for (size_t i = 0; i < count; i++) {
        outcome *o = &b->outcomes[i];
        results[i].data = NULL;
        results[i].length = 0;
        if (failure == NULL && o->kind == OUTCOME_FINISHED) {
            results[i].data = o->data; /* ownership moves to the caller */
            results[i].length = o->length;
            o->data = NULL;
        }
    }
    b->abandoned = true;
    batch_release(b);
    pthread_mutex_unlock(&lock);
    if (failure != NULL) {
        report(error, failure);
        return -1;
    }
    return 0;
}

int pamc_tasks_dispatch(const pam_shared_bytes *payloads, size_t count, char **error)
{
    pthread_once(&clock_once, use_monotonic_clock);
    batch *b = submit(payloads, count, true, error);
    if (b == NULL) {
        return -1;
    }
    uint64_t deadline = monotonic_ms() + TASK_DISPATCH_CONNECT_MS;
    pthread_mutex_lock(&lock);
    while (b->reached < count && monotonic_ms() < deadline) {
        wait_until(deadline);
    }
    int status = 0;
    if (b->reach_error != NULL) {
        report(error, b->reach_error);
        b->reach_error = NULL;
        status = -1;
    } else if (b->reached < count) {
        report(error, strdup("timed out reaching the task workers"));
        status = -1;
    }
    b->abandoned = true;
    batch_release(b);
    pthread_mutex_unlock(&lock);
    return status;
}

size_t pamc_tasks_flush(uint64_t timeout_ms)
{
    pthread_once(&clock_once, use_monotonic_clock);
    uint64_t deadline = monotonic_ms() + timeout_ms;
    pthread_mutex_lock(&lock);
    while (in_flight > 0 && monotonic_ms() < deadline) {
        wait_until(deadline);
    }
    size_t left = in_flight;
    pthread_mutex_unlock(&lock);
    return left;
}
