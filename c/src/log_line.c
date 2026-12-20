/* JSON records of the C runtime on stderr, one write(2) each (see log_line.h). */
#define _GNU_SOURCE
#include <errno.h>
#include <stdio.h>
#include <string.h>
#include <unistd.h>

#include "log_line.h"

/* What must still fit after the fields: the message key and the longest end. */
#define MESSAGE_KEY ",\"message\":\""
#define END_TRUNCATED "\",\"truncated\":true}\n"
#define END_WHOLE "\"}\n"
#define TAIL_RESERVE (sizeof MESSAGE_KEY - 1 + sizeof END_TRUNCATED - 1)

typedef struct {
    char *out;
    size_t length;
    size_t cap;
} line;

static bool put_raw(line *l, const char *text, size_t length, size_t reserve)
{
    if (l->length + length + reserve > l->cap) {
        return false;
    }
    memcpy(l->out + l->length, text, length);
    l->length += length;
    return true;
}

static bool continuation(unsigned char c)
{
    return (c & 0xC0) == 0x80;
}

/* Bytes of the well-formed UTF-8 sequence at s (RFC 3629), or 0. */
static size_t utf8_sequence(const unsigned char *s, size_t available)
{
    unsigned char c = s[0];
    size_t length = c >= 0xC2 && c <= 0xDF ? 2 : c >= 0xE0 && c <= 0xEF ? 3 : c >= 0xF0 && c <= 0xF4 ? 4 : 0;
    if (length == 0 || length > available) {
        return 0;
    }
    /* overlong forms, UTF-16 surrogates and code points above U+10FFFF */
    unsigned char low = c == 0xE0 ? 0xA0 : c == 0xF0 ? 0x90 : 0x80;
    unsigned char high = c == 0xED ? 0x9F : c == 0xF4 ? 0x8F : 0xBF;
    if (s[1] < low || s[1] > high) {
        return 0;
    }
    for (size_t i = 2; i < length; i++) {
        if (!continuation(s[i])) {
            return 0;
        }
    }
    return length;
}

/*
 * Appends text escaped as the inside of a JSON string, leaving reserve bytes
 * free; stops before the first character that does not fit. Returns whether
 * all of it fit.
 */
static bool put_string(line *l, const char *text, size_t reserve)
{
    const unsigned char *s = (const unsigned char *) text;
    size_t length = strlen(text);
    for (size_t i = 0; i < length;) {
        char escaped[8];
        const char *piece = escaped;
        size_t piece_length = 1;
        size_t consumed = 1;
        unsigned char c = s[i];
        if (c == '"' || c == '\\') {
            escaped[0] = '\\';
            escaped[1] = (char) c;
            piece_length = 2;
        } else if (c < 0x20) {
            static const char short_forms[] = "btn\0fr"; /* \b \t \n, (0x0b), \f \r */
            if (c >= '\b' && c <= '\r' && short_forms[c - '\b'] != '\0') {
                escaped[0] = '\\';
                escaped[1] = short_forms[c - '\b'];
                piece_length = 2;
            } else {
                piece_length = (size_t) snprintf(escaped, sizeof escaped, "\\u%04x", c);
            }
        } else if (c < 0x80) {
            escaped[0] = (char) c;
        } else {
            consumed = utf8_sequence(s + i, length - i);
            if (consumed > 0) {
                piece = text + i;
                piece_length = consumed;
            } else {
                piece = "\xEF\xBF\xBD"; /* U+FFFD for one byte that is not UTF-8 */
                piece_length = 3;
                consumed = 1;
            }
        }
        if (!put_raw(l, piece, piece_length, reserve)) {
            return false;
        }
        i += consumed;
    }
    return true;
}

/* Appends ,"key":"text" or ,"key":number whole, or nothing. */
static bool put_field(line *l, const pamc_log_field *field)
{
    size_t mark = l->length;
    char number[24];
    bool fits = put_raw(l, ",\"", 2, TAIL_RESERVE) && put_raw(l, field->key, strlen(field->key), TAIL_RESERVE) &&
                put_raw(l, "\":", 2, TAIL_RESERVE);
    if (fits && field->text != NULL) {
        fits = put_raw(l, "\"", 1, TAIL_RESERVE) && put_string(l, field->text, TAIL_RESERVE + 1) &&
               put_raw(l, "\"", 1, TAIL_RESERVE);
    } else if (fits) {
        int length = snprintf(number, sizeof number, "%llu", field->number);
        fits = put_raw(l, number, (size_t) length, TAIL_RESERVE);
    }
    if (!fits) {
        l->length = mark;
    }
    return fits;
}

size_t pamc_log_line_format(char *out, size_t cap, const char *level, const char *event,
                            const pamc_log_field *fields, size_t count, const char *message)
{
    line l = {.out = out, .length = 0, .cap = cap};
    bool truncated = false;
    /* The opening and the keys of level and event always fit in 64 bytes; their
     * values are cut like the message when they would not leave room for it. */
    put_raw(&l, "{\"level\":\"", 10, 0);
    truncated |= !put_string(&l, level, sizeof "\",\"event\":\"" - 1 + 1 + TAIL_RESERVE);
    put_raw(&l, "\",\"event\":\"", sizeof "\",\"event\":\"" - 1, 0);
    truncated |= !put_string(&l, event, 1 + TAIL_RESERVE);
    put_raw(&l, "\"", 1, 0);
    for (size_t i = 0; i < count; i++) {
        truncated |= !put_field(&l, &fields[i]);
    }
    put_raw(&l, MESSAGE_KEY, sizeof MESSAGE_KEY - 1, 0);
    truncated |= !put_string(&l, message, sizeof END_TRUNCATED - 1);
    if (truncated) {
        put_raw(&l, END_TRUNCATED, sizeof END_TRUNCATED - 1, 0);
    } else {
        put_raw(&l, END_WHOLE, sizeof END_WHOLE - 1, 0);
    }
    return l.length;
}

void pamc_log_line(const char *level, const char *event, const pamc_log_field *fields, size_t count,
                   const char *message)
{
    char buffer[PAMC_LOG_LINE_MAX];
    size_t length = pamc_log_line_format(buffer, sizeof buffer, level, event, fields, count, message);
    int saved = errno;
    const char *at = buffer;
    while (length > 0) {
        ssize_t written = write(STDERR_FILENO, at, length);
        if (written < 0) {
            if (errno == EINTR) {
                continue;
            }
            break;
        }
        at += written;
        length -= (size_t) written;
    }
    errno = saved;
}
