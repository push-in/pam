/*
 * Byte scans of the HTTP/1 head parser (http1.c), kept pure so the unit
 * fuzzer (tests/stress/fuzz_core.c, target http1scan) can check them against
 * the plain memmem()/strchr() forms and byte-by-byte loops they replace.
 *
 * Every function returns exactly what its reference returns, for any input:
 * they do not rely on the bare LF refusal of connection_try_parse(). They are
 * faster on a real head, where every LF ends a line: one memchr() per line
 * instead of a memmem() call (~550 instructions each with a 2- or 4-byte
 * needle), a table instead of a strchr() per name byte, the name checked and
 * lowered in one pass, and field values checked eight bytes at a time. With
 * 20 headers, 134.0k -> 115.2k instructions per request (push-in/pam-team#1252,
 * #1260), then 113.3k -> 106.2k (#1279).
 */
#ifndef PAMC_HTTP1_SCAN_H
#define PAMC_HTTP1_SCAN_H

#include <stdbool.h>
#include <stddef.h>
#include <stdint.h>
#include <string.h>

/* RFC 9110 5.6.2 tchar: VCHAR except DQUOTE and "(),/:;<=>?@[\]{}". Each
 * tchar maps to itself with ASCII letters lowered; anything else maps to 0. */
static const char http1_tchar_lower[256] = {
    /* 0x00 */ 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0,
    /* 0x10 */ 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0,
    /* 0x20 */ 0, '!', 0, '#', '$', '%', '&', '\'', 0, 0, '*', '+', 0, '-', '.', 0,
    /* 0x30 */ '0', '1', '2', '3', '4', '5', '6', '7', '8', '9', 0, 0, 0, 0, 0, 0,
    /* 0x40 */ 0, 'a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j', 'k', 'l', 'm', 'n', 'o',
    /* 0x50 */ 'p', 'q', 'r', 's', 't', 'u', 'v', 'w', 'x', 'y', 'z', 0, 0, 0, '^', '_',
    /* 0x60 */ '`', 'a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j', 'k', 'l', 'm', 'n', 'o',
    /* 0x70 */ 'p', 'q', 'r', 's', 't', 'u', 'v', 'w', 'x', 'y', 'z', 0, '|', 0, '~', 0,
    /* 0x80-0xff: 0 */
};

static inline bool http1_token_char(unsigned char ch)
{
    return http1_tchar_lower[ch] != 0;
}

/* Whether [s, s + n) is all tchar, lowering its ASCII letters in place in the
 * same pass: the same as checking http1_token_char() on every byte and then
 * lowering the token. When it returns false, s may be partly lowered. */
static inline bool http1_token_lower(char *s, size_t n)
{
    for (size_t i = 0; i < n; i++) {
        char lower = http1_tchar_lower[(unsigned char) s[i]];
        if (lower == 0) {
            return false;
        }
        s[i] = lower;
    }
    return true;
}

/* RFC 9110 5.5: a field value has no control character other than HTAB, and
 * no DEL. */
static inline bool http1_field_byte_ok(unsigned char ch)
{
    return (ch >= 0x20 || ch == '\t') && ch != 0x7f;
}

/* Whether every byte of [s, s + n) passes http1_field_byte_ok(), eight bytes
 * at a time. For a word w, (w - 0x20 * ones) & ~w & highs is non-zero exactly
 * when some byte is below 0x20, and the same test on w ^ (0x7f * ones) with 1
 * exactly when some byte is 0x7f. A word that passes both is valid as a
 * whole; only a word that fails one (a HTAB, or a bad byte) is checked byte
 * by byte. */
static inline bool http1_field_value_ok(const char *s, size_t n)
{
    const uint64_t ones = 0x0101010101010101u, highs = 0x8080808080808080u;
    size_t i = 0;
    for (; n - i >= 8; i += 8) {
        uint64_t w;
        memcpy(&w, s + i, sizeof w);
        uint64_t del = w ^ (0x7f * ones);
        if ((((w - 0x20 * ones) & ~w) | ((del - ones) & ~del)) & highs) {
            for (size_t k = i; k < i + 8; k++) {
                if (!http1_field_byte_ok((unsigned char) s[k])) {
                    return false;
                }
            }
        }
    }
    for (; i < n; i++) {
        if (!http1_field_byte_ok((unsigned char) s[i])) {
            return false;
        }
    }
    return true;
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
