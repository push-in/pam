/*
 * Minimal JSON lookups for configuration produced by PAM itself (the server
 * configuration) or by Composer (composer.json). Finds the first `"key":`
 * whose value is a string or an unsigned integer. Not a general parser.
 */
#include <stdio.h>
#include <string.h>

#include "pamc.h"

static const char *find_value(const char *json, size_t length, const char *key)
{
    size_t key_length = strlen(key);
    const char *end = json + length;
    for (const char *p = json; p + key_length + 2 < end; p++) {
        if (*p != '"' || memcmp(p + 1, key, key_length) != 0 || p[key_length + 1] != '"') {
            continue;
        }
        /* The match must be a key: preceded by '{' or ',' (ignoring spaces). */
        const char *before = p - 1;
        while (before >= json && (*before == ' ' || *before == '\n' || *before == '\r' || *before == '\t')) {
            before--;
        }
        if (before >= json && *before != '{' && *before != ',') {
            continue;
        }
        const char *q = p + key_length + 2;
        while (q < end && (*q == ' ' || *q == '\n' || *q == '\r' || *q == '\t')) {
            q++;
        }
        if (q >= end || *q != ':') {
            continue;
        }
        q++;
        while (q < end && (*q == ' ' || *q == '\n' || *q == '\r' || *q == '\t')) {
            q++;
        }
        return q < end ? q : NULL;
    }
    return NULL;
}

bool pamc_json_string(const char *json, size_t length, const char *key, char *out, size_t out_size)
{
    const char *value = find_value(json, length, key);
    const char *end = json + length;
    if (value == NULL || *value != '"' || out_size == 0) {
        return false;
    }
    size_t used = 0;
    for (const char *p = value + 1; p < end; p++) {
        char c = *p;
        if (c == '"') {
            out[used] = '\0';
            return true;
        }
        if (c == '\\' && p + 1 < end) {
            p++;
            switch (*p) {
            case 'n': c = '\n'; break;
            case 't': c = '\t'; break;
            case 'r': c = '\r'; break;
            case '/': c = '/'; break;
            case '\\': c = '\\'; break;
            case '"': c = '"'; break;
            default: return false; /* \uXXXX is not expected in these values */
            }
        }
        if (used + 1 >= out_size) {
            return false;
        }
        out[used++] = c;
    }
    return false;
}

bool pamc_json_u64(const char *json, size_t length, const char *key, uint64_t *out)
{
    const char *value = find_value(json, length, key);
    const char *end = json + length;
    if (value == NULL || value >= end || *value < '0' || *value > '9') {
        return false;
    }
    uint64_t result = 0;
    for (const char *p = value; p < end && *p >= '0' && *p <= '9'; p++) {
        uint64_t digit = (uint64_t) (*p - '0');
        if (result > (UINT64_MAX - digit) / 10) {
            return false;
        }
        result = result * 10 + digit;
    }
    *out = result;
    return true;
}
