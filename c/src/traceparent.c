/* W3C traceparent of a request (see traceparent.h). */
#define _GNU_SOURCE
#include <stdint.h>
#include <stdio.h>
#include <string.h>
#include <sys/random.h>
#include <sys/types.h>

#include "traceparent.h"

static bool lower_hex(const char *value, size_t length)
{
    for (size_t i = 0; i < length; i++) {
        char c = value[i];
        if (!((c >= '0' && c <= '9') || (c >= 'a' && c <= 'f'))) {
            return false;
        }
    }
    return true;
}

static bool all_zero(const char *value, size_t length)
{
    for (size_t i = 0; i < length; i++) {
        if (value[i] != '0') {
            return false;
        }
    }
    return true;
}

bool pamc_traceparent_valid(const char *value, size_t length)
{
    if (value == NULL || length != PAMC_TRACEPARENT_LENGTH || memcmp(value, "00-", 3) != 0 || value[35] != '-'
        || value[52] != '-') {
        return false;
    }
    return lower_hex(value + 3, 32) && lower_hex(value + 36, 16) && lower_hex(value + 53, 2) && !all_zero(value + 3, 32)
        && !all_zero(value + 36, 16);
}

static void hex(char *out, const unsigned char *bytes, size_t count)
{
    static const char digits[] = "0123456789abcdef";
    for (size_t i = 0; i < count; i++) {
        out[2 * i] = digits[bytes[i] >> 4];
        out[2 * i + 1] = digits[bytes[i] & 15];
    }
}

/* An all-zero id is invalid; 2^-64 (parent) or 2^-128 (trace) away, but never emitted. */
static void not_zero(unsigned char *bytes, size_t count)
{
    for (size_t i = 0; i < count; i++) {
        if (bytes[i] != 0) {
            return;
        }
    }
    bytes[count - 1] = 1;
}

bool pamc_traceparent_build(char *out, size_t size, const char *incoming, size_t incoming_length,
                            const unsigned char *random)
{
    if (size <= PAMC_TRACEPARENT_LENGTH || random == NULL) {
        if (size > 0) {
            out[0] = '\0';
        }
        return false;
    }
    unsigned char trace_id[16], parent_id[8];
    memcpy(trace_id, random, sizeof trace_id);
    memcpy(parent_id, random + sizeof trace_id, sizeof parent_id);
    not_zero(trace_id, sizeof trace_id);
    not_zero(parent_id, sizeof parent_id);

    memcpy(out, "00-", 3);
    if (pamc_traceparent_valid(incoming, incoming_length)) {
        memcpy(out + 3, incoming + 3, 32);
        out[35] = '-';
        hex(out + 36, parent_id, sizeof parent_id);
        out[52] = '-';
        memcpy(out + 53, incoming + 53, 2);
    } else {
        hex(out + 3, trace_id, sizeof trace_id);
        out[35] = '-';
        hex(out + 36, parent_id, sizeof parent_id);
        memcpy(out + 52, "-03", 3);
    }
    out[PAMC_TRACEPARENT_LENGTH] = '\0';
    return true;
}

bool pamc_traceparent_make(char *out, size_t size, const char *incoming, size_t incoming_length)
{
    unsigned char random[24];
    if (getrandom(random, sizeof random, GRND_NONBLOCK) != (ssize_t) sizeof random) {
        static int reported;
        if (__atomic_exchange_n(&reported, 1, __ATOMIC_RELAXED) == 0) {
            fprintf(stderr, "pam: no random bytes for trace ids (getrandom failed); requests carry no traceparent\n");
        }
        return pamc_traceparent_build(out, size, incoming, incoming_length, NULL);
    }
    return pamc_traceparent_build(out, size, incoming, incoming_length, random);
}
