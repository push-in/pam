/*
 * W3C Trace Context `traceparent` of a request (https://www.w3.org/TR/trace-context-2/).
 *
 * A valid incoming traceparent is continued: same trace-id and flags, a new
 * random parent-id (the server's span). Anything else starts a new trace with
 * a random trace-id and parent-id and the flags `03` (sampled + random: all
 * 56 low bits of the trace-id are random, which ratio samplers rely on).
 * The bytes come from getrandom(); there is no clock, pid or counter in an id,
 * and no per-process pool a forked worker could inherit.
 */
#ifndef PAMC_TRACEPARENT_H
#define PAMC_TRACEPARENT_H

#include <stdbool.h>
#include <stddef.h>

/* "00-" + 32 + "-" + 16 + "-" + 2 */
#define PAMC_TRACEPARENT_LENGTH 55

/* True for a traceparent this server continues: version 00, exactly 55
 * bytes, lowercase hex fields, a trace-id and a parent-id that are not all
 * zeros. Other versions (ff is invalid by the spec) start a new trace. */
bool pamc_traceparent_valid(const char *value, size_t length);

/* Writes the request's traceparent into out (size >= 56) and returns true.
 * incoming may be NULL. When the system has no random bytes to give, out is
 * set to "" and false is returned (reported once on stderr): the request
 * then carries no generated traceparent rather than a predictable one. */
bool pamc_traceparent_make(char *out, size_t size, const char *incoming, size_t incoming_length);

/* pamc_traceparent_make() with the random bytes given: random holds 24 bytes
 * (trace-id, then parent-id) or is NULL when none could be read. */
bool pamc_traceparent_build(char *out, size_t size, const char *incoming, size_t incoming_length,
                            const unsigned char *random);

#endif
