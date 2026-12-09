/* signalfd on SA_SIGINFO handlers and a pipe (macOS): see c/src/darwin/compat.h. */
#ifndef PAMC_DARWIN_SYS_SIGNALFD_H
#define PAMC_DARWIN_SYS_SIGNALFD_H

#include <signal.h>
#include <stdint.h>

#define SFD_CLOEXEC 0x80000
#define SFD_NONBLOCK 0x800

struct signalfd_siginfo {
    uint32_t ssi_signo;
    int32_t ssi_errno;
    int32_t ssi_code;
    uint32_t ssi_pid;
    uint32_t ssi_uid;
    int32_t ssi_fd;
    uint32_t ssi_tid;
    uint32_t ssi_band;
    uint32_t ssi_overrun;
    uint32_t ssi_trapno;
    int32_t ssi_status;
    int32_t ssi_int;
    uint64_t ssi_ptr;
    uint64_t ssi_utime;
    uint64_t ssi_stime;
    uint64_t ssi_addr;
    uint8_t pad[48];
};

/* Unlike Linux, the signals in `mask` are unblocked in the calling thread:
 * their handlers write into the returned descriptor. */
int signalfd(int fd, const sigset_t *mask, int flags);

#endif
