/*
 * Least-connections balancing between sibling cluster workers (Linux).
 *
 * SO_REUSEPORT spreads new connections by hash, so with keep-alive clients a
 * few workers hold noticeably more connections than others and their queues
 * set the tail latency. Siblings share the master's slot table (one slot per
 * worker incarnation) with the open connections of each. A worker that
 * accepts a connection while holding at least BALANCE_THRESHOLD more than the
 * least loaded sibling of its generation and pool passes the socket to that
 * sibling with SCM_RIGHTS: one message per moved connection, nothing per
 * request.
 *
 * Each worker receives on a datagram socket in the abstract namespace named
 * after the master, its slot and its PID. A message is only served when the
 * kernel-verified sender (SCM_CREDENTIALS) is a sibling and the descriptor is
 * a connected TCP stream socket.
 *
 * Accounting: the sender adds one to the receiver's count and to the ones in
 * flight to it (`incoming`) before the descriptor is in flight, so
 * concurrent accepts elsewhere do not pick the same sibling; every worker
 * publishes its own open count (WebSocket connections too) whenever it
 * changes, and how many more maxConnections lets it take (`room`). A sibling
 * gets a connection only while the ones in flight to it are fewer than its
 * room, and takes each off `incoming` once its room counts it, so no
 * hand-off puts it past maxConnections. A draining worker stops taking connections (siblings skip it) and
 * hands the connections it still accepts to a sibling that keeps serving.
 * PAM_BALANCE=0 disables balancing.
 */
#define _GNU_SOURCE
#include <errno.h>
#include <fcntl.h>
#include <poll.h>
#include <pthread.h>
#include <signal.h>
#include <stdatomic.h>
#include <stdio.h>
#include <stdlib.h>
#include <time.h>
#include <string.h>
#include <sys/socket.h>
#include <sys/un.h>
#include <unistd.h>

#include "pamc.h"
#include "cluster.h"
#include "loop.h"

#define BALANCE_THRESHOLD 2u

#ifdef __linux__

static pamc_worker_slot *table;
static size_t table_count, own_index;
static pid_t master;
static uint64_t own_generation;
static uint32_t own_group, threshold = BALANCE_THRESHOLD;
static int inbox = -1, outbox = -1;
static pamc_watch inbox_watch;
static bool draining;
static pamc_balance_adopt_cb adopt;

/*
 * Task workers run one task at a time and PHP holds the loop meanwhile, so a
 * connection the kernel queues on a busy task worker waited for it even with
 * a sibling idle. While busy, a relay thread takes such connections and
 * places them with an idle sibling (the accept-time hand-off of a worker
 * whose loop keeps running). One that finds no sibling after all goes back
 * to the loop through `returned`.
 */
static struct {
    pthread_t thread;
    bool running;
    int listen_fd;
    int wake[2]; /* the loop's end: [0] watched, [1] written by the relay */
    pamc_watch watch;
    pthread_mutex_t lock;
    pthread_cond_t busy;
    bool stop;
    int returned[64];
    size_t returned_count;
} relay = {.listen_fd = -1, .wake = {-1, -1}, .lock = PTHREAD_MUTEX_INITIALIZER, .busy = PTHREAD_COND_INITIALIZER};

static socklen_t inbox_address(struct sockaddr_un *address, size_t slot, uint32_t pid)
{
    memset(address, 0, sizeof *address);
    address->sun_family = AF_UNIX;
    int n = snprintf(address->sun_path + 1, sizeof address->sun_path - 1, "pam-balance-%d-%zu-%u", (int) master, slot,
                     (unsigned) pid);
    return (socklen_t) (offsetof(struct sockaddr_un, sun_path) + 1 + (size_t) n);
}

static uint32_t pool_group(void)
{
    const char *pool = getenv("PAM_WORKER_POOL");
    if (pool == NULL) {
        return 0;
    }
    uint32_t hash = 0x811c9dc5u;
    for (const unsigned char *p = (const unsigned char *) pool; *p != '\0'; p++) {
        hash = (hash ^ *p) * 0x01000193u;
    }
    return hash | 1u;
}

/* A connection handed to `slot` left the flight (adopted, refused or never
 * sent). Release: a sibling that sees it also sees the room that counts it. */
static void landed(pamc_worker_slot *slot)
{
    uint32_t count = atomic_load_explicit(&slot->incoming, memory_order_relaxed);
    while (count > 0
           && !atomic_compare_exchange_weak_explicit(&slot->incoming, &count, count - 1, memory_order_release,
                                                     memory_order_relaxed)) {
    }
}

/* A hand-off to `slot` did not happen after all: undo reserve(). */
static void release(pamc_worker_slot *slot)
{
    uint32_t count = atomic_load_explicit(&slot->connections, memory_order_relaxed);
    while (count > 0
           && !atomic_compare_exchange_weak_explicit(&slot->connections, &count, count - 1, memory_order_relaxed,
                                                     memory_order_relaxed)) {
    }
    landed(slot);
}

/* Counts a hand-off to `slot` before the descriptor is in flight: false when
 * the ones already in flight fill its room under maxConnections. */
static bool reserve(pamc_worker_slot *slot)
{
    uint32_t count = atomic_load_explicit(&slot->incoming, memory_order_acquire);
    for (;;) {
        /* read after `incoming` (acquire): the room counts every landed() seen */
        if (count >= atomic_load_explicit(&slot->room, memory_order_relaxed)) {
            return false;
        }
        if (atomic_compare_exchange_weak_explicit(&slot->incoming, &count, count + 1, memory_order_acquire,
                                                  memory_order_acquire)) {
            break;
        }
    }
    atomic_fetch_add_explicit(&slot->connections, 1, memory_order_relaxed);
    return true;
}

static bool is_sibling(uint32_t pid)
{
    for (size_t i = 0; i < table_count; i++) {
        if (i != own_index && atomic_load_explicit(&table[i].pid, memory_order_acquire) == pid
            && atomic_load_explicit(&table[i].group, memory_order_relaxed) == own_group) {
            return true;
        }
    }
    return false;
}

static bool is_tcp_stream(int fd)
{
    int value = 0;
    socklen_t length = sizeof value;
    if (getsockopt(fd, SOL_SOCKET, SO_TYPE, &value, &length) != 0 || value != SOCK_STREAM) {
        return false;
    }
    length = sizeof value;
    if (getsockopt(fd, SOL_SOCKET, SO_DOMAIN, &value, &length) != 0 || (value != AF_INET && value != AF_INET6)) {
        return false;
    }
    length = sizeof value;
    return getsockopt(fd, SOL_SOCKET, SO_ACCEPTCONN, &value, &length) == 0 && value == 0;
}

static void on_inbox(pamc_watch *watch, uint32_t events)
{
    (void) events;
    for (int received = 0; received < 64; received++) {
        char byte;
        struct iovec iov = {&byte, 1};
        union {
            char buffer[CMSG_SPACE(sizeof(int)) + CMSG_SPACE(sizeof(struct ucred))];
            struct cmsghdr align;
        } control;
        struct msghdr message = {.msg_iov = &iov, .msg_iovlen = 1, .msg_control = control.buffer,
                                 .msg_controllen = sizeof control.buffer};
        ssize_t got = recvmsg(watch->fd, &message, MSG_DONTWAIT | MSG_CMSG_CLOEXEC);
        if (got < 0) {
            return; /* EAGAIN: next readiness event */
        }
        int fd = -1;
        bool trusted = false;
        for (struct cmsghdr *c = CMSG_FIRSTHDR(&message); c != NULL; c = CMSG_NXTHDR(&message, c)) {
            if (c->cmsg_level != SOL_SOCKET) {
                continue;
            }
            if (c->cmsg_type == SCM_RIGHTS) {
                size_t count = (c->cmsg_len - CMSG_LEN(0)) / sizeof(int);
                for (size_t i = 0; i < count; i++) {
                    int received_fd;
                    memcpy(&received_fd, CMSG_DATA(c) + i * sizeof(int), sizeof received_fd);
                    if (fd < 0) {
                        fd = received_fd;
                    } else {
                        close(received_fd);
                    }
                }
            } else if (c->cmsg_type == SCM_CREDENTIALS) {
                struct ucred credentials;
                memcpy(&credentials, CMSG_DATA(c), sizeof credentials);
                trusted = credentials.uid == geteuid() && is_sibling((uint32_t) credentials.pid);
            }
        }
        if (fd < 0) {
            /* a sibling reserved room here for it, and the kernel dropped the
             * descriptor (this worker was at its RLIMIT_NOFILE: MSG_CTRUNC) */
            if (trusted) {
                release(&table[own_index]);
            }
            continue;
        }
        struct sockaddr_storage address;
        socklen_t address_length = sizeof address;
        if (!trusted || (message.msg_flags & MSG_CTRUNC) || !is_tcp_stream(fd)
            || getpeername(fd, (struct sockaddr *) &address, &address_length) != 0) {
            close(fd);
            if (trusted) {
                release(&table[own_index]); /* the sender counted it here */
            }
            continue;
        }
        adopt(fd, (struct sockaddr *) &address, (unsigned) address_length);
        landed(&table[own_index]); /* after adopt() published the room it took */
    }
}

bool pamc_balance_start(pamc_balance_adopt_cb callback)
{
    const char *setting = getenv("PAM_BALANCE");
    if (setting != NULL && strcmp(setting, "0") == 0) {
        return false;
    }
    table = pamc_cluster_slot_table(&table_count, &own_index, &master);
    const char *generation = getenv("PAM_WORKER_GENERATION");
    if (table == NULL || generation == NULL) {
        table = NULL;
        return false;
    }
    own_generation = strtoull(generation, NULL, 10);
    own_group = pool_group();
    if (getenv("PAM_TASK_WORKER") != NULL) {
        threshold = 1; /* one task at a time: a second goes to any idle sibling */
    }
    pamc_worker_slot *own = &table[own_index];
    uint32_t pid = (uint32_t) getpid();
    inbox = socket(AF_UNIX, SOCK_DGRAM | SOCK_NONBLOCK | SOCK_CLOEXEC, 0);
    outbox = socket(AF_UNIX, SOCK_DGRAM | SOCK_NONBLOCK | SOCK_CLOEXEC, 0);
    int one = 1;
    struct sockaddr_un address;
    socklen_t length = inbox_address(&address, own_index, pid);
    if (inbox < 0 || outbox < 0 || setsockopt(inbox, SOL_SOCKET, SO_PASSCRED, &one, sizeof one) != 0
        || bind(inbox, (struct sockaddr *) &address, length) != 0) {
        fprintf(stderr, "pam: connection balancing disabled: %s\n", strerror(errno));
        if (inbox >= 0) {
            close(inbox);
        }
        if (outbox >= 0) {
            close(outbox);
        }
        inbox = outbox = -1;
        table = NULL;
        return false;
    }
    adopt = callback;
    atomic_store_explicit(&own->connections, 0, memory_order_relaxed);
    atomic_store_explicit(&own->room, 0, memory_order_relaxed); /* until the server publishes it */
    atomic_store_explicit(&own->incoming, 0, memory_order_relaxed);
    atomic_store_explicit(&own->generation, own_generation, memory_order_relaxed);
    atomic_store_explicit(&own->group, own_group, memory_order_relaxed);
    atomic_store_explicit(&own->pid, pid, memory_order_release);
    atomic_store_explicit(&own->accepting, 1, memory_order_release);
    pamc_watch_init(&inbox_watch, inbox, on_inbox, NULL);
    pamc_watch_set(&inbox_watch, PAMC_READ);
    return true;
}

void pamc_balance_publish(size_t open, size_t room)
{
    if (table != NULL) {
        atomic_store_explicit(&table[own_index].room, room > UINT32_MAX ? UINT32_MAX : (uint32_t) room,
                              memory_order_relaxed);
        atomic_store_explicit(&table[own_index].connections, (uint32_t) open, memory_order_relaxed);
        if (relay.running && open > 0) {
            pthread_mutex_lock(&relay.lock);
            pthread_cond_signal(&relay.busy);
            pthread_mutex_unlock(&relay.lock);
        }
    }
}

bool pamc_balance_place(int fd)
{
    if (table == NULL) {
        return false;
    }
    uint32_t own = atomic_load_explicit(&table[own_index].connections, memory_order_relaxed);
    size_t best = SIZE_MAX;
    uint32_t best_load = UINT32_MAX, best_pid = 0;
    for (size_t i = 0; i < table_count; i++) {
        pamc_worker_slot *slot = &table[i];
        if (i == own_index || atomic_load_explicit(&slot->accepting, memory_order_acquire) == 0
            || atomic_load_explicit(&slot->group, memory_order_relaxed) != own_group
            || atomic_load_explicit(&slot->generation, memory_order_relaxed) != own_generation) {
            continue;
        }
        uint32_t pid = atomic_load_explicit(&slot->pid, memory_order_acquire);
        uint32_t load = atomic_load_explicit(&slot->connections, memory_order_relaxed);
        if (pid != 0 && load < best_load
            && atomic_load_explicit(&slot->incoming, memory_order_relaxed)
                   < atomic_load_explicit(&slot->room, memory_order_relaxed)) {
            best = i;
            best_load = load;
            best_pid = pid;
        }
    }
    if (best == SIZE_MAX || (!draining && own < best_load + threshold)) {
        return false;
    }
    pamc_worker_slot *sibling = &table[best];
    if (!reserve(sibling)) {
        return false; /* it reached maxConnections meanwhile: served here */
    }
    struct sockaddr_un address;
    socklen_t length = inbox_address(&address, best, best_pid);
    char byte = 0;
    struct iovec iov = {&byte, 1};
    union {
        char buffer[CMSG_SPACE(sizeof(int))];
        struct cmsghdr align;
    } control;
    memset(&control, 0, sizeof control);
    struct msghdr message = {.msg_name = &address, .msg_namelen = length, .msg_iov = &iov, .msg_iovlen = 1,
                             .msg_control = control.buffer, .msg_controllen = sizeof control.buffer};
    struct cmsghdr *c = CMSG_FIRSTHDR(&message);
    c->cmsg_level = SOL_SOCKET;
    c->cmsg_type = SCM_RIGHTS;
    c->cmsg_len = CMSG_LEN(sizeof(int));
    memcpy(CMSG_DATA(c), &fd, sizeof fd);
    if (sendmsg(outbox, &message, MSG_DONTWAIT | MSG_NOSIGNAL) < 0) {
        int error = errno;
        release(sibling);
        if (error == ECONNREFUSED || error == ENOENT) {
            /* the sibling is gone: stop picking it */
            uint32_t expected = 1;
            if (atomic_load_explicit(&sibling->pid, memory_order_acquire) == best_pid) {
                atomic_compare_exchange_strong(&sibling->accepting, &expected, 0);
            }
        }
        return false; /* served here */
    }
    close(fd);
    return true;
}

size_t pamc_balance_incoming(void)
{
    return table != NULL ? atomic_load_explicit(&table[own_index].incoming, memory_order_relaxed) : 0;
}

static bool idle_sibling(void)
{
    for (size_t i = 0; i < table_count; i++) {
        pamc_worker_slot *slot = &table[i];
        if (i != own_index && atomic_load_explicit(&slot->accepting, memory_order_acquire) != 0
            && atomic_load_explicit(&slot->group, memory_order_relaxed) == own_group
            && atomic_load_explicit(&slot->generation, memory_order_relaxed) == own_generation
            && atomic_load_explicit(&slot->pid, memory_order_acquire) != 0
            && atomic_load_explicit(&slot->connections, memory_order_relaxed) == 0) {
            return true;
        }
    }
    return false;
}

static void *relay_main(void *data)
{
    (void) data;
    sigset_t all;
    sigfillset(&all);
    pthread_sigmask(SIG_BLOCK, &all, NULL); /* signals belong to the loop's thread */
    pthread_mutex_lock(&relay.lock);
    while (!relay.stop) {
        if (atomic_load_explicit(&table[own_index].connections, memory_order_relaxed) == 0) {
            pthread_cond_wait(&relay.busy, &relay.lock);
            continue;
        }
        pthread_mutex_unlock(&relay.lock);
        struct pollfd ready = {.fd = relay.listen_fd, .events = POLLIN};
        bool queued = poll(&ready, 1, 20) > 0 && (ready.revents & POLLIN);
        if (queued && !draining && idle_sibling()) {
            int fd = accept4(relay.listen_fd, NULL, NULL, SOCK_NONBLOCK | SOCK_CLOEXEC);
            if (fd >= 0 && !pamc_balance_place(fd)) {
                /* the sibling got busy meanwhile: the loop serves it */
                pthread_mutex_lock(&relay.lock);
                bool kept = relay.returned_count < sizeof relay.returned / sizeof relay.returned[0];
                if (kept) {
                    relay.returned[relay.returned_count++] = fd;
                }
                pthread_mutex_unlock(&relay.lock);
                char byte = 0;
                if (!kept) {
                    close(fd);
                } else if (write(relay.wake[1], &byte, 1) < 0) {
                    /* the pipe is full: the loop is already woken */
                }
            }
        } else if (queued) {
            /* every sibling is busy too: the first one free takes it */
            struct timespec pause = {0, 2000000};
            nanosleep(&pause, NULL);
        }
        pthread_mutex_lock(&relay.lock);
    }
    pthread_mutex_unlock(&relay.lock);
    return NULL;
}

static void on_relay_returned(pamc_watch *watch, uint32_t events)
{
    (void) events;
    char drain[64];
    while (read(watch->fd, drain, sizeof drain) > 0) {
    }
    for (;;) {
        pthread_mutex_lock(&relay.lock);
        int fd = relay.returned_count > 0 ? relay.returned[--relay.returned_count] : -1;
        pthread_mutex_unlock(&relay.lock);
        if (fd < 0) {
            return;
        }
        struct sockaddr_storage address;
        socklen_t address_length = sizeof address;
        if (getpeername(fd, (struct sockaddr *) &address, &address_length) != 0) {
            close(fd);
            continue;
        }
        adopt(fd, (struct sockaddr *) &address, (unsigned) address_length);
    }
}

/* A process forked while running a task (pcntl_fork, a spawn) has no relay. */
static void relay_after_fork(void)
{
    relay.running = false;
    pthread_mutex_init(&relay.lock, NULL);
    pthread_cond_init(&relay.busy, NULL);
}

void pamc_balance_relay(int listen_fd)
{
    if (table == NULL || relay.running || getenv("PAM_TASK_WORKER") == NULL) {
        return;
    }
    if (pipe2(relay.wake, O_NONBLOCK | O_CLOEXEC) != 0) {
        return;
    }
    relay.listen_fd = listen_fd;
    relay.stop = false;
    pthread_attr_t attributes;
    pthread_attr_init(&attributes);
    pthread_attr_setstacksize(&attributes, 64 * 1024);
    bool started = pthread_create(&relay.thread, &attributes, relay_main, NULL) == 0;
    pthread_attr_destroy(&attributes);
    if (!started) {
        close(relay.wake[0]);
        close(relay.wake[1]);
        relay.wake[0] = relay.wake[1] = -1;
        return;
    }
    relay.running = true;
    pthread_atfork(NULL, NULL, relay_after_fork);
    pamc_watch_init(&relay.watch, relay.wake[0], on_relay_returned, NULL);
    pamc_watch_set(&relay.watch, PAMC_READ);
}

static void relay_stop(void)
{
    if (!relay.running) {
        return;
    }
    pthread_mutex_lock(&relay.lock);
    relay.stop = true;
    pthread_cond_signal(&relay.busy);
    pthread_mutex_unlock(&relay.lock);
    pthread_join(relay.thread, NULL);
    relay.running = false;
    pamc_watch_stop(&relay.watch);
    on_relay_returned(&relay.watch, 0); /* serve what it handed back; nothing more comes */
    close(relay.wake[0]);
    close(relay.wake[1]);
    relay.wake[0] = relay.wake[1] = -1;
}

void pamc_balance_withdraw(void)
{
    if (table != NULL) {
        draining = true;
        atomic_store_explicit(&table[own_index].accepting, 0, memory_order_release);
    }
}

/* Siblings stop handing connections to this worker; any thread may call it
 * (the request watchdog, while the loop is stuck in PHP). */
void pamc_balance_stop_taking(void)
{
    if (table != NULL) {
        atomic_store_explicit(&table[own_index].accepting, 0, memory_order_release);
    }
}

void pamc_balance_stop(void)
{
    if (table == NULL) {
        return;
    }
    pamc_balance_withdraw();
    relay_stop();
    pamc_watch_stop(&inbox_watch);
    close(inbox);
    close(outbox);
    inbox = outbox = -1;
    /* The slot keeps this worker's PID until the master reuses it for a new
     * worker: a connection handed off just before the exit may still wait in
     * a busy sibling's inbox, and the sibling only serves it while the sender
     * is a sibling of the table (it closed it, a reset, when the PID was
     * cleared here). `accepting` is 0, so no sibling picks this one. */
    table = NULL;
}

#else

bool pamc_balance_start(pamc_balance_adopt_cb callback)
{
    (void) callback;
    return false; /* Darwin workers share one listener */
}
void pamc_balance_publish(size_t open, size_t room) { (void) open; (void) room; }
size_t pamc_balance_incoming(void) { return 0; }
bool pamc_balance_place(int fd)
{
    (void) fd;
    return false;
}
void pamc_balance_relay(int listen_fd) { (void) listen_fd; }
void pamc_balance_withdraw(void) {}
void pamc_balance_stop_taking(void) {}
void pamc_balance_stop(void) {}

#endif
