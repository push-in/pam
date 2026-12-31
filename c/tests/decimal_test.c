/* Unit tests of the snprintf-free decimal formatting (c/src/decimal.h). Run: make edge-test */
#include <inttypes.h>
#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#include "decimal.h"

#define CHECK(condition)                                                                                               \
    do {                                                                                                               \
        if (!(condition)) {                                                                                            \
            fprintf(stderr, "%s:%d: check failed: %s\n", __FILE__, __LINE__, #condition);                             \
            exit(1);                                                                                                   \
        }                                                                                                              \
    } while (0)

/* The canary after the digits proves nothing is written past the returned length. */
static void check_u64(uint64_t v)
{
    char expected[32];
    char out[PAMC_DECIMAL_MAX + 1];
    int expected_length = snprintf(expected, sizeof expected, "%" PRIu64, v);
    memset(out, '#', sizeof out);
    size_t length = pamc_decimal_u64(out, v);
    CHECK(length == (size_t) expected_length);
    CHECK(memcmp(out, expected, length) == 0);
    CHECK(length == sizeof out || out[length] == '#');
}

static void check_i64(int64_t v)
{
    char expected[32];
    char out[PAMC_DECIMAL_MAX + 1];
    int expected_length = snprintf(expected, sizeof expected, "%" PRId64, v);
    memset(out, '#', sizeof out);
    size_t length = pamc_decimal_i64(out, v);
    CHECK(length == (size_t) expected_length);
    CHECK(memcmp(out, expected, length) == 0);
    CHECK(length == sizeof out || out[length] == '#');
}

static void check_milli(uint64_t micros)
{
    char expected[48];
    char out[PAMC_DECIMAL_MAX + 5];
    int expected_length = snprintf(expected, sizeof expected, "%.3f", (double) micros / 1000.0);
    memset(out, '#', sizeof out);
    size_t length = pamc_decimal_milli(out, micros);
    if (length != (size_t) expected_length || memcmp(out, expected, length) != 0) {
        fprintf(stderr, "milli %" PRIu64 ": %.*s, printf %s\n", micros, (int) length, out, expected);
        exit(1);
    }
    CHECK(length == sizeof out || out[length] == '#');
}

/* xorshift64*: reproducible values spread over every digit count */
static uint64_t next_random(uint64_t *state)
{
    *state ^= *state >> 12;
    *state ^= *state << 25;
    *state ^= *state >> 27;
    return *state * 2685821657736338717ULL;
}

int main(void)
{
    static const uint64_t edges[] = {0, 1, 9, 10, 99, 100, 101, 199, 200, 204, 304, 999, 1000, 9999, 65535,
                                     4294967295ULL, 4294967296ULL, 999999999999999999ULL, 1000000000000000000ULL,
                                     9999999999999999999ULL, 10000000000000000000ULL, (uint64_t) INT64_MAX,
                                     (uint64_t) INT64_MAX + 1, SIZE_MAX, UINT64_MAX - 1, UINT64_MAX};
    for (size_t i = 0; i < sizeof edges / sizeof edges[0]; i++) {
        check_u64(edges[i]);
    }
    /* every power of ten and its neighbours: each digit count's first and last value */
    for (uint64_t p = 1; p <= UINT64_MAX / 10; p *= 10) {
        check_u64(p - 1);
        check_u64(p);
        check_u64(p * 10 - 1);
    }
    CHECK(pamc_decimal_u64((char[PAMC_DECIMAL_MAX]) {0}, UINT64_MAX) == PAMC_DECIMAL_MAX);

    static const int64_t signed_edges[] = {0,   1,    -1,   9,      -9,      10,       -10,       99,   100,
                                           599, 999,  1000, -1000,  INT32_MAX, INT32_MIN, INT64_MAX, INT64_MIN,
                                           INT64_MIN + 1};
    for (size_t i = 0; i < sizeof signed_edges / sizeof signed_edges[0]; i++) {
        check_i64(signed_edges[i]);
    }
    CHECK(pamc_decimal_i64((char[PAMC_DECIMAL_MAX]) {0}, INT64_MIN) == PAMC_DECIMAL_MAX);

    uint64_t state = 0x9e3779b97f4a7c15ULL;
    for (int i = 0; i < 1000000; i++) {
        uint64_t v = next_random(&state) >> (next_random(&state) % 64);
        check_u64(v);
        check_i64((int64_t) v);
    }
    /* Server-Timing durations: every value up to 2 s, then spread up to 2^40 */
    for (uint64_t micros = 0; micros <= 2000000; micros++) {
        check_milli(micros);
    }
    for (int i = 0; i < 1000000; i++) {
        check_milli(next_random(&state) >> (24 + next_random(&state) % 40));
    }
    check_milli((1ULL << 40) - 1);
    CHECK(pamc_decimal_milli((char[PAMC_DECIMAL_MAX + 4]) {0}, UINT64_MAX) == 21); /* 18446744073709551.615 */
    puts("decimal_test: ok");
    return 0;
}
