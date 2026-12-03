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

/* syscall(2) numbers the core uses: answered by pamc_compat_syscall. */
#undef SYS_gettid
#define SYS_gettid (-1001)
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

int accept4(int fd, struct sockaddr *address, socklen_t *length, int flags);
int pipe2(int fds[2], int flags);
int dup3(int from, int to, int flags);
int memfd_create(const char *name, unsigned flags);
#define MFD_CLOEXEC 0x0001U
#define MFD_ALLOW_SEALING 0x0002U

#define socket(domain, type, protocol) pamc_compat_socket(domain, type, protocol)
#define socketpair(domain, type, protocol, pair) pamc_compat_socketpair(domain, type, protocol, pair)
#define bind(fd, address, length) pamc_compat_bind(fd, address, length)
#define connect(fd, address, length) pamc_compat_connect(fd, address, length)
#define getsockopt(fd, level, name, value, length) pamc_compat_getsockopt(fd, level, name, value, length)
#define recvmsg(fd, message, flags) pamc_compat_recvmsg(fd, message, flags)
#define open(...) pamc_compat_open(__VA_ARGS__)
#define fopen(path, mode) pamc_compat_fopen(path, mode)
#define opendir(path) pamc_compat_opendir(path)
#define readlink(path, buffer, size) pamc_compat_readlink(path, buffer, size)
#define syscall(...) pamc_compat_syscall(__VA_ARGS__)
/* condition variables keep CLOCK_REALTIME on Darwin: deadlines given against
 * CLOCK_MONOTONIC (the only clock the core sets) are converted */
#define pthread_condattr_setclock(attributes, clock) ((void) (attributes), (void) (clock), 0)
#define pthread_cond_timedwait(cond, mutex, deadline) pamc_compat_cond_timedwait(cond, mutex, deadline)

#endif /* __APPLE__ */
#endif
