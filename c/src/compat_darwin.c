/*
 * macOS implementations of the Linux interfaces the core uses (declared in
 * c/src/darwin/compat.h and c/src/darwin/sys/). Built only on Darwin.
 *
 * Inside this file the wrapped functions are called as `(name)(...)`: the
 * parentheses keep compat.h's function-like macros from expanding.
 */
#ifdef __APPLE__

#include <dlfcn.h>
#include <libproc.h>
#include <mach-o/dyld.h>
#include <mach/mach.h>
#include <stdatomic.h>
#include <stdbool.h>
#include <sys/event.h>
#include <sys/proc.h>
#include <sys/proc_info.h>
#include <sys/time.h>
#include <sys/sysctl.h>
#include <sys/resource.h>

#include <sys/epoll.h>
#include <sys/eventfd.h>
#include <sys/prctl.h>
#include <sys/random.h>
#include <sys/signalfd.h>
#include "loop_uring.h"

/* the real functions from here on (compat.h renames them for the core) */
#undef socket
#undef socketpair
#undef bind
#undef connect
#undef getsockopt
#undef recvmsg
#undef open
#undef fopen
#undef opendir
#undef readlink
#undef syscall
#undef pthread_condattr_setclock
#undef pthread_cond_timedwait

#ifndef SOL_LOCAL
#define SOL_LOCAL 0
#endif
#ifndef LOCAL_PEERPID
#define LOCAL_PEERPID 0x002
#endif

/* ---- descriptors ---------------------------------------------------------- */

static int set_cloexec(int fd, bool on)
{
    int flags = fcntl(fd, F_GETFD);
    if (flags < 0) {
        return -1;
    }
    return fcntl(fd, F_SETFD, on ? flags | FD_CLOEXEC : flags & ~FD_CLOEXEC);
}

static int set_nonblock(int fd, bool on)
{
    int flags = fcntl(fd, F_GETFL);
    if (flags < 0) {
        return -1;
    }
    return fcntl(fd, F_SETFL, on ? flags | O_NONBLOCK : flags & ~O_NONBLOCK);
}

static void socket_defaults(int fd, int flags)
{
    int one = 1;
    (setsockopt)(fd, SOL_SOCKET, SO_NOSIGPIPE, &one, sizeof one);
    if (flags & SOCK_NONBLOCK) {
        set_nonblock(fd, true);
    }
    if (flags & SOCK_CLOEXEC) {
        set_cloexec(fd, true);
    }
}

int pamc_compat_socket(int domain, int type, int protocol)
{
    int flags = type & PAMC_SOCK_FLAGS;
    int fd = socket(domain, type & ~PAMC_SOCK_FLAGS, protocol);
    if (fd >= 0) {
        socket_defaults(fd, flags);
    }
    return fd;
}

int pamc_compat_socketpair(int domain, int type, int protocol, int pair[2])
{
    int flags = type & PAMC_SOCK_FLAGS;
    type &= ~PAMC_SOCK_FLAGS;
    bool seqpacket = domain == AF_UNIX && type == SOCK_SEQPACKET;
    if (seqpacket) {
        /* XNU has no Unix SEQPACKET: a datagram pair keeps the message
         * boundaries and SCM_RIGHTS; the buffers bound the largest message */
        type = SOCK_DGRAM;
    }
    if (socketpair(domain, type, protocol, pair) != 0) {
        return -1;
    }
    for (int i = 0; i < 2; i++) {
        socket_defaults(pair[i], flags);
        if (seqpacket) {
            int size = 256 * 1024;
            (setsockopt)(pair[i], SOL_SOCKET, SO_SNDBUF, &size, sizeof size);
            (setsockopt)(pair[i], SOL_SOCKET, SO_RCVBUF, &size, sizeof size);
        }
    }
    return 0;
}

int accept4(int fd, struct sockaddr *address, socklen_t *length, int flags)
{
    int accepted = accept(fd, address, length);
    if (accepted >= 0) {
        socket_defaults(accepted, flags);
    }
    return accepted;
}

int pipe2(int fds[2], int flags)
{
    if (pipe(fds) != 0) {
        return -1;
    }
    for (int i = 0; i < 2; i++) {
        if (flags & O_CLOEXEC) {
            set_cloexec(fds[i], true);
        }
        if (flags & O_NONBLOCK) {
            set_nonblock(fds[i], true);
        }
    }
    return 0;
}

int dup3(int from, int to, int flags)
{
    if (from == to) {
        errno = EINVAL;
        return -1;
    }
    int rc = dup2(from, to);
    if (rc >= 0 && (flags & O_CLOEXEC)) {
        set_cloexec(rc, true);
    }
    return rc;
}

ssize_t pamc_compat_recvmsg(int fd, struct msghdr *message, int flags)
{
    bool cloexec = (flags & MSG_CMSG_CLOEXEC) != 0;
    ssize_t got = recvmsg(fd, message, flags & ~MSG_CMSG_CLOEXEC);
    if (got < 0 && errno == ECONNRESET) {
        /* the SEQPACKET emulation: a datagram pair reports a closed peer as
         * ECONNRESET where SEQPACKET reads end-of-file */
        int type = 0;
        socklen_t length = sizeof type;
        if (getsockopt(fd, SOL_SOCKET, SO_TYPE, &type, &length) == 0 && type == SOCK_DGRAM) {
            message->msg_controllen = 0;
            message->msg_flags = 0;
            return 0;
        }
        errno = ECONNRESET;
    }
    if (got >= 0 && cloexec && message->msg_controllen > 0) {
        for (struct cmsghdr *cmsg = CMSG_FIRSTHDR(message); cmsg != NULL; cmsg = CMSG_NXTHDR(message, cmsg)) {
            if (cmsg->cmsg_level != SOL_SOCKET || cmsg->cmsg_type != SCM_RIGHTS) {
                continue;
            }
            size_t count = (cmsg->cmsg_len - CMSG_LEN(0)) / sizeof(int);
            for (size_t i = 0; i < count; i++) {
                int received;
                memcpy(&received, CMSG_DATA(cmsg) + i * sizeof(int), sizeof received);
                set_cloexec(received, true);
            }
        }
    }
    return got;
}

/* ---- private runtime directory (abstract sockets, eventfd FIFOs) --------- */

/* The longest tail map_abstract() appends to the directory: "/@", a hashed
 * name ("h" and 16 hex digits) and the terminator. A directory that leaves no
 * room for it is refused, so a socket path is never truncated. */
#define PRIVATE_NAME_MIN sizeof "/@h0123456789abcdef"
#define SUN_PATH_SIZE sizeof(((struct sockaddr_un *) 0)->sun_path)

/* <base>/pam-<euid>, created 0700; used only when it is a real directory of
 * this user that no one else can enter. */
bool pamc_compat_private_directory_in(const char *base, char *out, size_t size)
{
    if (base == NULL || base[0] != '/') {
        errno = EINVAL;
        return false;
    }
    size_t length = strlen(base);
    while (length > 0 && base[length - 1] == '/') {
        length--;
    }
    int n = snprintf(out, size, "%.*s/pam-%u", (int) length, base, (unsigned) geteuid());
    if (n < 0 || (size_t) n >= size || (size_t) n + PRIVATE_NAME_MIN > SUN_PATH_SIZE) {
        errno = ENAMETOOLONG;
        return false;
    }
    if (mkdir(out, 0700) != 0 && errno != EEXIST) {
        return false;
    }
    struct stat info;
    if (lstat(out, &info) != 0 || !S_ISDIR(info.st_mode) || info.st_uid != geteuid() || (info.st_mode & 077) != 0) {
        errno = EACCES;
        return false;
    }
    return true;
}

/* The per-user temporary directory (confstr: depends on the user alone, so
 * every process of the cluster and the CLI agree on it, and no other user can
 * create a name in it), then $TMPDIR, then /tmp, where another local user
 * can take /tmp/pam-<euid> first. A refused candidate is reported once per
 * process. */
static bool private_directory(char *out, size_t size)
{
    static atomic_bool warned[3];
    char user_temp[PATH_MAX];
    size_t got = confstr(_CS_DARWIN_USER_TEMP_DIR, user_temp, sizeof user_temp);
    const char *tmpdir = getenv("TMPDIR");
    const char *candidates[3] = {
        got > 1 && got <= sizeof user_temp ? user_temp : NULL,
        tmpdir != NULL && tmpdir[0] == '/' ? tmpdir : NULL,
        "/tmp",
    };
    int error = EACCES;
    for (size_t i = 0; i < 3; i++) {
        bool repeated = candidates[i] == NULL;
        for (size_t j = 0; j < i && !repeated; j++) {
            repeated = candidates[j] != NULL && strcmp(candidates[i], candidates[j]) == 0;
        }
        if (repeated) {
            continue;
        }
        if (pamc_compat_private_directory_in(candidates[i], out, size)) {
            return true;
        }
        error = errno;
        if (!atomic_exchange(&warned[i], true)) {
            fprintf(stderr, "pam: private runtime directory under %s refused: %s\n", candidates[i],
                    error == ENAMETOOLONG ? "path too long for a socket address" : strerror(error));
        }
    }
    errno = error;
    return false;
}

static uint64_t fnv1a(const unsigned char *data, size_t length)
{
    uint64_t hash = 1469598103934665603ULL;
    for (size_t i = 0; i < length; i++) {
        hash = (hash ^ data[i]) * 1099511628211ULL;
    }
    return hash;
}

/* Abstract address (sun_path[0] == 0) -> socket file in the private directory. */
static bool map_abstract(const struct sockaddr *address, socklen_t length, struct sockaddr_un *mapped, socklen_t *mapped_length)
{
    if (address == NULL || address->sa_family != AF_UNIX || length <= (socklen_t) offsetof(struct sockaddr_un, sun_path) + 1) {
        return false;
    }
    const struct sockaddr_un *unix_address = (const struct sockaddr_un *) address;
    if (unix_address->sun_path[0] != '\0') {
        return false;
    }
    size_t name_length = (size_t) length - offsetof(struct sockaddr_un, sun_path) - 1;
    const unsigned char *name = (const unsigned char *) unix_address->sun_path + 1;
    char directory[SUN_PATH_SIZE];
    if (!private_directory(directory, sizeof directory)) {
        return false;
    }
    memset(mapped, 0, sizeof *mapped);
    mapped->sun_family = AF_UNIX;
    char clean[sizeof mapped->sun_path];
    size_t room = sizeof mapped->sun_path - strlen(directory) - 3;
    if (name_length < room) {
        for (size_t i = 0; i < name_length; i++) {
            unsigned char c = name[i];
            clean[i] = (c >= 0x21 && c < 0x7f && c != '/') ? (char) c : '_';
        }
        clean[name_length] = '\0';
    } else {
        snprintf(clean, sizeof clean, "h%016llx", (unsigned long long) fnv1a(name, name_length));
    }
    snprintf(mapped->sun_path, sizeof mapped->sun_path, "%s/@%s", directory, clean);
    *mapped_length = (socklen_t) SUN_LEN(mapped);
    return true;
}

#define BOUND_MAX 64
static struct {
    pid_t pid;
    char path[sizeof(((struct sockaddr_un *) 0)->sun_path)];
} bound[BOUND_MAX];
static pthread_mutex_t bound_lock = PTHREAD_MUTEX_INITIALIZER;

static void unlink_bound(void)
{
    pid_t self = getpid();
    for (int i = 0; i < BOUND_MAX; i++) {
        if (bound[i].pid == self && bound[i].path[0] != '\0') {
            unlink(bound[i].path);
        }
    }
}

int pamc_compat_bind(int fd, const struct sockaddr *address, socklen_t length)
{
    struct sockaddr_un mapped;
    socklen_t mapped_length;
    if (!map_abstract(address, length, &mapped, &mapped_length)) {
        if (address != NULL && address->sa_family == AF_UNIX
            && ((const struct sockaddr_un *) address)->sun_path[0] == '\0') {
            return -1; /* private directory refused (errno set) */
        }
        return bind(fd, address, length);
    }
    /* abstract names are unique per process: a file left by a crashed one goes */
    unlink(mapped.sun_path);
    if (bind(fd, (struct sockaddr *) &mapped, mapped_length) != 0) {
        return -1;
    }
    static bool registered;
    pthread_mutex_lock(&bound_lock);
    if (!registered) {
        atexit(unlink_bound);
        registered = true;
    }
    for (int i = 0; i < BOUND_MAX; i++) {
        if (bound[i].path[0] == '\0' || bound[i].pid != getpid()) {
            bound[i].pid = getpid();
            snprintf(bound[i].path, sizeof bound[i].path, "%s", mapped.sun_path);
            break;
        }
    }
    pthread_mutex_unlock(&bound_lock);
    return 0;
}

int pamc_compat_connect(int fd, const struct sockaddr *address, socklen_t length)
{
    struct sockaddr_un mapped;
    socklen_t mapped_length;
    if (map_abstract(address, length, &mapped, &mapped_length)) {
        return connect(fd, (struct sockaddr *) &mapped, mapped_length);
    }
    return connect(fd, address, length);
}

int pamc_compat_getsockopt(int fd, int level, int name, void *value, socklen_t *length)
{
    if (level == SOL_SOCKET && name == SO_PEERCRED) {
        if (value == NULL || length == NULL || *length < (socklen_t) sizeof(struct ucred)) {
            errno = EINVAL;
            return -1;
        }
        struct ucred credentials = {0};
        if (getpeereid(fd, &credentials.uid, &credentials.gid) != 0) {
            return -1;
        }
        pid_t pid = 0;
        socklen_t pid_length = sizeof pid;
        if (getsockopt(fd, SOL_LOCAL, LOCAL_PEERPID, &pid, &pid_length) == 0) {
            credentials.pid = pid;
        }
        memcpy(value, &credentials, sizeof credentials);
        *length = sizeof credentials;
        return 0;
    }
    if (level == SOL_SOCKET && name == SO_ACCEPTCONN) {
        /* XNU has no SO_ACCEPTCONN getsockopt: the kernel's socket options
         * (so_options) carry the listening bit */
        struct socket_fdinfo info;
        if (proc_pidfdinfo(getpid(), fd, PROC_PIDFDSOCKETINFO, &info, sizeof info) != (int) sizeof info) {
            errno = ENOTSOCK;
            return -1;
        }
        if (value == NULL || length == NULL || *length < (socklen_t) sizeof(int)) {
            errno = EINVAL;
            return -1;
        }
        *(int *) value = (info.psi.soi_options & SO_ACCEPTCONN) != 0;
        *length = sizeof(int);
        return 0;
    }
    if (level == SOL_SOCKET && name == SO_DOMAIN) {
        struct sockaddr_storage address;
        socklen_t address_length = sizeof address;
        if (getsockname(fd, (struct sockaddr *) &address, &address_length) != 0) {
            return -1;
        }
        int family = address.ss_family;
        if (value == NULL || length == NULL || *length < (socklen_t) sizeof family) {
            errno = EINVAL;
            return -1;
        }
        memcpy(value, &family, sizeof family);
        *length = sizeof family;
        return 0;
    }
    return getsockopt(fd, level, name, value, length);
}

/* ---- /proc ---------------------------------------------------------------- */

/* A read-only descriptor holding `text` (pseudo /proc files). */
static int text_descriptor(const char *text)
{
    int fds[2];
    if (pipe(fds) != 0) {
        return -1;
    }
    size_t length = strlen(text);
    ssize_t written = write(fds[1], text, length);
    close(fds[1]);
    if (written != (ssize_t) length) {
        close(fds[0]);
        errno = EIO;
        return -1;
    }
    set_cloexec(fds[0], true);
    return fds[0];
}

static atomic_int helper_threads; /* compat threads of helper_owner (excluded from Threads:) */
static atomic_int helper_owner;

/* A thread draining a dispatch queue: its libdispatch queue slot is set. */
static bool dispatch_thread(thread_act_t thread)
{
    /* suspended, the thread cannot exit and free the slot while it is read */
    if (thread_suspend(thread) != KERN_SUCCESS) {
        return false;
    }
    bool draining = false;
    thread_identifier_info_data_t info;
    mach_msg_type_number_t count = THREAD_IDENTIFIER_INFO_COUNT;
    if (thread_info(thread, THREAD_IDENTIFIER_INFO, (thread_info_t) &info, &count) == KERN_SUCCESS
        && info.dispatch_qaddr != 0) {
        draining = *(void *volatile *) (uintptr_t) info.dispatch_qaddr != NULL;
    }
    thread_resume(thread);
    return draining;
}

/* Threads of this process's workqueue (the libdispatch pool), as the kernel
 * counts them: whether parked, running a queue item, between an item and the
 * park, or created and not yet scheduled (#1093). 0 when the process has no
 * workqueue yet, -1 when unknown (the workqueue lock was held). */
static int workqueue_threads(void)
{
    struct proc_workqueueinfo info;
    for (int attempt = 0; attempt < 3; attempt++) {
        if (proc_pidinfo(getpid(), PROC_PIDWORKQUEUEINFO, 0, &info, sizeof info) == (int) sizeof info) {
            return (int) info.pwq_nthreads;
        }
        if (errno == EINVAL) {
            return 0;
        }
        if (errno != EBUSY) {
            break;
        }
    }
    return -1;
}

/* Workqueue threads recognised by where they are: parked in
 * __workq_kernreturn, or running a dispatch queue item (their queue slot is
 * set). Misses one between an item and its park, or not yet scheduled. */
static int recognised_workqueue_threads(thread_act_array_t threads, mach_msg_type_number_t count)
{
    static uintptr_t parked_entry;
    if (parked_entry == 0) {
        parked_entry = (uintptr_t) dlsym(RTLD_DEFAULT, "__workq_kernreturn");
    }
    int recognised = 0;
    thread_act_t self = mach_thread_self();
    for (mach_msg_type_number_t i = 0; i < count; i++) {
        if (parked_entry == 0 || threads[i] == self) {
            continue;
        }
        uintptr_t pc = 0;
#if defined(__x86_64__)
        x86_thread_state64_t state;
        mach_msg_type_number_t state_count = x86_THREAD_STATE64_COUNT;
        if (thread_get_state(threads[i], x86_THREAD_STATE64, (thread_state_t) &state, &state_count) == KERN_SUCCESS) {
            pc = (uintptr_t) state.__rip;
        }
#elif defined(__arm64__)
        arm_thread_state64_t state;
        mach_msg_type_number_t state_count = ARM_THREAD_STATE64_COUNT;
        if (thread_get_state(threads[i], ARM_THREAD_STATE64, (thread_state_t) &state, &state_count) == KERN_SUCCESS) {
            pc = (uintptr_t) arm_thread_state64_get_pc(state);
        }
#endif
        if ((pc >= parked_entry && pc < parked_entry + 32) || dispatch_thread(threads[i])) {
            recognised++;
        }
    }
    mach_port_deallocate(mach_task_self(), self);
    return recognised;
}

/*
 * The threads that could run PHP code: Threads: of /proc/self/status, which
 * the zygotes check before fork(2) (prefork.c ensure_single_threaded).
 *
 * libdispatch workqueue threads do not count (system frameworks start them:
 * the curl extension's proxy lookup, directory services). They never run PHP
 * code, do not survive fork(), and libdispatch resets its state in the child.
 * The kernel's count of them is exact in every state; recognising each one by
 * its program counter or queue slot was not: on a loaded machine a worker
 * between a queue item and its park, or one created and not yet scheduled,
 * stayed unrecognised for longer than the zygote's 200 ms of retries, and
 * `pam start` failed with PAM-E004 (#1093). The recognised ones still count
 * as workqueue threads when the kernel's count is lower: a dying worker
 * leaves the count before the thread list. The compat helper threads (the
 * PR_SET_PDEATHSIG watchers) do not count either.
 */
static int thread_count(void)
{
    int others = -1;
    for (int attempt = 0; attempt < 3; attempt++) {
        /* the kernel counts a new worker before it joins the task and drops
         * a dying one before it leaves: with the lower of a count before and
         * one after the thread list, a worker created or exiting meanwhile
         * reads as a thread (the zygote looks again) instead of hiding one */
        int before = workqueue_threads();
        thread_act_array_t threads;
        mach_msg_type_number_t count = 0;
        if (task_threads(mach_task_self(), &threads, &count) != KERN_SUCCESS) {
            return -1;
        }
        int recognised = recognised_workqueue_threads(threads, count);
        for (mach_msg_type_number_t i = 0; i < count; i++) {
            mach_port_deallocate(mach_task_self(), threads[i]);
        }
        vm_deallocate(mach_task_self(), (vm_address_t) threads, count * sizeof(thread_act_t));
        int after = workqueue_threads();
        int workqueue = before < 0 || after < 0 ? -1 : before < after ? before : after;
        int pool = workqueue > recognised ? workqueue : recognised;
        int own = atomic_load(&helper_owner) == (int) getpid() ? atomic_load(&helper_threads) : 0;
        others = (int) count - own - pool;
        if (others >= 1) {
            return others;
        }
        /* below the calling thread: a worker was still being created during
         * both counts (counted, not yet in the list, a few microseconds in
         * the kernel); read again */
    }
    return others < 1 ? 1 : others;
}

static uint64_t resident_bytes(uint64_t *virtual_bytes)
{
    struct mach_task_basic_info info;
    mach_msg_type_number_t count = MACH_TASK_BASIC_INFO_COUNT;
    if (task_info(mach_task_self(), MACH_TASK_BASIC_INFO, (task_info_t) &info, &count) != KERN_SUCCESS) {
        *virtual_bytes = 0;
        return 0;
    }
    *virtual_bytes = info.virtual_size;
    return info.resident_size;
}

static bool proc_self(const char *path, const char *name)
{
    char own[64];
    snprintf(own, sizeof own, "/proc/%d/%s", (int) getpid(), name);
    return strcmp(path, own) == 0 || (strncmp(path, "/proc/self/", 11) == 0 && strcmp(path + 11, name) == 0);
}

/* "/proc/<pid>/stat": only the start time (field 22) is meaningful. */
static int stat_descriptor(const char *path)
{
    const char *p = path + 6;
    pid_t pid;
    if (strncmp(p, "self/", 5) == 0) {
        pid = getpid();
    } else {
        char *end;
        long value = strtol(p, &end, 10);
        if (end == p || strcmp(end, "/stat") != 0 || value <= 0) {
            errno = ENOENT;
            return -1;
        }
        pid = (pid_t) value;
    }
    struct proc_bsdinfo info;
    if (proc_pidinfo(pid, PROC_PIDTBSDINFO, 0, &info, sizeof info) != (int) sizeof info) {
        errno = ENOENT;
        return -1;
    }
    unsigned long long start = (unsigned long long) info.pbi_start_tvsec * 100ULL + info.pbi_start_tvusec / 10000ULL;
    char state = info.pbi_status == SZOMB ? 'Z' : info.pbi_status == SSTOP ? 'T' : info.pbi_status == SRUN ? 'R' : 'S';
    char text[256];
    snprintf(text, sizeof text,
             "%d (%.16s) %c %u 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 %llu 0 0\n",
             (int) pid, info.pbi_comm, state, (unsigned) info.pbi_ppid, start);
    return text_descriptor(text);
}

int pamc_compat_open(const char *path, int flags, ...)
{
    mode_t mode = 0;
    if (flags & O_CREAT) {
        va_list arguments;
        va_start(arguments, flags);
        mode = (mode_t) va_arg(arguments, int);
        va_end(arguments);
    }
    if (path != NULL && strncmp(path, "/proc/", 6) == 0) {
        if (strncmp(path, "/proc/self/fd/", 14) == 0) {
            char *end;
            long fd = strtol(path + 14, &end, 10);
            char real[PATH_MAX];
            if (end == path + 14 || *end != '\0' || fcntl((int) fd, F_GETPATH, real) != 0) {
                errno = ENOENT;
                return -1;
            }
            return open(real, flags, mode);
        }
        size_t length = strlen(path);
        if (length > 5 && strcmp(path + length - 5, "/stat") == 0) {
            return stat_descriptor(path);
        }
        errno = ENOENT;
        return -1;
    }
    return open(path, flags, mode);
}

FILE *pamc_compat_fopen(const char *path, const char *mode)
{
    char plain[16];
    size_t used = 0;
    bool cloexec = false;
    for (const char *m = mode; *m != '\0' && used + 1 < sizeof plain; m++) {
        if (*m == 'e') {
            cloexec = true;
        } else {
            plain[used++] = *m;
        }
    }
    plain[used] = '\0';
    if (path != NULL && strncmp(path, "/proc/", 6) == 0) {
        char text[256];
        uint64_t virtual_bytes;
        uint64_t resident = resident_bytes(&virtual_bytes);
        if (proc_self(path, "status")) {
            snprintf(text, sizeof text, "Name:\tpam\nPid:\t%d\nVmRSS:\t%llu kB\nThreads:\t%d\n", (int) getpid(),
                     (unsigned long long) (resident / 1024), thread_count());
        } else if (proc_self(path, "statm")) {
            snprintf(text, sizeof text, "%llu %llu 0 0 0 0 0\n", (unsigned long long) (virtual_bytes / 4096),
                     (unsigned long long) (resident / 4096));
        } else {
            int fd = pamc_compat_open(path, O_RDONLY);
            if (fd < 0) {
                return NULL;
            }
            FILE *file = fdopen(fd, "r");
            if (file == NULL) {
                close(fd);
            }
            return file;
        }
        int fd = text_descriptor(text);
        if (fd < 0) {
            return NULL;
        }
        FILE *file = fdopen(fd, "r");
        if (file == NULL) {
            close(fd);
        }
        return file;
    }
    FILE *file = fopen(path, plain);
    if (file != NULL && cloexec) {
        set_cloexec(fileno(file), true);
    }
    return file;
}

DIR *pamc_compat_opendir(const char *path)
{
    if (path != NULL && (strcmp(path, "/proc/self/fd") == 0 || strcmp(path, "/proc/self/fd/") == 0)) {
        return opendir("/dev/fd");
    }
    return opendir(path);
}

ssize_t pamc_compat_readlink(const char *path, char *buffer, size_t size)
{
    if (path != NULL && (strcmp(path, "/proc/self/exe") == 0 || proc_self(path, "exe"))) {
        char raw[PATH_MAX];
        uint32_t raw_size = sizeof raw;
        char resolved[PATH_MAX];
        if (_NSGetExecutablePath(raw, &raw_size) != 0 || realpath(raw, resolved) == NULL) {
            errno = ENOENT;
            return -1;
        }
        size_t length = strlen(resolved);
        if (length > size) {
            length = size;
        }
        memcpy(buffer, resolved, length);
        return (ssize_t) length;
    }
    return readlink(path, buffer, size);
}

/* ---- syscall(2), randomness, threads, condition variables ---------------- */

long pamc_compat_syscall(long number, ...)
{
    (void) number;
    /* SYS_pidfd_open and anything else: callers have fallbacks */
    errno = ENOSYS;
    return -1;
}

ssize_t getrandom(void *buffer, size_t length, unsigned flags)
{
    (void) flags;
    unsigned char *out = buffer;
    size_t done = 0;
    while (done < length) {
        size_t chunk = length - done > 256 ? 256 : length - done;
        if (getentropy(out + done, chunk) != 0) {
            return done > 0 ? (ssize_t) done : -1;
        }
        done += chunk;
    }
    return (ssize_t) length;
}

int pamc_compat_condattr_setclock(pthread_condattr_t *attributes, clockid_t clock)
{
    (void) attributes;
    (void) clock;
    return 0;
}

/* Async-signal-safe (runs between fork and exec): no allocation. */
int execvpe(const char *file, char *const argv[], char *const envp[])
{
    if (file == NULL || file[0] == '\0') {
        errno = ENOENT;
        return -1;
    }
    if (strchr(file, '/') != NULL) {
        return execve(file, argv, envp);
    }
    const char *search = getenv("PATH");
    if (search == NULL) {
        search = "/usr/bin:/bin";
    }
    size_t file_length = strlen(file);
    int failure = ENOENT;
    for (const char *start = search;; ) {
        const char *end = strchr(start, ':');
        size_t length = end != NULL ? (size_t) (end - start) : strlen(start);
        char path[PATH_MAX];
        if (length + 1 + file_length < sizeof path) {
            if (length == 0) {
                path[0] = '.';
                length = 1;
            } else {
                memcpy(path, start, length);
            }
            path[length] = '/';
            memcpy(path + length + 1, file, file_length + 1);
            execve(path, argv, envp);
            if (errno == EACCES) {
                failure = EACCES;
            } else if (errno != ENOENT && errno != ENOTDIR) {
                failure = errno;
                break;
            }
        }
        if (end == NULL) {
            break;
        }
        start = end + 1;
    }
    errno = failure;
    return -1;
}

int pamc_compat_cond_timedwait(pthread_cond_t *cond, pthread_mutex_t *mutex, const struct timespec *deadline)
{
    struct timespec now;
    clock_gettime(CLOCK_MONOTONIC, &now);
    struct timespec relative = {deadline->tv_sec - now.tv_sec, deadline->tv_nsec - now.tv_nsec};
    if (relative.tv_nsec < 0) {
        relative.tv_sec--;
        relative.tv_nsec += 1000000000L;
    }
    if (relative.tv_sec < 0) {
        relative.tv_sec = 0;
        relative.tv_nsec = 0;
    }
    return pthread_cond_timedwait_relative_np(cond, mutex, &relative);
}

/* ---- memfd_create --------------------------------------------------------- */

int memfd_create(const char *name, unsigned flags)
{
    (void) name;
    static atomic_uint counter;
    for (int attempt = 0; attempt < 16; attempt++) {
        uint32_t nonce;
        arc4random_buf(&nonce, sizeof nonce);
        char object[32]; /* PSHMNAMLEN is 31 */
        snprintf(object, sizeof object, "/pam.%d.%u.%08x", (int) getpid() % 10000000,
                 atomic_fetch_add(&counter, 1) % 100000, nonce);
        int fd = shm_open(object, O_RDWR | O_CREAT | O_EXCL, 0600);
        if (fd < 0) {
            if (errno == EEXIST) {
                continue;
            }
            return -1;
        }
        shm_unlink(object);
        set_cloexec(fd, (flags & MFD_CLOEXEC) != 0);
        return fd;
    }
    errno = EEXIST;
    return -1;
}

/* ---- eventfd -------------------------------------------------------------- */

static int loopback_event_socket(void)
{
    int fd = socket(AF_INET, SOCK_DGRAM, 0);
    if (fd < 0) {
        return -1;
    }
    struct sockaddr_in address = {.sin_family = AF_INET, .sin_addr.s_addr = htonl(INADDR_LOOPBACK)};
    socklen_t length = sizeof address;
    if (bind(fd, (struct sockaddr *) &address, sizeof address) != 0
        || getsockname(fd, (struct sockaddr *) &address, &length) != 0
        || connect(fd, (struct sockaddr *) &address, sizeof address) != 0) {
        close(fd);
        return -1;
    }
    return fd;
}

int eventfd(unsigned initval, int flags)
{
    static atomic_uint counter;
    int fd = -1;
    char directory[SUN_PATH_SIZE];
    if (private_directory(directory, sizeof directory)) {
        char path[sizeof directory + 64];
        uint32_t nonce;
        arc4random_buf(&nonce, sizeof nonce);
        snprintf(path, sizeof path, "%s/efd.%d.%u.%08x", directory, (int) getpid(), atomic_fetch_add(&counter, 1), nonce);
        if (mkfifo(path, 0600) == 0) {
            /* a FIFO opened read-write is its own reader and writer */
            fd = open(path, O_RDWR | O_NONBLOCK);
            unlink(path);
        }
    }
    if (fd < 0) {
        fd = loopback_event_socket();
        if (fd < 0) {
            return -1;
        }
    }
    set_nonblock(fd, true);
    if (initval > 0) {
        uint64_t value = initval;
        ssize_t ignored = write(fd, &value, sizeof value);
        (void) ignored;
    }
    if (!(flags & EFD_NONBLOCK)) {
        set_nonblock(fd, false);
    }
    set_cloexec(fd, (flags & EFD_CLOEXEC) != 0);
    return fd;
}

/* ---- signalfd ------------------------------------------------------------- */

static struct {
    _Atomic pid_t owner;
    _Atomic int write_fd;
} signal_sinks[NSIG];

static void signal_sink(int number, siginfo_t *info, void *context)
{
    (void) context;
    int saved = errno;
    if (number > 0 && number < NSIG && atomic_load(&signal_sinks[number].owner) == getpid()) {
        struct signalfd_siginfo record;
        memset(&record, 0, sizeof record);
        record.ssi_signo = (uint32_t) number;
        if (info != NULL) {
            record.ssi_code = info->si_code;
            record.ssi_pid = (uint32_t) info->si_pid;
            record.ssi_uid = (uint32_t) info->si_uid;
            record.ssi_status = info->si_status;
        }
        ssize_t ignored = write(atomic_load(&signal_sinks[number].write_fd), &record, sizeof record);
        (void) ignored;
    } else if (number != SIGCHLD && number != SIGURG && number != SIGWINCH && number != SIGCONT && number != SIGINFO) {
        /* a forked child that kept the handler: the default action */
        signal(number, SIG_DFL);
        sigset_t one;
        sigemptyset(&one);
        sigaddset(&one, number);
        pthread_sigmask(SIG_UNBLOCK, &one, NULL);
        raise(number);
    }
    errno = saved;
}

int signalfd(int fd, const sigset_t *mask, int flags)
{
    if (fd != -1 || mask == NULL) {
        errno = EINVAL;
        return -1;
    }
    /* a socket pair, not a pipe: with SO_NOSIGPIPE a handler that runs after
     * the descriptor was closed gets EPIPE instead of raising SIGPIPE */
    int fds[2];
    if (socketpair(AF_UNIX, SOCK_STREAM, 0, fds) != 0) {
        return -1;
    }
    socket_defaults(fds[0], 0);
    socket_defaults(fds[1], SOCK_NONBLOCK | SOCK_CLOEXEC);
    shutdown(fds[0], SHUT_WR);
    shutdown(fds[1], SHUT_RD);
    set_cloexec(fds[0], (flags & SFD_CLOEXEC) != 0);
    set_nonblock(fds[0], (flags & SFD_NONBLOCK) != 0);
    struct sigaction action;
    memset(&action, 0, sizeof action);
    action.sa_sigaction = signal_sink;
    action.sa_flags = SA_SIGINFO | SA_RESTART;
    sigfillset(&action.sa_mask);
    for (int number = 1; number < NSIG; number++) {
        if (number == SIGKILL || number == SIGSTOP || sigismember(mask, number) != 1) {
            continue;
        }
        atomic_store(&signal_sinks[number].write_fd, fds[1]);
        atomic_store(&signal_sinks[number].owner, getpid());
        sigaction(number, &action, NULL);
    }
    pthread_sigmask(SIG_UNBLOCK, mask, NULL);
    return fds[0];
}

/* ---- startup -------------------------------------------------------------- */

/* pam forks without exec (the zygote, its workers). libphp brings in
 * Foundation through system libraries, and the Objective-C runtime aborts a
 * child forked while any +initialize ran on another thread. The runtime reads
 * OBJC_DISABLE_INITIALIZE_FORK_SAFETY once, when it initializes (before
 * main), so the first start re-executes itself once with it set, marked by
 * PAMC_OBJC_REEXEC; the re-executed process then removes both again, so
 * programs pam or the application start see the caller's environment
 * unchanged. pam runs no Objective-C code. */
#define OBJC_FORK_SAFETY "OBJC_DISABLE_INITIALIZE_FORK_SAFETY"
#define OBJC_REEXEC_MARK "PAMC_OBJC_REEXEC"

void pamc_compat_startup(char **argv)
{
    /* macOS starts processes with 256 descriptors (Linux: 1024), too few for
     * a server; raise the soft limit to what the kernel allows a process, as
     * the Go runtime does */
    struct rlimit limit;
    int per_process = 0;
    size_t length = sizeof per_process;
    if (getrlimit(RLIMIT_NOFILE, &limit) == 0
        && sysctlbyname("kern.maxfilesperproc", &per_process, &length, NULL, 0) == 0 && per_process > 0) {
        rlim_t target = limit.rlim_max < (rlim_t) per_process ? limit.rlim_max : (rlim_t) per_process;
        if (limit.rlim_cur < target) {
            limit.rlim_cur = target;
            setrlimit(RLIMIT_NOFILE, &limit);
        }
    }
    if (getenv(OBJC_REEXEC_MARK) != NULL) {
        /* the runtime has read the switch already: hide it from children */
        unsetenv(OBJC_REEXEC_MARK);
        unsetenv(OBJC_FORK_SAFETY);
        return;
    }
    if (getenv(OBJC_FORK_SAFETY) != NULL) {
        return; /* the caller's own setting, left as it is */
    }
    setenv(OBJC_FORK_SAFETY, "YES", 1);
    setenv(OBJC_REEXEC_MARK, "1", 1);
    char path[PATH_MAX];
    uint32_t size = sizeof path;
    if (_NSGetExecutablePath(path, &size) == 0) {
        execv(path, argv);
    }
    /* exec failed: run on; only forking without exec is affected */
    unsetenv(OBJC_REEXEC_MARK);
    unsetenv(OBJC_FORK_SAFETY);
}

/* ---- prctl ---------------------------------------------------------------- */

typedef struct death_watch {
    pid_t parent;
    int signal_number;
} death_watch;

/* kqueues of this process's parent watchers (kqueues are not inherited by
 * fork, so an entry counts only in the process that made it) */
#define WATCH_SLOTS 8
static _Atomic int watch_kq[WATCH_SLOTS] = {-1, -1, -1, -1, -1, -1, -1, -1};
static _Atomic int watch_kq_owner[WATCH_SLOTS];

static void watch_kq_track(int kq, bool add)
{
    for (int i = 0; i < WATCH_SLOTS; i++) {
        if (add) {
            int expected = -1;
            if (atomic_load(&watch_kq_owner[i]) != (int) getpid()) {
                atomic_store(&watch_kq[i], -1);
            }
            if (atomic_compare_exchange_strong(&watch_kq[i], &expected, kq)) {
                atomic_store(&watch_kq_owner[i], (int) getpid());
                return;
            }
        } else if (atomic_load(&watch_kq[i]) == kq && atomic_load(&watch_kq_owner[i]) == (int) getpid()) {
            atomic_store(&watch_kq[i], -1);
            return;
        }
    }
}

bool pamc_compat_internal_fd(int fd)
{
    for (int i = 0; i < WATCH_SLOTS; i++) {
        if (atomic_load(&watch_kq[i]) == fd && atomic_load(&watch_kq_owner[i]) == (int) getpid()) {
            return true;
        }
    }
    for (int number = 1; number < NSIG; number++) {
        if (atomic_load(&signal_sinks[number].write_fd) == fd && atomic_load(&signal_sinks[number].owner) != 0) {
            return true;
        }
    }
    return false;
}

static void *watch_parent(void *argument)
{
    death_watch watch = *(death_watch *) argument;
    free(argument);
    int kq = kqueue();
    if (kq >= 0) {
        watch_kq_track(kq, true);
    }
    struct kevent change;
    EV_SET(&change, watch.parent, EVFILT_PROC, EV_ADD | EV_ONESHOT, NOTE_EXIT, 0, NULL);
    struct kevent event;
    if (kq < 0 || kevent(kq, &change, 1, NULL, 0, NULL) != 0) {
        if (errno == ESRCH || getppid() != watch.parent) {
            kill(getpid(), watch.signal_number);
        }
        if (kq >= 0) {
            watch_kq_track(kq, false);
            close(kq);
        }
        atomic_fetch_sub(&helper_threads, 1);
        return NULL;
    }
    int ready;
    while ((ready = kevent(kq, NULL, 0, &event, 1, NULL)) < 0 && errno == EINTR) {
    }
    if (ready < 0) {
        /* the kqueue was closed under us (a descriptor sweep): fall back to
         * polling the parent, which is all NOTE_EXIT would tell */
        while (getppid() == watch.parent) {
            usleep(250 * 1000);
        }
    }
    kill(getpid(), watch.signal_number);
    watch_kq_track(kq, false);
    close(kq);
    atomic_fetch_sub(&helper_threads, 1);
    return NULL;
}

int prctl(int option, ...)
{
    va_list arguments;
    va_start(arguments, option);
    unsigned long value = va_arg(arguments, unsigned long);
    va_end(arguments);
    if (option == PR_SET_PDEATHSIG) {
        if (value == 0) {
            return 0;
        }
        if (value >= NSIG) {
            errno = EINVAL;
            return -1;
        }
        death_watch *watch = malloc(sizeof *watch);
        if (watch == NULL) {
            return -1;
        }
        watch->parent = getppid();
        watch->signal_number = (int) value;
        if (atomic_load(&helper_owner) != (int) getpid()) {
            atomic_store(&helper_owner, (int) getpid());
            atomic_store(&helper_threads, 0);
        }
        atomic_fetch_add(&helper_threads, 1);
        pthread_attr_t attributes;
        pthread_attr_init(&attributes);
        pthread_attr_setdetachstate(&attributes, PTHREAD_CREATE_DETACHED);
        pthread_attr_setstacksize(&attributes, 64 * 1024);
        pthread_t thread;
        int failed = pthread_create(&thread, &attributes, watch_parent, watch);
        pthread_attr_destroy(&attributes);
        if (failed != 0) {
            atomic_fetch_sub(&helper_threads, 1);
            free(watch);
            errno = failed;
            return -1;
        }
        return 0;
    }
    if (option == PR_SET_NAME) {
        pthread_setname_np((const char *) value);
        return 0;
    }
    errno = EINVAL;
    return -1;
}

/* ---- epoll on kqueue ------------------------------------------------------ */

typedef struct ep_entry {
    bool used;
    uint32_t events;  /* requested epoll events (0: disarmed oneshot) */
    bool has_read, has_write;
    uint64_t data;
} ep_entry;

typedef struct ep_instance {
    pthread_mutex_t lock;
    ep_entry *entries;
    size_t capacity;
} ep_instance;

static pthread_mutex_t instances_lock = PTHREAD_MUTEX_INITIALIZER;
static ep_instance **instances;
static size_t instances_capacity;

static ep_instance *instance_for(int epfd)
{
    pthread_mutex_lock(&instances_lock);
    ep_instance *instance = epfd >= 0 && (size_t) epfd < instances_capacity ? instances[epfd] : NULL;
    pthread_mutex_unlock(&instances_lock);
    if (instance == NULL) {
        errno = EBADF;
    }
    return instance;
}

int epoll_create1(int flags)
{
    int kq = kqueue();
    if (kq < 0) {
        return -1;
    }
    set_cloexec(kq, (flags & EPOLL_CLOEXEC) != 0);
    ep_instance *instance = calloc(1, sizeof *instance);
    if (instance == NULL) {
        close(kq);
        errno = ENOMEM;
        return -1;
    }
    pthread_mutex_init(&instance->lock, NULL);
    pthread_mutex_lock(&instances_lock);
    if ((size_t) kq >= instances_capacity) {
        size_t next = instances_capacity == 0 ? 256 : instances_capacity;
        while (next <= (size_t) kq) {
            next *= 2;
        }
        ep_instance **grown = realloc(instances, next * sizeof *grown);
        if (grown == NULL) {
            pthread_mutex_unlock(&instances_lock);
            free(instance);
            close(kq);
            errno = ENOMEM;
            return -1;
        }
        memset(grown + instances_capacity, 0, (next - instances_capacity) * sizeof *grown);
        instances = grown;
        instances_capacity = next;
    }
    ep_instance *old = instances[kq]; /* a closed epoll whose number came back */
    instances[kq] = instance;
    pthread_mutex_unlock(&instances_lock);
    if (old != NULL) {
        free(old->entries);
        free(old);
    }
    return kq;
}

static ep_entry *entry_for(ep_instance *instance, int fd, bool grow)
{
    if (fd < 0) {
        return NULL;
    }
    if ((size_t) fd >= instance->capacity) {
        if (!grow) {
            return NULL;
        }
        size_t next = instance->capacity == 0 ? 64 : instance->capacity;
        while (next <= (size_t) fd) {
            next *= 2;
        }
        ep_entry *grown = realloc(instance->entries, next * sizeof *grown);
        if (grown == NULL) {
            return NULL;
        }
        memset(grown + instance->capacity, 0, (next - instance->capacity) * sizeof *grown);
        instance->entries = grown;
        instance->capacity = next;
    }
    return &instance->entries[fd];
}

/* Applies `events` to the kqueue filters of fd; 0 or -1 (errno). */
static int apply_filters(int kq, int fd, ep_entry *entry, uint32_t events)
{
    struct kevent changes[2], results[2];
    int count = 0;
    bool want_read = (events & (EPOLLIN | EPOLLRDHUP | EPOLLPRI)) != 0;
    bool want_write = (events & EPOLLOUT) != 0;
    unsigned short mode = (events & EPOLLET ? EV_CLEAR : 0) | (events & EPOLLONESHOT ? EV_ONESHOT : 0);
    void *udata = (void *) (intptr_t) fd;
    if (want_read) {
        EV_SET(&changes[count++], fd, EVFILT_READ, EV_ADD | EV_ENABLE | EV_RECEIPT | mode, 0, 0, udata);
    } else if (entry->has_read) {
        EV_SET(&changes[count++], fd, EVFILT_READ, EV_DELETE | EV_RECEIPT, 0, 0, udata);
    }
    if (want_write) {
        EV_SET(&changes[count++], fd, EVFILT_WRITE, EV_ADD | EV_ENABLE | EV_RECEIPT | mode, 0, 0, udata);
    } else if (entry->has_write) {
        EV_SET(&changes[count++], fd, EVFILT_WRITE, EV_DELETE | EV_RECEIPT, 0, 0, udata);
    }
    if (count == 0) {
        entry->has_read = entry->has_write = false;
        return 0;
    }
    int got = kevent(kq, changes, count, results, count, NULL);
    if (got < 0) {
        return -1;
    }
    int failure = 0;
    for (int i = 0; i < got; i++) {
        if ((results[i].flags & EV_ERROR) == 0 || results[i].data == 0) {
            continue;
        }
        bool deleting = (results[i].filter == EVFILT_READ && !want_read) || (results[i].filter == EVFILT_WRITE && !want_write);
        if (deleting && results[i].data == ENOENT) {
            continue; /* the descriptor was closed: its filters went with it */
        }
        failure = (int) results[i].data;
    }
    entry->has_read = want_read;
    entry->has_write = want_write;
    if (failure != 0) {
        errno = failure;
        return -1;
    }
    return 0;
}

int epoll_ctl(int epfd, int op, int fd, struct epoll_event *event)
{
    ep_instance *instance = instance_for(epfd);
    if (instance == NULL) {
        return -1;
    }
    if (fd < 0 || fd == epfd) {
        errno = EINVAL;
        return -1;
    }
    pthread_mutex_lock(&instance->lock);
    int rc = 0;
    ep_entry *entry = entry_for(instance, fd, op != EPOLL_CTL_DEL);
    if (entry == NULL) {
        errno = op == EPOLL_CTL_DEL ? ENOENT : ENOMEM;
        rc = -1;
    } else if (op == EPOLL_CTL_DEL) {
        if (!entry->used) {
            errno = ENOENT;
            rc = -1;
        } else {
            apply_filters(epfd, fd, entry, 0);
            memset(entry, 0, sizeof *entry);
        }
    } else if (op == EPOLL_CTL_ADD || op == EPOLL_CTL_MOD) {
        if (event == NULL) {
            errno = EFAULT;
            rc = -1;
        } else if (op == EPOLL_CTL_MOD && !entry->used) {
            errno = ENOENT;
            rc = -1;
        } else {
            /* ADD over a used entry: Linux drops a closed descriptor from the
             * set by itself, here the stale entry is replaced */
            if (!entry->used) {
                entry->has_read = entry->has_write = false;
            }
            if (apply_filters(epfd, fd, entry, event->events) != 0) {
                int saved = errno;
                apply_filters(epfd, fd, entry, 0);
                memset(entry, 0, sizeof *entry);
                errno = saved;
                rc = -1;
            } else {
                entry->used = true;
                entry->events = event->events;
                entry->data = event->data.u64;
            }
        }
    } else {
        errno = EINVAL;
        rc = -1;
    }
    pthread_mutex_unlock(&instance->lock);
    return rc;
}

int epoll_wait(int epfd, struct epoll_event *events, int maxevents, int timeout)
{
    ep_instance *instance = instance_for(epfd);
    if (instance == NULL) {
        return -1;
    }
    if (maxevents <= 0) {
        errno = EINVAL;
        return -1;
    }
    struct kevent raw[256];
    int capacity = maxevents < 256 ? maxevents : 256;
    struct timespec wait = {timeout / 1000, (long) (timeout % 1000) * 1000000L};
    int got = kevent(epfd, NULL, 0, raw, capacity, timeout < 0 ? NULL : &wait);
    if (got <= 0) {
        return got;
    }
    pthread_mutex_lock(&instance->lock);
    int count = 0;
    int out_fd[256];
    uint32_t out_mask[256];
    for (int i = 0; i < got; i++) {
        int fd = (int) raw[i].ident;
        int slot = -1;
        for (int j = 0; j < count; j++) {
            if (out_fd[j] == fd) {
                slot = j; /* the other filter of a descriptor already reported */
                break;
            }
        }
        ep_entry *entry = entry_for(instance, fd, false);
        uint32_t mask;
        if (slot >= 0) {
            mask = out_mask[slot];
        } else if (entry == NULL || !entry->used || entry->events == 0) {
            continue; /* deleted or disarmed since the kernel queued it */
        } else {
            mask = entry->events;
        }
        uint32_t bits = 0;
        if (raw[i].flags & EV_ERROR) {
            bits |= EPOLLERR;
        } else if (raw[i].filter == EVFILT_READ) {
            if (mask & (EPOLLIN | EPOLLPRI)) {
                bits |= EPOLLIN;
            }
            if (raw[i].flags & EV_EOF) {
                bits |= EPOLLRDHUP | (raw[i].fflags != 0 ? EPOLLERR : 0u);
            }
        } else if (raw[i].filter == EVFILT_WRITE) {
            bits |= EPOLLOUT;
            if (raw[i].flags & EV_EOF) {
                bits |= EPOLLHUP | (raw[i].fflags != 0 ? EPOLLERR : 0u);
            }
        }
        bits &= mask | EPOLLERR | EPOLLHUP;
        if (bits == 0) {
            continue;
        }
        if (slot >= 0) {
            events[slot].events |= bits;
            continue;
        }
        if (count == maxevents) {
            break;
        }
        events[count].events = bits;
        events[count].data.u64 = entry->data;
        out_fd[count] = fd;
        out_mask[count] = mask;
        count++;
        if (mask & EPOLLONESHOT) {
            /* EPOLLONESHOT disarms the whole descriptor until EPOLL_CTL_MOD */
            apply_filters(epfd, fd, entry, 0);
            entry->events = 0;
        }
    }
    pthread_mutex_unlock(&instance->lock);
    return count; /* 0 when every queued event was stale: a spurious timeout */
}

/* ---- io_uring: not on Darwin (pamc_loop_init keeps epoll) ----------------- */

int pamc_uring_init(void)
{
    errno = ENOSYS;
    return -1;
}

void pamc_uring_destroy(void)
{
}

int pamc_uring_watch_set(pamc_watch *watch, uint32_t interest)
{
    (void) watch;
    (void) interest;
    errno = ENOSYS;
    return -1;
}

void pamc_uring_watch_stop(pamc_watch *watch)
{
    (void) watch;
}

int pamc_uring_wait(int timeout_ms)
{
    (void) timeout_ms;
    errno = ENOSYS;
    return -1;
}

#endif /* __APPLE__ */
