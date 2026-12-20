/*
 * JSON records that the C runtime writes to stderr itself (the watchdog's
 * php_request_timeout, edge errors and warnings), one line each.
 *
 * A pipe (systemd, Docker, `pam start`'s own log) keeps a write(2) whole only
 * up to PIPE_BUF bytes, and stderr has no buffer: fprintf() split a record in
 * several writes, and the lines of other workers landed in the middle of it
 * (push-in/pam-team#505). A record is formatted on the stack and written with
 * one write(2) of at most PAMC_LOG_LINE_MAX bytes, as the PHP runtime does
 * for its own records (Observability::MAX_RECORD_BYTES).
 */
#ifndef PAMC_LOG_LINE_H
#define PAMC_LOG_LINE_H

#include <stdbool.h>
#include <stddef.h>

/* PIPE_BUF on Linux and macOS, the newline included. */
#define PAMC_LOG_LINE_MAX 4096

/* A field between "event" and "message": a string or an unsigned number. */
typedef struct {
    const char *key; /* a JSON-safe name, written as is */
    const char *text; /* NULL for a number */
    unsigned long long number;
} pamc_log_field;

#define PAMC_LOG_TEXT(k, v) ((pamc_log_field) {.key = (k), .text = (v)})
#define PAMC_LOG_NUMBER(k, v) ((pamc_log_field) {.key = (k), .number = (unsigned long long) (v)})

/*
 * Formats {"level":…,"event":…,<fields>,"message":…}\n into out (cap bytes,
 * at least 64) and returns its length. Strings are escaped; bytes that are
 * not UTF-8 become U+FFFD. A record longer than cap keeps whole fields and
 * cuts the message on a character boundary, then says so with
 * "truncated":true; it is always one line of valid JSON.
 */
size_t pamc_log_line_format(char *out, size_t cap, const char *level, const char *event,
                            const pamc_log_field *fields, size_t count, const char *message);

/* Formats the record and writes it to stderr with one write(2). */
void pamc_log_line(const char *level, const char *event, const pamc_log_field *fields, size_t count,
                   const char *message);

#endif
