/*
 * Shared pieces of the async native operations (ops.c, ops_process.c,
 * ops_signal.c). Loop thread only unless stated otherwise.
 */
#ifndef PAMC_OPS_INTERNAL_H
#define PAMC_OPS_INTERNAL_H

#include <stdbool.h>
#include <stddef.h>
#include <stdint.h>

#include "request.h"

#define OPS_DNS 3
#define OPS_FILE_READ 4
#define OPS_FILE_WRITE 5
#define OPS_PROCESS 6
#define OPS_SIGNAL 7

/*
 * First member of every pending operation; the request's ops slot points at
 * it. `request` is cleared on cancellation: whatever completes later checks
 * it and never touches a cancelled request.
 */
typedef struct ops_head ops_head;
struct ops_head {
    pamc_request *request;
    void (*cancel)(ops_head *head); /* called with request already cleared */
};

/* Growable byte buffer (any thread; each buffer has a single owner). */
typedef struct sbuf {
    char *data;
    size_t length, capacity;
    bool failed;
} sbuf;

void sbuf_reserve(sbuf *b, size_t extra);
void sbuf_put(sbuf *b, const void *bytes, size_t length);
void sbuf_puts(sbuf *b, const char *text);
void sbuf_printf(sbuf *b, const char *format, ...) __attribute__((format(printf, 2, 3)));
void sbuf_json_string(sbuf *b, const char *text, size_t length);
void sbuf_base64(sbuf *b, const unsigned char *bytes, size_t length);
/* NUL-terminated, owned string, or NULL when an allocation failed. */
char *sbuf_finish(sbuf *b);

/* Thread-safe strict base64 decode; out needs length / 4 * 3 bytes. */
bool ops_base64_decode(const char *in, size_t length, unsigned char *out, size_t *out_length);

/* "No such file or directory (os error 2)", like Rust's io::Error. */
void ops_os_error(char *out, size_t size, int error);
/* {"error":"<formatted>"} (owned; NULL on allocation failure). */
char *ops_error_json(const char *format, ...) __attribute__((format(printf, 1, 2)));

/* Hands `json` (owned, may be NULL = out of memory) to the parked request. */
void ops_deliver(pamc_request *request, char *json);
/* Answers on the next loop iteration (never re-enters PHP from start). */
void ops_answer_later(pamc_request *request, char *json);

const char *ops_json_string(const struct jnode *object, const char *key, size_t *length);

void ops_process_start(pamc_request *request, const struct jnode *operation, uint64_t timeout_ms);
void ops_signal_start(pamc_request *request, const struct jnode *operation);

#endif
