/* No inotify on macOS: every call fails with ENOSYS and `pam dev` falls back
 * to polling (c/cli/src/Ops/DevWatcher.php). */
#ifndef PAMC_DARWIN_SYS_INOTIFY_H
#define PAMC_DARWIN_SYS_INOTIFY_H

#include <errno.h>
#include <stdint.h>

#define IN_CLOEXEC 0x80000
#define IN_NONBLOCK 0x800

static inline int inotify_init1(int flags)
{
    (void) flags;
    errno = ENOSYS;
    return -1;
}

static inline int inotify_add_watch(int fd, const char *path, uint32_t mask)
{
    (void) fd;
    (void) path;
    (void) mask;
    errno = ENOSYS;
    return -1;
}

static inline int inotify_rm_watch(int fd, int watch)
{
    (void) fd;
    (void) watch;
    errno = ENOSYS;
    return -1;
}

#endif
