/*
 * Decimal integers without snprintf, for the bytes written on every request
 * (status line, content-length, request id). The output matches printf's
 * "%d" and "%llu" and has no terminating NUL.
 */
#ifndef PAMC_DECIMAL_H
#define PAMC_DECIMAL_H

#include <stddef.h>
#include <stdint.h>

/* Room for any uint64_t (18446744073709551615) or a '-' and any int64_t. */
#define PAMC_DECIMAL_MAX 20

/* The digits of v at out; returns how many (1 to 20). */
static inline size_t pamc_decimal_u64(char *out, uint64_t v)
{
    size_t length = 1;
    for (uint64_t rest = v / 10; rest != 0; rest /= 10) {
        length++;
    }
    size_t i = length;
    do {
        out[--i] = (char) ('0' + v % 10);
        v /= 10;
    } while (v != 0);
    return length;
}

/* v at out, with a leading '-' when negative; returns the length (1 to 20). */
static inline size_t pamc_decimal_i64(char *out, int64_t v)
{
    if (v >= 0) {
        return pamc_decimal_u64(out, (uint64_t) v);
    }
    out[0] = '-';
    /* the magnitude in unsigned arithmetic: INT64_MIN has no positive int64_t */
    return 1 + pamc_decimal_u64(out + 1, 0 - (uint64_t) v);
}

#endif
