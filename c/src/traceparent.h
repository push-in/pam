/*
 * W3C Trace Context `traceparent` of a request (https://www.w3.org/TR/trace-context-2/).
 *
 * A valid incoming traceparent is continued: same trace-id and flags, a new
 * random parent-id (the server's span). Anything else starts a new trace with
 * a random trace-id and parent-id and the flags `03` (sampled + random: all
 * 56 low bits of the trace-id are random, which ratio samplers rely on).
 * The bytes come from getrandom(); there is no clock, pid or counter in an id,
 * and no per-process pool a forked worker could inherit.
 *
 * The sampled flag (bit 0) is the head sampler's decision, configured from
 * OpenTelemetry's OTEL_TRACES_SAMPLER and OTEL_TRACES_SAMPLER_ARG
 * (https://opentelemetry.io/docs/specs/otel/trace/sdk/#built-in-samplers):
 * always_on, always_off, traceidratio and parentbased_{always_on,always_off,
 * traceidratio}. A parent-based sampler follows the flag of a traceparent it
 * continues and applies its root sampler to a new trace; traceidratio samples
 * the traces whose 56 low trace-id bits are at least (1 - ratio) * 2^56, the
 * spec's TraceIdRatioBased threshold. Without the variables the sampler is
 * parentbased_always_on, the spec's default. Other flag bits than sampled and
 * random are not propagated (W3C: reserved, set to zero).
 */
#ifndef PAMC_TRACEPARENT_H
#define PAMC_TRACEPARENT_H

#include <stdbool.h>
#include <stddef.h>

/* "00-" + 32 + "-" + 16 + "-" + 2 */
#define PAMC_TRACEPARENT_LENGTH 55

/* Sets the head sampler from the values of OTEL_TRACES_SAMPLER and
 * OTEL_TRACES_SAMPLER_ARG (NULL or "" for unset; the sampler's name is matched
 * without regard to case). Called once at startup, before requests and
 * workers: the setting is process-wide. Returns NULL, or a message for the
 * log when a value is invalid: an unknown sampler falls back to
 * parentbased_always_on, and a ratio that is not a number from 0 to 1 to 1.0
 * (the spec's defaults). */
const char *pamc_trace_sampler_configure(const char *sampler, const char *arg);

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
