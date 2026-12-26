/*
 * macOS portability layer of the C core (built only on Darwin: c/mk/darwin.inc
 * force-includes this header in every translation unit and puts c/src/darwin
 * first on the include path).
 *
 * The core is written against Linux. Instead of #ifdefs in every module, the
 * Linux interfaces it uses are provided here on top of the Darwin ones
 * (implementations in c/src/compat_darwin.c):
 *
 *   epoll            -> kqueue (sys/epoll.h)
 *   eventfd          -> a FIFO opened read-write (sys/eventfd.h)
 *   signalfd         -> SA_SIGINFO handlers writing into a pipe (sys/signalfd.h)
 *   inotify          -> unavailable (ENOSYS): `pam dev` polls instead
 *   prctl            -> PR_SET_PDEATHSIG through a kqueue NOTE_EXIT watcher
 *   memfd_create     -> shm_open + shm_unlink
 *   abstract Unix sockets -> sockets in a private 0700 directory
 *   SOCK_NONBLOCK / SOCK_CLOEXEC / accept4 / pipe2 / dup3 / MSG_CMSG_CLOEXEC
 *   SOCK_SEQPACKET socketpairs -> SOCK_DGRAM pairs (XNU has no Unix SEQPACKET)
 *   SO_PEERCRED / SO_DOMAIN -> getpeereid / getsockname
 *   /proc/self/{exe,fd,status,statm}, /proc/<pid>/stat
 *   getrandom, gettid, sched_getaffinity, malloc_trim, monotonic condvars
 *
 * Linux builds never see any of this.
 */
#ifndef PAMC_DARWIN_COMPAT_H
#define PAMC_DARWIN_COMPAT_H

#ifdef __APPLE__

#ifndef _DARWIN_C_SOURCE
#define _DARWIN_C_SOURCE 1
#endif

/* Every system header whose functions are wrapped below comes first, so the
 * wrapper macros never rewrite a system declaration. */
#include <dirent.h>
#include <errno.h>
#include <fcntl.h>
#include <netinet/in.h>
#include <netinet/tcp.h>
#include <pthread.h>
#include <sched.h>
#include <signal.h>
#include <spawn.h>
#include <stdarg.h>
#include <stdbool.h>
#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/mman.h>
#include <sys/socket.h>
#include <sys/stat.h>
#include <sys/syscall.h>
#include <sys/types.h>
#include <sys/un.h>
#include <time.h>
#include <unistd.h>

/* ---- flags Linux has and Darwin lacks ---- */

#define SOCK_NONBLOCK 0x10000000
#define SOCK_CLOEXEC 0x20000000
#define PAMC_SOCK_FLAGS (SOCK_NONBLOCK | SOCK_CLOEXEC)
#ifndef SOCK_SEQPACKET
#define SOCK_SEQPACKET 5
#endif
#ifndef MSG_NOSIGNAL
#define MSG_NOSIGNAL 0 /* every socket gets SO_NOSIGPIPE, and pam ignores SIGPIPE */
#endif
#define MSG_CMSG_CLOEXEC 0x40000000
#ifndef TCP_DEFER_ACCEPT
#define TCP_DEFER_ACCEPT 0x7f01 /* unknown option: setsockopt fails, which callers ignore */
#endif
#ifndef O_PATH
#define O_PATH 0
#endif
#ifndef O_DIRECT
#define O_DIRECT 0
#endif
#ifndef O_NOATIME
#define O_NOATIME 0
#endif
#ifndef O_LARGEFILE
#define O_LARGEFILE 0
#endif
#ifndef MAP_POPULATE
#define MAP_POPULATE 0
#endif
#ifndef MAP_STACK
#define MAP_STACK 0
#endif
#define SO_PEERCRED 0x7f02
#define SO_DOMAIN 0x7f03

struct ucred {
    pid_t pid;
    uid_t uid;
    gid_t gid;
};

/* syscall(2) numbers the core uses: answered by pamc_compat_syscall.
 * SYS_gettid stays undefined: Darwin's own is another call (per-thread
 * credentials) and its thread ids are no pids that kill() accepts. Shared
 * tables use the process id there (shared.c). */
#undef SYS_gettid
#define SYS_pidfd_open (-1002)

/* ---- CPU affinity (no affinity API: callers fall back to sysconf) ---- */

typedef struct pamc_cpu_set {
    unsigned long bits[16];
} cpu_set_t;
#define CPU_COUNT(set) ((int) 0)
static inline int sched_getaffinity(pid_t pid, size_t size, cpu_set_t *set)
{
    (void) pid;
    (void) size;
    (void) set;
    errno = ENOSYS;
    return -1;
}

/* POSIX.1-2008 timestamp names */
#define st_atim st_atimespec
#define st_mtim st_mtimespec
#define st_ctim st_ctimespec

/* ---- glibc string helpers ---- */

/* glibc's explicit_bzero: a memset the compiler cannot drop (secrets). */
static inline void explicit_bzero(void *buffer, size_t length)
{
    void *(*const volatile wipe)(void *, int, size_t) = memset;
    wipe(buffer, 0, length);
}

/* The message without locale; NULL for an unknown number. */
static inline const char *strerrordesc_np(int error)
{
    const char *text = strerror(error);
    return text == NULL || strncmp(text, "Unknown error", 13) == 0 ? NULL : text;
}

/* "TERM" for SIGTERM; NULL for an unknown number. */
static inline const char *sigabbrev_np(int number)
{
    if (number <= 0 || number >= NSIG) {
        return NULL;
    }
    static char names[NSIG][16];
    if (names[number][0] == '\0') {
        size_t i = 0;
        for (const char *p = sys_signame[number]; *p != '\0' && i + 1 < sizeof names[number]; p++) {
            names[number][i++] = (char) (*p >= 'a' && *p <= 'z' ? *p - 'a' + 'A' : *p);
        }
        names[number][i] = '\0';
    }
    return names[number];
}

/* ---- wrapped functions ---- */

int pamc_compat_socket(int domain, int type, int protocol);
int pamc_compat_socketpair(int domain, int type, int protocol, int pair[2]);
int pamc_compat_bind(int fd, const struct sockaddr *address, socklen_t length);
int pamc_compat_connect(int fd, const struct sockaddr *address, socklen_t length);
int pamc_compat_getsockopt(int fd, int level, int name, void *value, socklen_t *length);
ssize_t pamc_compat_recvmsg(int fd, struct msghdr *message, int flags);
int pamc_compat_open(const char *path, int flags, ...);
FILE *pamc_compat_fopen(const char *path, const char *mode);
DIR *pamc_compat_opendir(const char *path);
ssize_t pamc_compat_readlink(const char *path, char *buffer, size_t size);
long pamc_compat_syscall(long number, ...);
int pamc_compat_cond_timedwait(pthread_cond_t *cond, pthread_mutex_t *mutex, const struct timespec *monotonic_deadline);

/* descriptors the layer itself keeps open (parent watchers, signal sinks):
 * descriptor sweeps must leave them alone */
bool pamc_compat_internal_fd(int fd);
/* first thing in main(): see compat_darwin.c */
void pamc_compat_startup(char **argv);
/* one candidate of the private runtime directory (<base>/pam-<euid>) behind
 * the emulated abstract sockets and eventfds: see compat_darwin.c */
bool pamc_compat_private_directory_in(const char *base, char *out, size_t size);

int accept4(int fd, struct sockaddr *address, socklen_t *length, int flags);
int pipe2(int fds[2], int flags);
int dup3(int from, int to, int flags);
int memfd_create(const char *name, unsigned flags);
/* glibc's execvpe: PATH search of the caller, environment `envp` */
int execvpe(const char *file, char *const argv[], char *const envp[]);
#define MFD_CLOEXEC 0x0001U
#define MFD_ALLOW_SEALING 0x0002U

/* Object-like on purpose: a struct member with one of these names (the
 * pam_pg vtable's ->connect) is renamed consistently in every translation
 * unit instead of being expanded as a call. compat_darwin.c #undefs them. */
#define socket pamc_compat_socket
#define socketpair pamc_compat_socketpair
#define bind pamc_compat_bind
#define connect pamc_compat_connect
#define getsockopt pamc_compat_getsockopt
#define recvmsg pamc_compat_recvmsg
#define open pamc_compat_open
#define fopen pamc_compat_fopen
#define opendir pamc_compat_opendir
#define readlink pamc_compat_readlink
#define syscall pamc_compat_syscall
/* condition variables keep CLOCK_REALTIME on Darwin: deadlines given against
 * CLOCK_MONOTONIC (the only clock the core sets) are converted */
int pamc_compat_condattr_setclock(pthread_condattr_t *attributes, clockid_t clock);
#define pthread_condattr_setclock pamc_compat_condattr_setclock
#define pthread_cond_timedwait pamc_compat_cond_timedwait

#endif /* __APPLE__ */
#endif
