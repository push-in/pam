/*
 * Byte scans of the HTTP/1 head parser (http1.c), kept pure so the unit
 * fuzzer (tests/stress/fuzz_core.c, target http1scan) can check them against
 * the plain memmem()/strchr() forms they replace.
 *
 * Every function returns exactly what its reference returns, for any input:
 * they do not rely on the bare LF refusal of connection_try_parse(). They are
 * faster on a real head, where every LF ends a line: one memchr() per line
 * instead of a memmem() call (~550 instructions each with a 2- or 4-byte
 * needle) and a table instead of a strchr() per name byte. With 20 headers,
 * 134.0k -> 115.2k instructions per request (push-in/pam-team#1252, #1260).
 */
#ifndef PAMC_HTTP1_SCAN_H
#define PAMC_HTTP1_SCAN_H

#include <stdbool.h>
#include <stddef.h>
#include <string.h>

/* RFC 9110 5.6.2 tchar: VCHAR except DQUOTE and "(),/:;<=>?@[\]{}". */
static const bool http1_tchar[256] = {
    /* 0x00 */ 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0,
    /* 0x10 */ 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0,
    /* 0x20 */ 0, 1, 0, 1, 1, 1, 1, 1, 0, 0, 1, 1, 0, 1, 1, 0, /*  !"#$%&'()*+,-./ */
    /* 0x30 */ 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 0, 0, 0, 0, 0, 0, /* 0123456789:;<=>? */
    /* 0x40 */ 0, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, /* @ABCDEFGHIJKLMNO */
    /* 0x50 */ 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 0, 0, 0, 1, 1, /* PQRSTUVWXYZ[\]^_ */
    /* 0x60 */ 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, /* `abcdefghijklmno */
    /* 0x70 */ 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 0, 1, 0, 1, 0, /* pqrstuvwxyz{|}~  */
    /* 0x80-0xff: 0 */
};

static inline bool http1_token_char(unsigned char ch)
{
    return http1_tchar[ch];
}

/* The first "\r\n" in [s, s + n): memmem(s, n, "\r\n", 2). */
static inline char *http1_find_crlf(const char *s, size_t n)
{
    const char *end = s + n;
    for (const char *lf = memchr(s, '\n', n); lf != NULL; lf = memchr(lf + 1, '\n', (size_t) (end - lf - 1))) {
        if (lf > s && lf[-1] == '\r') {
            return (char *) (lf - 1);
        }
    }
    return NULL;
}

/* The first "\r\n\r\n" in [s, s + n): memmem(s, n, "\r\n\r\n", 4). */
static inline char *http1_find_head_end(const char *s, size_t n)
{
    if (n < 4) {
        return NULL;
    }
    const char *last = s + n - 3; /* the first LF of a match lies in [s + 1, last] */
    for (const char *lf = memchr(s + 1, '\n', n - 3); lf != NULL;
         lf = lf < last ? memchr(lf + 1, '\n', (size_t) (last - lf)) : NULL) {
        if (lf[1] == '\r' && lf[2] == '\n' && lf[-1] == '\r') {
            return (char *) (lf - 1);
        }
    }
    return NULL;
}

#endif
