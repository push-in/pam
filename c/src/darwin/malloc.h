/* malloc_trim on the default zone's pressure relief (macOS). */
#ifndef PAMC_DARWIN_MALLOC_H
#define PAMC_DARWIN_MALLOC_H

#include <malloc/malloc.h>

static inline int malloc_trim(size_t pad)
{
    (void) pad;
    return malloc_zone_pressure_relief(NULL, 0) > 0;
}

#endif
