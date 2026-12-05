/* eventfd on a FIFO opened read-write (macOS): see c/src/darwin/compat.h.
 * Each write queues 8 bytes; readers drain until EAGAIN, as the core does. */
#ifndef PAMC_DARWIN_SYS_EVENTFD_H
#define PAMC_DARWIN_SYS_EVENTFD_H

#include <fcntl.h>

#define EFD_SEMAPHORE 0x1
#define EFD_CLOEXEC 0x80000
#define EFD_NONBLOCK 0x800

int eventfd(unsigned initval, int flags);

#endif
