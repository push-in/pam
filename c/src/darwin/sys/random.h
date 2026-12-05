/* getrandom on getentropy (macOS). */
#ifndef PAMC_DARWIN_SYS_RANDOM_H
#define PAMC_DARWIN_SYS_RANDOM_H

#include_next <sys/random.h>
#include <sys/types.h>

#define GRND_NONBLOCK 0x1
#define GRND_RANDOM 0x2

ssize_t getrandom(void *buffer, size_t length, unsigned flags);

#endif
