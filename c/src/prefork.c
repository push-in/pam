/*
 * Prefork zygote and cluster workers of `pam start` (see cluster.h).
 *
 * The zygote starts the Zend engine (and its OPcache/JIT shared memory) once
 * per generation and forks the workers the master asks for. In the post-boot
 * mode it also boots the application (Composer, the PAM runtime and the
 * script up to the point where it registered its HTTP server) and forks from
 * that warm state; process-bound state is made safe around the fork
 * (sockets disconnected in the zygote, files reopened and `Pam\Fork` hooks in
 * each worker). A zygote that cannot fork its booted state safely tells the
 * master, which starts a pre-boot (engine) zygote instead, as the Rust
 * `run_zygote` did with its re-exec.
 */
#define _GNU_SOURCE
#include <arpa/inet.h>
#include <dirent.h>
#include <errno.h>
#include <fcntl.h>
#include <netinet/in.h>
#include <poll.h>
#include <signal.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/prctl.h>
#include <sys/signalfd.h>
#include <sys/socket.h>
#include <sys/stat.h>
#include <sys/un.h>
#include <sys/wait.h>
#include <time.h>
#include <unistd.h>

#include "cluster.h"
#include "control.h"
#include "hooks.h"
#include "log_line.h"
#include "request.h"

#define WORKER_OOM_SCORE_BONUS 300
#define ZYGOTE_MAX_LIVE (2u * (PAMC_CLUSTER_MAX_WORKERS + PAMC_CLUSTER_MAX_TASK_WORKERS) + 16u)
#define TASK_MIN_BODY_BYTES (64u * 1024u * 1024u)

/* ---- worker state (this process is a cluster worker) ------------------ */

static pamc_worker_slot *worker_slot;
static int master_channel = -1;
static uint64_t max_requests; /* 0 = unlimited */
static bool max_requests_known;
static uint64_t served_requests;
static bool recycle_requested;
/* maxRequests of the application (pam_handle_requests()), staggered: PHP
 * starts its request again in this process (restart_in_place()) */
static uint64_t app_max_requests;
static uint64_t app_served_requests;
/* the server configuration the worker serves, which a restart must give again */
static char *serving_config_json;
static size_t serving_config_length;
static const char *serving_script;

/* ---- zygote state ------------------------------------------------------- */

static const pamc_boot_plan *boot_plan;
static char *boot_config_json; /* post-boot: the server configuration */
static size_t boot_config_length;

uint64_t pamc_cluster_stagger_requests(uint64_t limit, uint64_t id, uint64_t workers)
{
    if (workers <= 1) {
        return limit;
    }
    uint64_t spread = limit / 4;
    uint64_t position = (id - 1) % workers;
    uint64_t product;
    if (__builtin_mul_overflow(spread, position, &product)) {
        product = UINT64_MAX;
    }
    uint64_t offset = product / (workers - 1);
    uint64_t lowered = limit > offset ? limit - offset : 0;
    return lowered > 0 ? lowered : 1;
}

uint64_t pamc_cluster_monotonic_ms(void)
{
    struct timespec now;
    clock_gettime(CLOCK_MONOTONIC, &now);
    return (uint64_t) now.tv_sec * 1000u + (uint64_t) now.tv_nsec / 1000000u;
}

uint64_t pamc_cluster_epoch_ms(void)
{
    struct timespec now;
    clock_gettime(CLOCK_REALTIME, &now);
    return (uint64_t) now.tv_sec * 1000u + (uint64_t) now.tv_nsec / 1000000u;
}

bool pamc_cluster_color(void)
{
    if (isatty(STDERR_FILENO) != 1 || getenv("NO_COLOR") != NULL) {
        return false;
    }
    const char *term = getenv("TERM");
    const char *mode = getenv("PAM_COLOR");
    return !(term != NULL && strcmp(term, "dumb") == 0) && !(mode != NULL && strcmp(mode, "never") == 0);
}

void pamc_cluster_describe_status(int status, char *out, size_t size)
{
    if (WIFEXITED(status)) {
        snprintf(out, size, "exit status: %d", WEXITSTATUS(status));
    } else if (WIFSIGNALED(status)) {
        const char *name = sigabbrev_np(WTERMSIG(status));
        if (name != NULL) {
            snprintf(out, size, "signal: %d (SIG%s)%s", WTERMSIG(status), name, WCOREDUMP(status) ? " (core dumped)" : "");
        } else {
            snprintf(out, size, "signal: %d%s", WTERMSIG(status), WCOREDUMP(status) ? " (core dumped)" : "");
        }
    } else {
        snprintf(out, size, "unix_wait_status(%d)", status);
    }
}

int pamc_cluster_send(int socket, const void *message, size_t length, int fd)
{
    struct iovec part = {.iov_base = (void *) message, .iov_len = length};
    union {
        char buffer[CMSG_SPACE(sizeof(int))];
        struct cmsghdr align;
    } control;
    struct msghdr header = {.msg_iov = &part, .msg_iovlen = 1};
    if (fd >= 0) {
        memset(&control, 0, sizeof control);
        header.msg_control = control.buffer;
        header.msg_controllen = sizeof control.buffer;
        struct cmsghdr *cmsg = CMSG_FIRSTHDR(&header);
        cmsg->cmsg_level = SOL_SOCKET;
        cmsg->cmsg_type = SCM_RIGHTS;
        cmsg->cmsg_len = CMSG_LEN(sizeof(int));
        memcpy(CMSG_DATA(cmsg), &fd, sizeof fd);
    }
    for (;;) {
        ssize_t sent = sendmsg(socket, &header, MSG_NOSIGNAL);
        if (sent == (ssize_t) length) {
            return 0;
        }
        if (sent < 0 && errno == EINTR) {
            continue;
        }
        if (sent >= 0) {
            errno = EMSGSIZE;
        }
        return -1;
    }
}

ssize_t pamc_cluster_receive(int socket, void *message, size_t length, int *fd, int flags)
{
    struct iovec part = {.iov_base = message, .iov_len = length};
    union {
        char buffer[CMSG_SPACE(sizeof(int) * 4)];
        struct cmsghdr align;
    } control;
    struct msghdr header = {
        .msg_iov = &part, .msg_iovlen = 1, .msg_control = control.buffer, .msg_controllen = sizeof control.buffer};
    *fd = -1;
    ssize_t got;
    do {
        got = recvmsg(socket, &header, flags | MSG_CMSG_CLOEXEC);
    } while (got < 0 && errno == EINTR);
    if (got < 0) {
        return -1;
    }
    for (struct cmsghdr *cmsg = CMSG_FIRSTHDR(&header); cmsg != NULL; cmsg = CMSG_NXTHDR(&header, cmsg)) {
        if (cmsg->cmsg_level != SOL_SOCKET || cmsg->cmsg_type != SCM_RIGHTS) {
            continue;
        }
        size_t count = (cmsg->cmsg_len - CMSG_LEN(0)) / sizeof(int);
        for (size_t i = 0; i < count; i++) {
            int received;
            memcpy(&received, CMSG_DATA(cmsg) + i * sizeof(int), sizeof received);
            if (*fd < 0) {
                *fd = received;
            } else {
                close(received); /* one descriptor per message */
            }
        }
    }
    if ((header.msg_flags & MSG_TRUNC) != 0) {
        if (*fd >= 0) {
            close(*fd);
            *fd = -1;
        }
        errno = EMSGSIZE;
        return -1;
    }
    return got;
}

static bool is_kept(int fd, const int *keep, int count)
{
    for (int i = 0; i < count; i++) {
        if (keep[i] == fd) {
            return true;
        }
    }
    return false;
}

/* Descriptors above 2, sorted; returns how many fit in `out`. */
static size_t open_descriptors(int *out, size_t capacity)
{
    DIR *directory = opendir("/proc/self/fd");
    if (directory == NULL) {
        return 0;
    }
    size_t count = 0;
    int own = dirfd(directory);
    struct dirent *entry;
    while ((entry = readdir(directory)) != NULL && count < capacity) {
        char *end;
        long fd = strtol(entry->d_name, &end, 10);
        if (*end != '\0' || end == entry->d_name || fd <= 2 || fd == own) {
            continue;
        }
#ifdef __APPLE__
        if (pamc_compat_internal_fd((int) fd)) {
            continue;
        }
#endif
        out[count++] = (int) fd;
    }
    closedir(directory);
    /* insertion sort: a few dozen entries */
    for (size_t i = 1; i < count; i++) {
        int value = out[i];
        size_t j = i;
        for (; j > 0 && out[j - 1] > value; j--) {
            out[j] = out[j - 1];
        }
        out[j] = value;
    }
    return count;
}

void pamc_cluster_close_descriptors(const int *keep, int count)
{
    int fds[1024];
    for (int pass = 0; pass < 64; pass++) {
        size_t found = open_descriptors(fds, sizeof fds / sizeof fds[0]);
        size_t closed = 0;
        for (size_t i = 0; i < found; i++) {
            if (!is_kept(fds[i], keep, count)) {
                close(fds[i]);
                closed++;
            }
        }
        if (closed == 0) {
            return;
        }
    }
}

/* ---- worker hooks --------------------------------------------------------- */

pamc_worker_slot *pamc_cluster_slot_table(size_t *count, size_t *own, pid_t *master_pid)
{
    if (worker_slot == NULL || boot_plan == NULL || boot_plan->slots == NULL) {
        return NULL;
    }
    *count = boot_plan->slot_count;
    *own = (size_t) (worker_slot - boot_plan->slots);
    *master_pid = boot_plan->master_pid;
    return boot_plan->slots;
}

#ifdef __APPLE__
/*
 * Darwin's SO_REUSEPORT does not spread connections over sockets, so the HTTP
 * workers share one listener (cluster.c) and every pending connection wakes
 * all of them. Left to the race, one worker can take most connections. Each
 * worker instead publishes its open connections in its shared slot and
 * accepts only while it has no more than the least loaded live sibling;
 * equals race, and accept() gives the connection to one of them. A sibling
 * whose heartbeat (every 50 ms tick) is older than 150 ms is busy in a
 * request and does not count, so a blocked worker never stalls the others.
 */
static bool accept_balanced;
static pamc_worker_slot *balance_slots;
static size_t balance_slot_count;

bool pamc_cluster_accept_turn(unsigned connections)
{
    if (worker_slot == NULL || !accept_balanced) {
        return true;
    }
    atomic_store_explicit(&worker_slot->connections, connections, memory_order_relaxed);
    uint64_t now = pamc_cluster_monotonic_ms();
    atomic_store_explicit(&worker_slot->heartbeat_ms, now, memory_order_relaxed);
    uint64_t own_last = atomic_load_explicit(&worker_slot->last_accept_us, memory_order_relaxed);
    for (size_t i = 0; i < balance_slot_count; i++) {
        pamc_worker_slot *other = &balance_slots[i];
        if (other == worker_slot || atomic_load_explicit(&other->accepting, memory_order_relaxed) == 0) {
            continue;
        }
        uint64_t heartbeat = atomic_load_explicit(&other->heartbeat_ms, memory_order_relaxed);
        if (heartbeat == 0 || now > heartbeat + 150) {
            continue;
        }
        uint32_t load = atomic_load_explicit(&other->connections, memory_order_relaxed);
        /* equally loaded workers take turns: the one that accepted least
         * recently goes first (short connections never raise a count) */
        if (load < connections
            || (load == connections && atomic_load_explicit(&other->last_accept_us, memory_order_relaxed) < own_last)) {
            return false;
        }
    }
    return true;
}

void pamc_cluster_accepted(void)
{
    if (worker_slot != NULL && accept_balanced) {
        struct timespec now;
        clock_gettime(CLOCK_MONOTONIC, &now);
        atomic_store_explicit(&worker_slot->last_accept_us,
                              (uint64_t) now.tv_sec * 1000000u + (uint64_t) now.tv_nsec / 1000u, memory_order_relaxed);
    }
}

void pamc_cluster_accept_stop(void)
{
    if (worker_slot != NULL && accept_balanced) {
        atomic_store_explicit(&worker_slot->accepting, 0, memory_order_relaxed);
        accept_balanced = false;
    }
}
#endif

void pamc_cluster_heartbeat(void)
{
    if (worker_slot != NULL) {
        atomic_store_explicit(&worker_slot->heartbeat_ms, pamc_cluster_monotonic_ms(), memory_order_relaxed);
    }
}

/*
 * --max-requests: a cluster worker asks the master for a replacement and keeps
 * serving until the replacement is ready (the master then sends SIGTERM, which
 * drains this worker). Without a master (PAM_MAX_REQUESTS on a plain server)
 * the worker drains itself.
 */
static void ask_recycle(void);
static int restart_in_place(void);

static void cluster_request_finished(void)
{
    if (app_max_requests > 0 && !recycle_requested && ++app_served_requests >= app_max_requests) {
        app_served_requests = 0;
        pamc_request_restart_when_idle(restart_in_place);
    }
    if (!max_requests_known) {
        max_requests_known = true;
        const char *value = getenv("PAM_MAX_REQUESTS");
        if (value != NULL && value[0] >= '0' && value[0] <= '9') {
            max_requests = strtoull(value, NULL, 10);
        }
    }
    if (max_requests == 0 || recycle_requested) {
        return;
    }
    if (++served_requests < max_requests) {
        return;
    }
    ask_recycle();
}

/* A replacement from the master, make-before-break; without a master, drain. */
static void ask_recycle(void)
{
    recycle_requested = true;
    if (master_channel >= 0) {
        pamc_worker_message message = {.type = PAMC_W_RECYCLE};
        if (send(master_channel, &message, sizeof message, MSG_DONTWAIT | MSG_NOSIGNAL) == (ssize_t) sizeof message) {
            return;
        }
    }
    pamc_server_request_drain();
}

static const pamc_module cluster_module = {
    .name = "cluster",
    .order = 300, /* an observer: counts requests for --max-requests */
    .request_finished = cluster_request_finished,
};

PAMC_MODULE(cluster_module)

/*
 * The application's maxRequests: the worker's PHP request ends and a new one
 * runs the entrypoint again, in this process, with the listener and the
 * connections kept (FrankenPHP runs a worker script again on its thread).
 * Forking a replacement costs the copy-on-write of the zygote's memory and the
 * teardown of the old process. Runs with no request in PHP. When the new
 * request cannot be started, or the entrypoint does not give the same server
 * configuration again, no request runs PHP on this worker any more: the
 * requests it holds get 503 with Retry-After, it asks for a replacement and
 * drains.
 */
static int restart_in_place(void)
{
    struct timespec begin, end;
    clock_gettime(CLOCK_MONOTONIC, &begin);
    int status = pamc_runtime_reload();
    if (status == 0) {
        status = pamc_runtime_execute(serving_script);
    }
    size_t length = 0;
    char *json = status == 0 && !pamc_request_engine_failed() ? pamc_runtime_server_config(&length) : NULL;
    bool same = json != NULL && length == serving_config_length && memcmp(json, serving_config_json, length) == 0;
    if (json != NULL) {
        pam_php_string_free(json);
    }
    clock_gettime(CLOCK_MONOTONIC, &end);
    unsigned long long micros = (unsigned long long) ((end.tv_sec - begin.tv_sec) * 1000000LL + (end.tv_nsec - begin.tv_nsec) / 1000);
    if (!same) {
        pamc_log_field fields[] = {PAMC_LOG_NUMBER("status", (unsigned) status), PAMC_LOG_NUMBER("duration_us", micros)};
        pamc_log_line("warning", "worker_restart_failed", fields, 2,
                      json == NULL ? "the entrypoint did not start the same server again: replacing the worker"
                                   : "the entrypoint gave another server configuration: replacing the worker");
        /* the new PHP request does not serve what the listener takes (no
         * handler, or another one): it runs no request, as after a bailout */
        if (!pamc_request_engine_failed()) {
            ask_recycle();
            pamc_request_engine_unusable();
        }
        return -1;
    }
    if (getenv("PAM_PREFORK_DEBUG") != NULL) {
        fprintf(stderr, "pam: worker restarted PHP in place in %llu us\n", micros);
    }
    return 0;
}

/* ---- fork hygiene --------------------------------------------------------- */

static void format_address(const struct sockaddr_storage *storage, socklen_t length, char *out, size_t size)
{
    char ip[INET6_ADDRSTRLEN];
    if (storage->ss_family == AF_INET) {
        const struct sockaddr_in *v4 = (const struct sockaddr_in *) storage;
        inet_ntop(AF_INET, &v4->sin_addr, ip, sizeof ip);
        snprintf(out, size, "%s:%u", ip, ntohs(v4->sin_port));
    } else if (storage->ss_family == AF_INET6) {
        const struct sockaddr_in6 *v6 = (const struct sockaddr_in6 *) storage;
        inet_ntop(AF_INET6, &v6->sin6_addr, ip, sizeof ip);
        snprintf(out, size, "[%s]:%u", ip, ntohs(v6->sin6_port));
    } else if (storage->ss_family == AF_UNIX) {
        const struct sockaddr_un *un = (const struct sockaddr_un *) storage;
        size_t room = length > offsetof(struct sockaddr_un, sun_path) ? length - offsetof(struct sockaddr_un, sun_path) : 0;
        const char *path = un->sun_path;
        bool abstract = room > 0 && path[0] == '\0'; /* Linux abstract namespace: "@name" */
        if (abstract) {
            path++;
            room--;
        }
        size_t path_length = strnlen(path, room);
        if (path_length == 0) {
            /* a socket pair (proc_open's 'socket' descriptors, socket_create_pair) */
            snprintf(out, size, "an unnamed unix socket");
        } else {
            snprintf(out, size, "unix:%s%.*s", abstract ? "@" : "", (int) path_length, path);
        }
    } else {
        snprintf(out, size, "family %d", storage->ss_family);
    }
}

static bool socket_address(int fd, bool peer, char *out, size_t size)
{
    struct sockaddr_storage storage;
    socklen_t length = sizeof storage;
    memset(&storage, 0, sizeof storage);
    int rc = peer ? getpeername(fd, (struct sockaddr *) &storage, &length)
                  : getsockname(fd, (struct sockaddr *) &storage, &length);
    if (rc != 0) {
        return false;
    }
    format_address(&storage, length, out, size);
    return true;
}

static int socket_option(int fd, int option)
{
    int value = 0;
    socklen_t length = sizeof value;
    return getsockopt(fd, SOL_SOCKET, option, &value, &length) == 0 ? value : -1;
}

static void describe_socket(int fd, char *out, size_t size)
{
    char address[200];
    if (socket_option(fd, SO_ACCEPTCONN) == 1) {
        snprintf(out, size, "listener %s", socket_address(fd, false, address, sizeof address) ? address : "unknown");
    } else if (socket_address(fd, true, address, sizeof address)) {
        snprintf(out, size, "connection to %s", address);
    } else {
        snprintf(out, size, "unconnected socket %s", socket_address(fd, false, address, sizeof address) ? address : "unknown");
    }
}

/*
 * What names a socket that fstat() leaves anonymous. macOS gives a TCP or UDP
 * socket st_dev = st_ino = 0 (XNU's soo_stat() zeroes the stat, only AF_UNIX
 * gets an inode), so there a socket the boot opened on an fd number it closed
 * would pass for the one the process had before. Its family, type and
 * addresses name it instead: a socket whose family or type changed, or that
 * now has a local or peer address it did not have (or another one), is not
 * the same. What can no longer be read (the address of a connection the peer
 * reset, and with it the family Darwin's SO_DOMAIN derives from that address)
 * is no change: that is still the same, dead, socket.
 */
typedef struct {
    int family; /* -1: unknown */
    int type;   /* -1: unknown */
    socklen_t local_length; /* 0: none (getsockname failed) */
    socklen_t peer_length;  /* 0: none (not connected) */
    struct sockaddr_storage local;
    struct sockaddr_storage peer;
} socket_identity;

static bool anonymous_socket(const struct stat *info)
{
    return S_ISSOCK(info->st_mode) && info->st_ino == 0;
}

static socklen_t socket_name(int fd, bool peer, struct sockaddr_storage *out)
{
    socklen_t length = sizeof *out;
    memset(out, 0, sizeof *out);
    int rc = peer ? getpeername(fd, (struct sockaddr *) out, &length) : getsockname(fd, (struct sockaddr *) out, &length);
    return rc == 0 && length <= sizeof *out ? length : 0;
}

static void read_socket_identity(int fd, socket_identity *out)
{
    out->family = socket_option(fd, SO_DOMAIN);
    out->type = socket_option(fd, SO_TYPE);
    out->local_length = socket_name(fd, false, &out->local);
    out->peer_length = socket_name(fd, true, &out->peer);
}

static bool same_address(socklen_t before_length, const struct sockaddr_storage *before, socklen_t now_length,
                         const struct sockaddr_storage *now)
{
    return now_length == 0 || (before_length == now_length && memcmp(before, now, now_length) == 0);
}

static bool same_option(int before, int now)
{
    return now < 0 || before == now;
}

/* `now` is the socket `before` was (see socket_identity). */
static bool same_socket(const socket_identity *before, const socket_identity *now)
{
    return same_option(before->family, now->family) && same_option(before->type, now->type)
        && same_address(before->local_length, &before->local, now->local_length, &now->local)
        && same_address(before->peer_length, &before->peer, now->peer_length, &now->peer);
}

/* Descriptor `fd` (`info`) and descriptor `other` (`other_info`) are the same
 * file: by device and inode, and an anonymous socket by its identity too. */
static bool same_file(int fd, const struct stat *info, int other, const struct stat *other_info)
{
    if (info->st_dev != other_info->st_dev || info->st_ino != other_info->st_ino
        || anonymous_socket(info) != anonymous_socket(other_info)) {
        return false;
    }
    if (!anonymous_socket(info)) {
        return true;
    }
    socket_identity mine;
    socket_identity theirs;
    read_socket_identity(fd, &mine);
    read_socket_identity(other, &theirs);
    return same_socket(&theirs, &mine) && same_socket(&mine, &theirs);
}

/* The descriptors open before the application booted, by file (an fd number
 * the boot closed and reused names another file), and an anonymous socket by
 * its identity. */
typedef struct {
    int fd;
    dev_t device;
    ino_t inode;
    bool anonymous_socket;
    socket_identity socket;
} open_file;

static open_file boot_snapshot[1024];
static size_t boot_snapshot_count;
static bool boot_snapshot_taken;

void pamc_fork_snapshot_boot(void)
{
    int fds[1024];
    size_t found = open_descriptors(fds, sizeof fds / sizeof fds[0]);
    boot_snapshot_count = 0;
    for (size_t i = 0; i < found; i++) {
        struct stat info;
        if (fstat(fds[i], &info) != 0) {
            continue;
        }
        open_file *entry = &boot_snapshot[boot_snapshot_count++];
        *entry = (open_file){.fd = fds[i], .device = info.st_dev, .inode = info.st_ino,
                             .anonymous_socket = anonymous_socket(&info)};
        if (entry->anonymous_socket) {
            read_socket_identity(fds[i], &entry->socket);
        }
    }
    boot_snapshot_taken = true;
}

/* Opened by the application's boot: not in the snapshot taken before it. */
static bool opened_by_boot(int fd, const struct stat *info)
{
    if (!boot_snapshot_taken) {
        return false;
    }
    for (size_t i = 0; i < boot_snapshot_count; i++) {
        const open_file *entry = &boot_snapshot[i];
        if (entry->fd != fd || entry->device != info->st_dev || entry->inode != info->st_ino
            || entry->anonymous_socket != anonymous_socket(info)) {
            continue;
        }
        if (!entry->anonymous_socket) {
            return false;
        }
        socket_identity now;
        read_socket_identity(fd, &now);
        return !same_socket(&entry->socket, &now);
    }
    return true;
}

/* The file behind stdin, stdout or stderr: a copy (php://stderr opened at
 * boot is a dup of fd 2, a pipe under Docker or a socket under journald) is
 * the process output every worker shares on purpose, not a connection. */
static bool is_standard_stream(int fd, const struct stat *info)
{
    for (int standard_fd = 0; standard_fd <= 2; standard_fd++) {
        struct stat standard;
        if (fstat(standard_fd, &standard) == 0 && same_file(fd, info, standard_fd, &standard)) {
            return true;
        }
    }
    return false;
}

/* A terminal: the master of a pseudo-terminal (a helper started with
 * proc_open's 'pty' descriptors, as Symfony Process::setPty() does) is a
 * duplex stream to that helper, like a pair of pipes. */
static bool is_terminal(int fd, const struct stat *info)
{
    return S_ISCHR(info->st_mode) && isatty(fd) == 1;
}

/* What workers must not share: a connected socket, a pipe or a terminal. */
static bool shared_connection(int fd, const struct stat *info, char *out, size_t size)
{
    if (is_standard_stream(fd, info)) {
        return false;
    }
    char address[200];
    if (S_ISFIFO(info->st_mode)) {
        snprintf(out, size, "pipe");
        return true;
    }
    if (is_terminal(fd, info)) {
        snprintf(out, size, "pseudo-terminal");
        return true;
    }
    if (!S_ISSOCK(info->st_mode) || socket_option(fd, SO_ACCEPTCONN) == 1
        || !socket_address(fd, true, address, sizeof address)) {
        return false;
    }
    snprintf(out, size, "connection to %s", address);
    return true;
}

size_t pamc_fork_boot_connections(int keep, char *out, size_t size)
{
    int fds[1024];
    size_t found = open_descriptors(fds, sizeof fds / sizeof fds[0]);
    size_t count = 0;
    for (size_t i = 0; i < found; i++) {
        int fd = fds[i];
        struct stat info;
        char description[256];
        if (fd == keep || fstat(fd, &info) != 0 || !opened_by_boot(fd, &info)
            || !shared_connection(fd, &info, description, sizeof description)) {
            continue;
        }
        if (count == 0) {
            snprintf(out, size, "fd %d: %s", fd, description);
        }
        count++;
    }
    return count;
}

/*
 * A pipe end the boot opened becomes the same end of a fresh pipe whose other
 * end is already closed, in place: a worker reading it gets EOF, writing it
 * EPIPE (SIGPIPE is ignored), and never data meant for another worker.
 */
static bool close_pipe_in_place(int fd)
{
    int status_flags = fcntl(fd, F_GETFL);
    int descriptor_flags = fcntl(fd, F_GETFD);
    int ends[2];
    if (status_flags < 0 || pipe2(ends, O_CLOEXEC) != 0) {
        return false;
    }
    bool writer = (status_flags & O_ACCMODE) == O_WRONLY;
    int kept = writer ? ends[1] : ends[0];
    close(writer ? ends[0] : ends[1]);
    if ((status_flags & O_NONBLOCK) != 0) {
        fcntl(kept, F_SETFL, O_NONBLOCK);
    }
    int flags = descriptor_flags > 0 && (descriptor_flags & FD_CLOEXEC) != 0 ? O_CLOEXEC : 0;
    int rc = dup3(kept, fd, flags);
    int error = errno;
    close(kept);
    errno = error;
    return rc >= 0;
}

/*
 * A terminal the boot opened (the master of a pseudo-terminal, read and
 * written on one descriptor) becomes one end of a fresh socket pair whose
 * other end is already closed, in place: reading gets EOF, writing EPIPE.
 */
static bool close_terminal_in_place(int fd)
{
    int status_flags = fcntl(fd, F_GETFL);
    int descriptor_flags = fcntl(fd, F_GETFD);
    int ends[2];
    if (status_flags < 0 || socketpair(AF_UNIX, SOCK_STREAM | SOCK_CLOEXEC, 0, ends) != 0) {
        return false;
    }
    close(ends[1]);
    if ((status_flags & O_NONBLOCK) != 0) {
        fcntl(ends[0], F_SETFL, O_NONBLOCK);
    }
    int flags = descriptor_flags > 0 && (descriptor_flags & FD_CLOEXEC) != 0 ? O_CLOEXEC : 0;
    int rc = dup3(ends[0], fd, flags);
    int error = errno;
    close(ends[0]);
    errno = error;
    return rc >= 0;
}

/*
 * Replaces every socket the booted application opened and left open (except
 * `keep` and listeners) by a fresh unconnected socket of the same family and
 * type, in place: the descriptor stays valid for the PHP object that owns it,
 * the connection is closed once (here, before any worker exists) and a worker
 * that uses it gets "not connected" instead of sharing one connection. A
 * pipe or a terminal the boot opened (a helper started with proc_open) is
 * closed the same way (close_pipe_in_place, close_terminal_in_place). Copies
 * of stdin, stdout and stderr stay: the process output is shared on purpose.
 * Used by the post-boot zygote with PAM_PREFORK_BOOT=app and by the
 * PAM_WORKERS cluster (cluster.c).
 */
void pamc_fork_disconnect_sockets(int keep)
{
    int fds[1024];
    size_t found = open_descriptors(fds, sizeof fds / sizeof fds[0]);
    for (size_t i = 0; i < found; i++) {
        int fd = fds[i];
        struct stat info;
        if (fd == keep || fstat(fd, &info) != 0 || is_standard_stream(fd, &info)) {
            continue;
        }
        bool terminal = is_terminal(fd, &info);
        if ((S_ISFIFO(info.st_mode) || terminal) && opened_by_boot(fd, &info)) {
            const char *kind = terminal ? "pseudo-terminal" : "pipe";
            if (terminal ? close_terminal_in_place(fd) : close_pipe_in_place(fd)) {
                fprintf(stderr, "pam: closed a %s left open after boot (fd %d) before forking the workers; "
                                "the code that owns it must reopen it in each worker\n", kind, fd);
            } else {
                fprintf(stderr, "pam: cannot close inherited %s %d: %s\n", kind, fd, strerror(errno));
            }
            continue;
        }
        /* Only what the boot opened, as for pipes: a socket the process had
         * before (one its supervisor passed, or the AF_SYSTEM sockets macOS's
         * libSystem opens before main) is not the application's to close, and a
         * listener is shared by the workers on purpose. */
        if (!S_ISSOCK(info.st_mode) || !opened_by_boot(fd, &info) || socket_option(fd, SO_ACCEPTCONN) == 1) {
            continue;
        }
        char description[256];
        describe_socket(fd, description, sizeof description);
        int type = socket_option(fd, SO_TYPE);
        int family = socket_option(fd, SO_DOMAIN);
        int descriptor_flags = fcntl(fd, F_GETFD);
        int replacement = type < 0 || family < 0 ? -1 : socket(family, type | SOCK_CLOEXEC, 0);
        if (replacement < 0) {
            fprintf(stderr, "pam: cannot disconnect inherited socket %d (%s): %s\n", fd, description, strerror(errno));
            continue;
        }
        int flags = descriptor_flags > 0 && (descriptor_flags & FD_CLOEXEC) != 0 ? O_CLOEXEC : 0;
        int rc = dup3(replacement, fd, flags);
        int error = errno;
        close(replacement);
        if (rc < 0) {
            fprintf(stderr, "pam: cannot disconnect inherited socket %d (%s): %s\n", fd, description, strerror(error));
            continue;
        }
        fprintf(stderr, "pam: closed a %s left open after boot (fd %d) before forking the workers; "
                        "the client that owns it must reconnect\n",
                description, fd);
    }
}

/* True when `info` is the regular file behind the process output (fd 1 or 2). */
static bool is_process_output(const struct stat *info, const struct stat output[2], const bool have_output[2])
{
    for (int i = 0; i < 2; i++) {
        if (have_output[i] && output[i].st_dev == info->st_dev && output[i].st_ino == info->st_ino) {
            return true;
        }
    }
    return false;
}

/* Gives a forked worker its own open file description for every inherited
 * regular file (no shared offsets or flocks with siblings and the zygote).
 * The process output is left alone: PHP's STDOUT/STDERR constants and
 * php://stdout|stderr are dups of fd 1 and 2, and with the output redirected to
 * a file opened without O_APPEND (`pam start > app.log`) a private offset would
 * make each worker write over the lines of the master and of its siblings. */
size_t pamc_fork_reopen_files(void)
{
    struct stat output[2];
    bool have_output[2];
    for (int i = 0; i < 2; i++) {
        have_output[i] = fstat(i + 1, &output[i]) == 0 && S_ISREG(output[i].st_mode);
    }
    int fds[1024];
    size_t found = open_descriptors(fds, sizeof fds / sizeof fds[0]);
    size_t reopened = 0;
    for (size_t i = 0; i < found; i++) {
        int fd = fds[i];
        struct stat info;
        if (fstat(fd, &info) != 0 || !S_ISREG(info.st_mode) || is_process_output(&info, output, have_output)) {
            continue;
        }
        int status_flags = fcntl(fd, F_GETFL);
        int descriptor_flags = fcntl(fd, F_GETFD);
        if (status_flags < 0 || descriptor_flags < 0 || (status_flags & O_PATH) != 0) {
            continue;
        }
        off_t offset = lseek(fd, 0, SEEK_CUR);
        int keep = O_ACCMODE | O_APPEND | O_NONBLOCK | O_SYNC | O_DSYNC | O_DIRECT | O_NOATIME | O_LARGEFILE;
        char path[64];
        snprintf(path, sizeof path, "/proc/self/fd/%d", fd);
        int fresh = open(path, (status_flags & keep) | O_CLOEXEC);
        if (fresh < 0) {
            continue;
        }
        if (offset >= 0 && lseek(fresh, offset, SEEK_SET) < 0) {
            close(fresh);
            continue;
        }
        int rc = dup3(fresh, fd, (descriptor_flags & FD_CLOEXEC) != 0 ? O_CLOEXEC : 0);
        close(fresh);
        if (rc >= 0) {
            reopened++;
        }
    }
    return reopened;
}

/* fork(2) copies only the calling thread: refuse unless the kernel reports one. */
static long count_threads(char *error, size_t size)
{
    FILE *file = fopen("/proc/self/status", "re");
    if (file == NULL) {
        snprintf(error, size, "cannot verify the zygote thread count: %s", strerror(errno));
        return -2;
    }
    char line[256];
    long threads = -1;
    while (fgets(line, sizeof line, file) != NULL) {
        if (strncmp(line, "Threads:", 8) == 0) {
            threads = strtol(line + 8, NULL, 10);
            break;
        }
    }
    fclose(file);
    return threads;
}

static bool ensure_single_threaded(char *error, size_t size)
{
    long threads = count_threads(error, size);
#ifdef __APPLE__
    /* libdispatch workers do not count (compat_darwin.c thread_count), but
     * one created or exiting while the threads are counted can read as a
     * thread for a moment: look again before giving up the zygote */
    for (int attempt = 0; attempt < 40 && threads > 1; attempt++) {
        usleep(5000);
        threads = count_threads(error, size);
    }
#endif
    if (threads == 1) {
        return true;
    }
    if (threads == -2) {
        return false;
    }
    if (threads < 0) {
        snprintf(error, size, "cannot verify the zygote thread count");
    } else {
        snprintf(error, size, "the PHP zygote has %ld threads; it must be single-threaded to fork workers", threads);
    }
    return false;
}

/* The OOM killer should pick the growing worker, not its zygote (which would
 * take every sibling with it). Raising one's own score needs no privilege. */
static void prefer_worker_for_oom_kill(void)
{
    int fd = open("/proc/self/oom_score_adj", O_RDWR | O_CLOEXEC);
    if (fd < 0) {
        return;
    }
    char buffer[32];
    ssize_t got = read(fd, buffer, sizeof buffer - 1);
    if (got > 0) {
        buffer[got] = '\0';
        long value = strtol(buffer, NULL, 10) + WORKER_OOM_SCORE_BONUS;
        value = value > 1000 ? 1000 : value < -1000 ? -1000 : value;
        int length = snprintf(buffer, sizeof buffer, "%ld", value);
        if (lseek(fd, 0, SEEK_SET) == 0 && write(fd, buffer, (size_t) length) < 0) {
            /* best effort */
        }
    }
    close(fd);
}

int pamc_fork_run_phase(const char *method, const char *label)
{
    char source[512];
    int length = snprintf(source, sizeof source,
                          "if (class_exists('Pam\\Fork', false)) { try { \\Pam\\Fork::%s(); } "
                          "catch (\\Throwable $error) { fwrite(STDERR, 'pam: %s hook failed: ' "
                          ". get_class($error) . ': ' . $error->getMessage() . \"\\n\"); exit(70); } }",
                          method, label);
    return pamc_runtime_eval(source, (size_t) length);
}

/* Common setup of a process forked by the master (zygote or direct worker). */
static void adopt_master(pid_t master_pid)
{
    sigset_t none;
    sigemptyset(&none);
    sigprocmask(SIG_SETMASK, &none, NULL);
    signal(SIGINT, SIG_DFL);
    signal(SIGTERM, SIG_DFL);
    signal(SIGHUP, SIG_DFL);
    signal(SIGCHLD, SIG_DFL);
    if (prctl(PR_SET_PDEATHSIG, SIGKILL) != 0 || getppid() != master_pid) {
        _exit(PAMC_EX_SOFTWARE);
    }
    /* Ctrl-C reaches the master only; it drains the workers itself. */
    setpgid(0, 0);
    int null = open("/dev/null", O_RDONLY | O_CLOEXEC);
    if (null >= 0) {
        dup2(null, STDIN_FILENO);
        close(null);
    }
}

/* ---- worker ------------------------------------------------------------------ */

static void set_env_u64(const char *name, uint64_t value)
{
    char text[32];
    snprintf(text, sizeof text, "%llu", (unsigned long long) value);
    setenv(name, text, 1);
}

/* acquire_listener() read end-of-file on the channel to the master */
static bool listener_channel_lost;

/* The listener of this worker id: the one the master holds (a previous
 * incarnation bound it) or a new one handed to the master. */
static int acquire_listener(const pamc_server_config *config, int channel)
{
    pamc_worker_message message = {.type = PAMC_W_CLAIM};
    snprintf(message.address, sizeof message.address, "%s:%u", config->host, config->port);
    char address[PAMC_CLUSTER_ADDRESS_MAX];
    snprintf(address, sizeof address, "%s", message.address);
    struct timeval timeout = {.tv_sec = 5};
    setsockopt(channel, SOL_SOCKET, SO_RCVTIMEO, &timeout, sizeof timeout);
    pamc_worker_message reply;
    int fd = -1;
    const char *step = "send";
    int error = 0;
    if (pamc_cluster_send(channel, &message, sizeof message, -1) != 0) {
        error = errno;
    } else {
        step = "reply";
        ssize_t got = pamc_cluster_receive(channel, &reply, sizeof reply, &fd, 0);
        /* end-of-file: the master's end is gone, or the kernel took this one */
        error = got < 0 ? errno : got == (ssize_t) sizeof reply ? 0 : got == 0 ? ENOTCONN : EPROTO;
    }
    if (error != 0) {
        if (fd >= 0) {
            close(fd);
        }
        if (error == ENOTCONN) {
            /* the master cannot hear this worker any more: it starts the
             * worker again when the generation is still booting (start.c) */
            fprintf(stderr, "pam: cannot adopt the listener for %s (%s: %s); the worker exits\n", address, step,
                    strerror(error));
            listener_channel_lost = true;
            return -1;
        }
#ifdef __APPLE__
        /* workers share the master's one listener (registry_claim): a socket
         * of its own would split the port and strand connections */
        fprintf(stderr, "pam: cannot adopt the listener for %s (%s: %s); the worker exits\n", address, step,
                strerror(error));
        return -1;
#else
        (void) step;
        fprintf(stderr, "pam: cannot adopt a listener for %s: %s\n", address, strerror(error));
        return pamc_server_listen_socket(config);
#endif
    }
    if (reply.ok == PAMC_CLAIM_BUSY) {
        /* the master found the port busy and reports it (PAM-E008) */
        if (fd >= 0) {
            close(fd);
        }
        return -1;
    }
    if (reply.ok && fd >= 0) {
        int flags = fcntl(fd, F_GETFL);
        if (flags >= 0) {
            fcntl(fd, F_SETFL, flags | O_NONBLOCK);
        }
        return fd;
    }
    if (fd >= 0) {
        close(fd);
    }
    fd = pamc_server_listen_socket(config);
    if (fd < 0) {
        return -1;
    }
    message.type = PAMC_W_REGISTER;
    int ignored = -1;
    step = "send";
    error = 0;
    if (pamc_cluster_send(channel, &message, sizeof message, fd) != 0) {
        error = errno;
    } else {
        step = "reply";
        ssize_t got = pamc_cluster_receive(channel, &reply, sizeof reply, &ignored, 0);
        error = got < 0 ? errno : got == (ssize_t) sizeof reply ? 0 : got == 0 ? ENOTCONN : EPROTO;
    }
    if (error != 0 || !reply.ok) {
#ifdef __APPLE__
        fprintf(stderr, "pam: cannot hand the listener for %s to the master (%s: %s); the worker exits\n", address,
                step, error != 0 ? strerror(error) : "refused");
        listener_channel_lost = error == ENOTCONN;
        close(fd);
        if (ignored >= 0) {
            close(ignored);
        }
        return -1;
#else
        fprintf(stderr, "pam: cannot hand the listener for %s to the master: %s\n", address,
                error != 0 ? strerror(error) : "refused");
#endif
    }
#ifdef __APPLE__
    if (ignored >= 0 && reply.ok) {
        /* a sibling registered first: serve its listener (cluster.c) */
        close(fd);
        int flags = fcntl(ignored, F_GETFL);
        if (flags >= 0) {
            fcntl(ignored, F_SETFL, flags | O_NONBLOCK);
        }
        return ignored;
    }
#endif
    if (ignored >= 0) {
        close(ignored);
    }
    return fd;
}

/* HTTP/3 module (h3.c), when linked: TLS scheme and " http3=true" of the Rust READY line. */
const char *pamc_h3_ready_label(void) __attribute__((weak));
const char *pamc_h3_ready_scheme(void) __attribute__((weak));

static void print_ready(int fd, unsigned id)
{
    char address[200];
    if (!socket_address(fd, false, address, sizeof address)) {
        snprintf(address, sizeof address, "unknown");
    }
    char worker[32];
    snprintf(worker, sizeof worker, " worker=%u", id);
    const char *label = pamc_h3_ready_label != NULL ? pamc_h3_ready_label() : "";
    const char *scheme = pamc_h3_ready_scheme != NULL ? pamc_h3_ready_scheme() : "http";
    if (pamc_cluster_color()) {
        fprintf(stderr, "\x1b[1;92m● READY\x1b[0m \x1b[1;97mPam listening on\x1b[0m \x1b[1;96m%s://%s\x1b[0m"
                        "\x1b[2;37m%s\x1b[0m\x1b[2;37m%s\x1b[0m\n",
                scheme, address, worker, label);
    } else {
        fprintf(stderr, "● READY Pam listening on %s://%s%s%s\n", scheme, address, worker, label);
    }
}

/* Task pool workers listen on the private loopback address of the pool. */
static void apply_task_role(pamc_server_config *config)
{
    const char *address = getenv("PAM_INTERNAL_LISTEN_ADDRESS");
    if (address != NULL) {
        const char *colon = strrchr(address, ':');
        if (colon != NULL && (size_t) (colon - address) < sizeof config->host) {
            unsigned long port = strtoul(colon + 1, NULL, 10);
            if (port > 0 && port <= 65535) {
                snprintf(config->host, sizeof config->host, "%.*s", (int) (colon - address), address);
                config->port = (uint16_t) port;
            }
        }
    }
    if (config->max_body_bytes < TASK_MIN_BODY_BYTES) {
        config->max_body_bytes = TASK_MIN_BODY_BYTES;
    }
}

static void worker_exit(int status) __attribute__((noreturn));
static void worker_exit(int status)
{
    worker_slot = NULL;
    master_channel = -1;
    pamc_runtime_stop();
    fflush(NULL);
    exit(status);
}

/*
 * Body of every cluster worker. `booted`: forked from a post-boot zygote (the
 * application is loaded). `need_engine`: forked from the PHP-free master.
 */
static void worker_run(const pamc_worker_spec *spec, int channel, bool booted, bool need_engine) __attribute__((noreturn));
static void worker_run(const pamc_worker_spec *spec, int channel, bool booted, bool need_engine)
{
    master_channel = channel;
    /* StartupMilestones of src/php.rs; a fork of a booted zygote starts ready. */
    uint64_t process_at = pamc_cluster_epoch_ms();
    uint64_t engine_at = process_at;
    uint64_t composer_at = process_at;
    uint64_t runtime_at = process_at;
    set_env_u64("PAM_WORKER_ID", spec->id);
    set_env_u64("PAM_WORKER_GENERATION", spec->generation);
    set_env_u64("PAM_MAX_REQUESTS", spec->max_requests);
    set_env_u64("PAM_WORKER_SPAWNED_AT_MILLIS", spec->spawned_at_millis);
    if (spec->task) {
        setenv("PAM_TASK_WORKER", "1", 1);
        setenv("PAM_WORKER_POOL", "tasks", 1);
        const char *address = getenv("PAM_TASK_ADDRESS");
        if (address != NULL) {
            setenv("PAM_INTERNAL_LISTEN_ADDRESS", address, 1);
        }
    }
    pamc_control_worker_enter(spec);
    max_requests = spec->max_requests;
    max_requests_known = true;

    char *json = NULL;
    size_t length = 0;
    if (booted) {
        size_t reopened = pamc_fork_reopen_files();
        if (reopened > 0 && getenv("PAM_PREFORK_DEBUG") != NULL) {
            fprintf(stderr, "pam: worker reopened %zu inherited file(s)\n", reopened);
        }
        pam_php_after_fork();
        int status = pamc_fork_run_phase("forked", "after-fork");
        if (status != 0) {
            fprintf(stderr, "pam: worker initialization after fork failed: after-fork hooks failed with status %d\n", status);
            fflush(NULL);
            _exit(PAMC_EX_SOFTWARE);
        }
        json = boot_config_json;
        length = boot_config_length;
        boot_config_json = NULL;
    } else {
        if (need_engine) {
            pamc_runtime_options options = {
                .script = boot_plan->script,
                .arguments = boot_plan->arguments,
                .argument_count = boot_plan->argument_count,
                .preload_composer = !pamc_script_uses_autoload_runtime(boot_plan->script),
                .shared_opcache = true,
            };
            int status = pamc_runtime_start_engine(&options);
            if (status != 0) {
                worker_exit(pamc_fail(PAMC_E_RUNTIME, "PHP initialization failed with status %d", status));
            }
            engine_at = pamc_cluster_epoch_ms();
        }
        int status = pamc_runtime_load();
        if (status != 0) {
            worker_exit(pamc_fail(PAMC_E_RUNTIME, "PHP initialization failed with status %d", status));
        }
        runtime_at = pamc_cluster_epoch_ms();
        composer_at = pamc_runtime_composer_ready_ms < engine_at ? engine_at : pamc_runtime_composer_ready_ms;
        status = pamc_runtime_execute(boot_plan->script);
        if (status != 0) {
            worker_exit(status);
        }
        json = pamc_runtime_server_config(&length);
        if (json == NULL) {
            worker_exit(0); /* the script did not start a server */
        }
    }

    pamc_server_config config;
    if (pamc_server_config_parse(json, length, &config) != 0) {
        pam_php_string_free(json);
        worker_exit(pamc_fail(PAMC_E_SERVER, "invalid server configuration from PHP"));
    }
    config.workers = 0;
    if (spec->task) {
        apply_task_role(&config);
    }
    /* maxRequests of the application (pam_handle_requests()): the lower of it
     * and --max-requests recycles this worker, staggered the same way. */
    if (config.max_requests > 0) {
        uint64_t own = pamc_cluster_stagger_requests(config.max_requests, spec->id, pamc_worker_count);
        const char *in_place = getenv("PAM_RESTART_IN_PLACE");
        if (spec->task || (in_place != NULL && strcmp(in_place, "0") == 0)) {
            if (max_requests == 0 || own < max_requests) {
                max_requests = own;
            }
        } else if (max_requests == 0 || own < max_requests) {
            /* --max-requests, when lower, replaces the process before */
            app_max_requests = own;
            serving_script = boot_plan->script;
            serving_config_json = malloc(length);
            if (serving_config_json != NULL) {
                memcpy(serving_config_json, json, length);
                serving_config_length = length;
            } else {
                app_max_requests = 0;
                max_requests = own;
            }
        }
    }
    pamc_control_worker_listen(spec, &config);
    pamc_hook_configure(json, length, &config);
    pam_php_string_free(json);

    int fd = acquire_listener(&config, channel);
    if (fd < 0) {
        worker_exit(listener_channel_lost ? PAMC_EX_TEMPFAIL : PAMC_EX_SOFTWARE);
    }
    if (boot_plan->slots != NULL) {
        worker_slot = &boot_plan->slots[spec->slot];
        atomic_store_explicit(&worker_slot->timeout_ms, config.request_timeout_ms, memory_order_relaxed);
        pamc_cluster_heartbeat();
#ifdef __APPLE__
        if (!spec->task) {
            balance_slots = boot_plan->slots;
            balance_slot_count = boot_plan->slot_count;
            atomic_store_explicit(&worker_slot->connections, 0, memory_order_relaxed);
            atomic_store_explicit(&worker_slot->last_accept_us, 0, memory_order_relaxed);
            atomic_store_explicit(&worker_slot->accepting, 1, memory_order_relaxed);
            accept_balanced = true;
        }
#endif
    }
    print_ready(fd, spec->id);
    pamc_worker_message ready = {.type = PAMC_W_READY};
    /* WorkerStartupPhases of src/worker_state.rs, in field order */
#define PAMC_SINCE(later, earlier) ((unsigned long long) ((later) > (earlier) ? (later) - (earlier) : 0))
    uint64_t ready_at = pamc_cluster_epoch_ms();
    snprintf(ready.address, sizeof ready.address, "%llu %llu %llu %llu %llu %llu",
             PAMC_SINCE(process_at, spec->spawned_at_millis), PAMC_SINCE(engine_at, process_at),
             PAMC_SINCE(engine_at, spec->spawned_at_millis), PAMC_SINCE(composer_at, engine_at),
             PAMC_SINCE(runtime_at, composer_at), PAMC_SINCE(ready_at, runtime_at));
#undef PAMC_SINCE
    pamc_cluster_send(channel, &ready, sizeof ready, -1);

    pamc_worker_index = spec->id - 1;
    int status = pamc_server_serve(&config, fd);
    /* A fatal error left the engine unusable: a deliberate recycle, as in Rust. */
    if (pamc_request_engine_failed()) {
        status = 0;
    }
    close(channel);
    worker_exit(status);
}

void pamc_direct_worker_main(const pamc_boot_plan *plan, const pamc_worker_spec *spec, int channel)
{
    boot_plan = plan;
    adopt_master(plan->master_pid);
    int keep[1] = {channel};
    pamc_cluster_close_descriptors(keep, 1);
    worker_run(spec, channel, false, true);
}

/* ---- zygote ------------------------------------------------------------------ */

static void zygote_emit(int channel, uint32_t type, pid_t pid, int value, const char *text)
{
    pamc_zygote_message message;
    memset(&message, 0, sizeof message);
    message.type = type;
    message.pid = (int32_t) pid;
    message.value = value;
    if (text != NULL) {
        snprintf(message.text, sizeof message.text, "%s", text);
    }
    if (pamc_cluster_send(channel, &message, sizeof message, -1) != 0 && errno == EPIPE) {
        _exit(0); /* the master is gone */
    }
}

/* Boots the application in the zygote; false (with the reason) to fall back,
 * or with *application_status set to the script's non-zero exit status when
 * the application itself failed: that is no reason to fall back, each worker
 * would fail the same way. */
static bool boot_application(int channel, char *reason, size_t size, int *application_status)
{
    *application_status = 0;
    int status = pamc_runtime_load();
    if (status != 0) {
        snprintf(reason, size, "the runtime failed to start: PHP initialization failed with status %d", status);
        return false;
    }
    /* pamc_runtime_load() took the boot snapshot before Composer's autoload:
     * what is open since is the application's. */
    status = pamc_runtime_execute(boot_plan->script);
    if (status != 0) {
        snprintf(reason, size, "the application boot exited with status %d", status);
        *application_status = status;
        return false;
    }
    size_t length = 0;
    char *json = pamc_runtime_server_config(&length);
    if (json == NULL) {
        snprintf(reason, size, "the script did not start an HTTP server");
        return false;
    }
    pamc_server_config config;
    if (pamc_server_config_parse(json, length, &config) != 0) {
        pam_php_string_free(json);
        snprintf(reason, size, "cannot read the server configuration: invalid server configuration from PHP");
        return false;
    }
    boot_config_json = json;
    boot_config_length = length;
    status = pamc_fork_run_phase("prepare", "before-fork");
    if (status != 0) {
        snprintf(reason, size, "before-fork hooks failed with status %d", status);
        return false;
    }
    if (!ensure_single_threaded(reason, size)) {
        return false;
    }
    /* By default an application that keeps a connection or a helper pipe
     * from its boot is booted by each worker, as before the post-boot zygote:
     * its clients rarely reconnect on their own. PAM_PREFORK_BOOT=app forks it
     * anyway and closes them (the application reconnects in Pam\Fork hooks).
     * The before-fork hooks ran first: what they closed does not count. */
    char found[256];
    size_t connections = boot_plan->application_requested ? 0 : pamc_fork_boot_connections(channel, found, sizeof found);
    if (connections > 0) {
        const char *them = connections == 1 ? "it" : "them";
        snprintf(reason, size,
                 "the application left %zu connection%s open after boot (%s); open %s on first use, or reopen %s "
                 "in Pam\\Fork::afterFork() and set PAM_PREFORK_BOOT=app",
                 connections, connections == 1 ? "" : "s", found, them, them);
        return false;
    }
    pamc_fork_disconnect_sockets(channel);
    return true;
}

static pid_t zygote_live[ZYGOTE_MAX_LIVE];
static size_t zygote_live_count;

static bool zygote_is_live(pid_t pid)
{
    for (size_t i = 0; i < zygote_live_count; i++) {
        if (zygote_live[i] == pid) {
            return true;
        }
    }
    return false;
}

static void zygote_forget(pid_t pid)
{
    for (size_t i = 0; i < zygote_live_count; i++) {
        if (zygote_live[i] == pid) {
            zygote_live[i] = zygote_live[--zygote_live_count];
            return;
        }
    }
}

static void zygote_reap(int channel)
{
    for (;;) {
        int status = 0;
        pid_t pid = waitpid(-1, &status, WNOHANG);
        if (pid <= 0) {
            return;
        }
        zygote_forget(pid);
        zygote_emit(channel, PAMC_Z_EXITED, pid, status, NULL);
    }
}

void pamc_zygote_main(const pamc_boot_plan *plan, int channel, uint64_t generation)
{
    boot_plan = plan;
    adopt_master(plan->master_pid);
    int keep[1] = {channel};
    pamc_cluster_close_descriptors(keep, 1);
    setenv("PAM_PREFORK_BOOT", plan->application ? "app" : "engine", 1);
    if (plan->application) {
        set_env_u64("PAM_WORKER_GENERATION", generation);
    }

    uint64_t started = pamc_cluster_monotonic_ms();
    pamc_runtime_options options = {
        .script = plan->script,
        .arguments = plan->arguments,
        .argument_count = plan->argument_count,
        /* as for `pam <script>`: a symfony/runtime front controller
         * loads the autoloader itself and serves nothing when it is already
         * loaded */
        .preload_composer = !pamc_script_uses_autoload_runtime(plan->script),
        .shared_opcache = true,
    };
    int status = pamc_runtime_start_engine(&options);
    if (status != 0) {
        pamc_fail(PAMC_E_RUNTIME, "PHP initialization failed with status %d", status);
        fflush(NULL);
        _exit(PAMC_EX_SOFTWARE);
    }
    bool application = plan->application;
    if (application) {
        char reason[512];
        int application_status = 0;
        if (!boot_application(channel, reason, sizeof reason, &application_status)) {
            if (application_status != 0) {
                /* PHP already printed the error: say it once, from here */
                fflush(NULL);
                zygote_emit(channel, PAMC_Z_BOOT_FAILED, 0, application_status, reason);
                _exit(0); /* never run the half-booted application's shutdown */
            }
            fprintf(stderr, "pam: post-boot zygote disabled (%s); falling back to pre-boot forking\n", reason);
            char unread;
            if (getenv("PAM_PREFORK_DEBUG") != NULL && recv(channel, &unread, 1, MSG_PEEK | MSG_DONTWAIT) >= 0) {
                /* the master waits for this answer before it sends a spawn (start.c) */
                fprintf(stderr, "pam: the fallback zygote exits with a command of the master unread\n");
            }
            fflush(NULL);
            zygote_emit(channel, PAMC_Z_FALLBACK, 0, 0, reason);
            _exit(0); /* never run the half-booted application's shutdown */
        }
        fprintf(stderr, "pam: post-boot zygote ready in %llu ms; forking workers from the booted application\n",
                (unsigned long long) (pamc_cluster_monotonic_ms() - started));
    }
    fflush(NULL);

    sigset_t child_signal, previous;
    sigemptyset(&child_signal);
    sigaddset(&child_signal, SIGCHLD);
    if (sigprocmask(SIG_BLOCK, &child_signal, &previous) != 0) {
        _exit(PAMC_EX_SOFTWARE);
    }
    int signals = signalfd(-1, &child_signal, SFD_CLOEXEC | SFD_NONBLOCK);
    if (signals < 0) {
        fprintf(stderr, "pam: cannot create the zygote signalfd: %s\n", strerror(errno));
        _exit(PAMC_EX_SOFTWARE);
    }
    char error[256];
    if (!ensure_single_threaded(error, sizeof error)) {
        fprintf(stderr, "pam: %s\n", error);
        _exit(PAMC_EX_SOFTWARE);
    }
    zygote_emit(channel, PAMC_Z_BOOTED, 0, application ? 1 : 0, NULL);
    pid_t zygote_pid = getpid();

    for (;;) {
        struct pollfd descriptors[2] = {{.fd = channel, .events = POLLIN}, {.fd = signals, .events = POLLIN}};
        if (poll(descriptors, 2, -1) < 0) {
            if (errno == EINTR) {
                continue;
            }
            _exit(PAMC_EX_SOFTWARE);
        }
        if (descriptors[1].revents != 0) {
            struct signalfd_siginfo info[8];
            while (read(signals, info, sizeof info) > 0) {
            }
            zygote_reap(channel);
        }
        if (descriptors[0].revents == 0) {
            continue;
        }
        pamc_zygote_message command;
        int fd = -1;
        ssize_t got = pamc_cluster_receive(channel, &command, sizeof command, &fd, MSG_DONTWAIT);
        if (got == 0 || (got < 0 && errno != EAGAIN && errno != EWOULDBLOCK)) {
            /* The master closed the channel: the generation is over. The
             * zygote's copy of the application never served; skip its shutdown. */
            _exit(0);
        }
        if (got != (ssize_t) sizeof command) {
            if (fd >= 0) {
                close(fd);
            }
            continue;
        }
        if (command.type == PAMC_Z_SIGNAL) {
            /* Only an unreaped child: its PID cannot have been recycled. */
            if (fd >= 0) {
                close(fd);
            }
            zygote_reap(channel);
            if (zygote_is_live(command.pid)) {
                kill(command.pid, command.value);
            }
            continue;
        }
        if (command.type != PAMC_Z_SPAWN) {
            if (fd >= 0) {
                close(fd);
            }
            zygote_emit(channel, PAMC_Z_FAILED, 0, 0, "invalid zygote command");
            continue;
        }
        if (fd < 0) {
            zygote_emit(channel, PAMC_Z_FAILED, 0, 0, "spawn without a worker channel");
            continue;
        }
        if (zygote_live_count >= ZYGOTE_MAX_LIVE) {
            close(fd);
            zygote_emit(channel, PAMC_Z_FAILED, 0, 0, "too many live workers");
            continue;
        }
        if (!ensure_single_threaded(error, sizeof error)) {
            close(fd);
            zygote_emit(channel, PAMC_Z_FAILED, 0, 0, error);
            continue;
        }
        fflush(NULL);
        pid_t pid = fork();
        if (pid < 0) {
            char message[200];
            snprintf(message, sizeof message, "fork failed: %s", strerror(errno));
            close(fd);
            zygote_emit(channel, PAMC_Z_FAILED, 0, 0, message);
            continue;
        }
        if (pid == 0) {
            sigprocmask(SIG_SETMASK, &previous, NULL);
            if (prctl(PR_SET_PDEATHSIG, SIGKILL) != 0 || getppid() != zygote_pid) {
                _exit(PAMC_EX_SOFTWARE);
            }
            close(signals);
            close(channel);
            prefer_worker_for_oom_kill();
            pamc_worker_spec spec = command.spec;
            worker_run(&spec, fd, application, false);
        }
        close(fd);
        zygote_live[zygote_live_count++] = pid;
        zygote_emit(channel, PAMC_Z_SPAWNED, pid, 0, NULL);
    }
}
