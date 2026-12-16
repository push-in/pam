/* W3C traceparent of a request (see traceparent.h). */
#define _GNU_SOURCE
#include <stdint.h>
#include <stdio.h>
#include <string.h>
#include <strings.h>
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

/* ---- head sampler ---- */

enum sampler_root { SAMPLE_ALL, SAMPLE_NONE, SAMPLE_RATIO };

#define RATIO_SPACE (UINT64_C(1) << 56)

static struct {
    enum sampler_root root;
    bool parent_based;
    uint64_t threshold; /* SAMPLE_RATIO: sampled when the 56 low trace-id bits are >= this */
} sampler = {SAMPLE_ALL, true, 0};

/* A ratio written as digits with an optional fraction ("1", "0.25", ".5"),
 * read without strtod() so the process locale cannot change it. */
static bool parse_ratio(const char *text, double *ratio)
{
    double value = 0, scale = 1;
    bool digits = false, fraction = false;
    for (const char *c = text; *c != '\0'; c++) {
        if (*c >= '0' && *c <= '9') {
            digits = true;
            if (fraction) {
                scale /= 10;
                value += (*c - '0') * scale;
            } else {
                value = value * 10 + (*c - '0');
            }
        } else if (*c == '.' && !fraction) {
            fraction = true;
        } else {
            return false;
        }
        if (value > 1) {
            return false;
        }
    }
    if (!digits) {
        return false;
    }
    *ratio = value;
    return true;
}

static uint64_t ratio_threshold(double ratio)
{
    uint64_t sampled = (uint64_t) (ratio * (double) RATIO_SPACE + 0.5);
    return sampled >= RATIO_SPACE ? 0 : RATIO_SPACE - sampled;
}

const char *pamc_trace_sampler_configure(const char *name, const char *arg)
{
    static const struct {
        const char *name;
        enum sampler_root root;
        bool parent_based;
    } known[] = {
        {"always_on", SAMPLE_ALL, false},
        {"always_off", SAMPLE_NONE, false},
        {"traceidratio", SAMPLE_RATIO, false},
        {"parentbased_always_on", SAMPLE_ALL, true},
        {"parentbased_always_off", SAMPLE_NONE, true},
        {"parentbased_traceidratio", SAMPLE_RATIO, true},
    };
    sampler.root = SAMPLE_ALL;
    sampler.parent_based = true;
    sampler.threshold = 0;
    if (name == NULL || name[0] == '\0') {
        return NULL;
    }
    for (size_t i = 0; i < sizeof known / sizeof known[0]; i++) {
        if (strcasecmp(name, known[i].name) == 0) {
            sampler.root = known[i].root;
            sampler.parent_based = known[i].parent_based;
            if (sampler.root != SAMPLE_RATIO || arg == NULL || arg[0] == '\0') {
                return NULL;
            }
            double ratio;
            if (!parse_ratio(arg, &ratio)) {
                return "OTEL_TRACES_SAMPLER_ARG is not a number from 0 to 1; sampling every trace (1.0)";
            }
            sampler.threshold = ratio_threshold(ratio);
            return NULL;
        }
    }
    return "OTEL_TRACES_SAMPLER is not always_on, always_off, traceidratio or parentbased_ with one of those; "
           "using parentbased_always_on";
}

static unsigned hex_digit(char c)
{
    return c <= '9' ? (unsigned) (c - '0') : (unsigned) (c - 'a' + 10);
}

/* The sampled bit for a trace-id (32 lowercase hex digits); incoming_flags < 0 for a new trace. */
static unsigned sampled_bit(const char *trace_id, int incoming_flags)
{
    if (sampler.parent_based && incoming_flags >= 0) {
        return (unsigned) incoming_flags & 1u;
    }
    if (sampler.root == SAMPLE_ALL) {
        return 1;
    }
    if (sampler.root == SAMPLE_NONE) {
        return 0;
    }
    uint64_t low = 0;
    for (size_t i = 32 - 14; i < 32; i++) {
        low = (low << 4) | hex_digit(trace_id[i]);
    }
    return low >= sampler.threshold;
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

    unsigned flags;
    memcpy(out, "00-", 3);
    if (pamc_traceparent_valid(incoming, incoming_length)) {
        int incoming_flags = (int) (hex_digit(incoming[53]) << 4 | hex_digit(incoming[54]));
        memcpy(out + 3, incoming + 3, 32);
        flags = ((unsigned) incoming_flags & 2u) | sampled_bit(out + 3, incoming_flags);
    } else {
        hex(out + 3, trace_id, sizeof trace_id);
        flags = 2u | sampled_bit(out + 3, -1);
    }
    out[35] = '-';
    hex(out + 36, parent_id, sizeof parent_id);
    out[52] = '-';
    unsigned char flag_byte = (unsigned char) flags;
    hex(out + 53, &flag_byte, 1);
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
