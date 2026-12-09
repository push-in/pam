/* Pure helpers of the WebSocket module; see ws_util.h. */
#define _GNU_SOURCE
#include "ws_util.h"

#include <math.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/random.h>

#include <openssl/crypto.h>
#include <openssl/evp.h>
#include <openssl/hmac.h>

/* ---- byte builder ---- */

bool ws_sb_reserve(ws_sb *b, size_t extra)
{
    if (b->failed) {
        return false;
    }
    if (b->capacity - b->length >= extra) {
        return true;
    }
    size_t wanted = b->length + extra;
    size_t capacity = b->capacity < 256 ? 256 : b->capacity;
    while (capacity < wanted) {
        capacity *= 2;
    }
    char *data = realloc(b->data, capacity);
    if (data == NULL) {
        b->failed = true;
        return false;
    }
    b->data = data;
    b->capacity = capacity;
    return true;
}

void ws_sb_append(ws_sb *b, const void *data, size_t length)
{
    if (length == 0 || !ws_sb_reserve(b, length)) {
        return;
    }
    memcpy(b->data + b->length, data, length);
    b->length += length;
}

void ws_sb_str(ws_sb *b, const char *text)
{
    ws_sb_append(b, text, strlen(text));
}

void ws_sb_byte(ws_sb *b, char c)
{
    if (ws_sb_reserve(b, 1)) {
        b->data[b->length++] = c;
    }
}

void ws_sb_reset(ws_sb *b, size_t keep)
{
    b->length = 0;
    b->failed = false;
    if (b->capacity > keep) {
        free(b->data);
        b->data = NULL;
        b->capacity = 0;
    }
}

/* ---- JSON (serde_json output rules) ---- */

void ws_json_string(ws_sb *b, const char *s, size_t length)
{
    static const char hex[] = "0123456789abcdef";
    if (!ws_sb_reserve(b, length + 2)) {
        return;
    }
    b->data[b->length++] = '"';
    size_t run = 0;
    for (size_t i = 0; i < length; i++) {
        unsigned char c = (unsigned char) s[i];
        if (c >= 0x20 && c != '"' && c != '\\') {
            continue;
        }
        ws_sb_append(b, s + run, i - run);
        run = i + 1;
        char escape[6] = {'\\', 0, 0, 0, 0, 0};
        size_t escape_length = 2;
        switch (c) {
        case '"': escape[1] = '"'; break;
        case '\\': escape[1] = '\\'; break;
        case '\b': escape[1] = 'b'; break;
        case '\f': escape[1] = 'f'; break;
        case '\n': escape[1] = 'n'; break;
        case '\r': escape[1] = 'r'; break;
        case '\t': escape[1] = 't'; break;
        default:
            escape[1] = 'u';
            escape[2] = '0';
            escape[3] = '0';
            escape[4] = hex[c >> 4];
            escape[5] = hex[c & 15];
            escape_length = 6;
        }
        ws_sb_append(b, escape, escape_length);
    }
    ws_sb_append(b, s + run, length - run);
    ws_sb_byte(b, '"');
}

void ws_json_double(ws_sb *b, double value)
{
    if (!isfinite(value)) {
        ws_sb_str(b, "null");
        return;
    }
    /* shortest digits that round-trip */
    char tmp[40];
    for (int precision = 0; precision < 17; precision++) {
        snprintf(tmp, sizeof tmp, "%.*e", precision, value);
        if (strtod(tmp, NULL) == value) {
            break;
        }
    }
    /* tmp: [-]d[.ddd]e(+|-)XX */
    const char *p = tmp;
    bool negative = *p == '-';
    if (negative) {
        p++;
    }
    char digits[24];
    size_t count = 0;
    for (; *p != 'e' && *p != '\0'; p++) {
        if (*p >= '0' && *p <= '9' && count < sizeof digits) {
            digits[count++] = *p;
        }
    }
    int exponent = *p == 'e' ? atoi(p + 1) : 0;
    while (count > 1 && digits[count - 1] == '0') {
        count--;
    }
    char out[64];
    size_t n = 0;
    if (negative) {
        out[n++] = '-';
    }
    if (value == 0) {
        memcpy(out + n, "0.0", 3);
        n += 3;
    } else if (exponent >= -5 && exponent <= 15) {
        if ((int) count - 1 <= exponent) {
            memcpy(out + n, digits, count);
            n += count;
            for (int i = (int) count - 1; i < exponent; i++) {
                out[n++] = '0';
            }
            out[n++] = '.';
            out[n++] = '0';
        } else if (exponent >= 0) {
            memcpy(out + n, digits, (size_t) exponent + 1);
            n += (size_t) exponent + 1;
            out[n++] = '.';
            memcpy(out + n, digits + exponent + 1, count - (size_t) exponent - 1);
            n += count - (size_t) exponent - 1;
        } else {
            out[n++] = '0';
            out[n++] = '.';
            for (int i = 0; i < -exponent - 1; i++) {
                out[n++] = '0';
            }
            memcpy(out + n, digits, count);
            n += count;
        }
    } else {
        out[n++] = digits[0];
        if (count > 1) {
            out[n++] = '.';
            memcpy(out + n, digits + 1, count - 1);
            n += count - 1;
        }
        n += (size_t) snprintf(out + n, sizeof out - n, "e%c%d", exponent < 0 ? '-' : '+', exponent < 0 ? -exponent : exponent);
    }
    ws_sb_append(b, out, n);
}

typedef struct member_ref {
    const jnode *node;
    size_t index;
} member_ref;

static int compare_members(const void *left, const void *right)
{
    const member_ref *a = left, *b = right;
    size_t common = a->node->key_length < b->node->key_length ? a->node->key_length : b->node->key_length;
    int c = memcmp(a->node->key, b->node->key, common);
    if (c != 0) {
        return c;
    }
    if (a->node->key_length != b->node->key_length) {
        return a->node->key_length < b->node->key_length ? -1 : 1;
    }
    return a->index < b->index ? -1 : 1;
}

static bool same_key(const jnode *a, const jnode *b)
{
    return a->key_length == b->key_length && memcmp(a->key, b->key, a->key_length) == 0;
}

/* serde_json's recursion limit is 128 for the whole document; the command
 * array and object use two levels. */
#define WS_JSON_MAX_DEPTH 126

static bool json_value(ws_sb *b, const jnode *node, int depth)
{
    switch (node->type) {
    case J_NULL:
        ws_sb_str(b, "null");
        return true;
    case J_TRUE:
        ws_sb_str(b, "true");
        return true;
    case J_FALSE:
        ws_sb_str(b, "false");
        return true;
    case J_NUMBER:
        if (node->is_integer && fabs(node->number) < 9.2e18) {
            char number[24];
            int n = snprintf(number, sizeof number, "%lld", (long long) node->integer);
            ws_sb_append(b, number, (size_t) n);
        } else {
            ws_json_double(b, node->number);
        }
        return true;
    case J_STRING:
        ws_json_string(b, node->string, node->length);
        return true;
    case J_ARRAY:
        if (depth >= WS_JSON_MAX_DEPTH) {
            return false;
        }
        ws_sb_byte(b, '[');
        for (const jnode *child = node->first; child != NULL; child = child->next) {
            if (child != node->first) {
                ws_sb_byte(b, ',');
            }
            if (!json_value(b, child, depth + 1)) {
                return false;
            }
        }
        ws_sb_byte(b, ']');
        return true;
    case J_OBJECT: {
        if (depth >= WS_JSON_MAX_DEPTH) {
            return false;
        }
        size_t count = 0;
        for (const jnode *child = node->first; child != NULL; child = child->next) {
            count++;
        }
        member_ref small[16];
        member_ref *members = count <= 16 ? small : malloc(count * sizeof *members);
        if (members == NULL) {
            b->failed = true;
            return false;
        }
        size_t i = 0;
        for (const jnode *child = node->first; child != NULL; child = child->next, i++) {
            members[i] = (member_ref) {child, i};
        }
        if (count > 1) {
            qsort(members, count, sizeof *members, compare_members);
        }
        bool ok = true, first = true;
        ws_sb_byte(b, '{');
        for (i = 0; i < count && ok; i++) {
            if (i + 1 < count && same_key(members[i].node, members[i + 1].node)) {
                continue; /* a later duplicate wins */
            }
            if (!first) {
                ws_sb_byte(b, ',');
            }
            first = false;
            ws_json_string(b, members[i].node->key, members[i].node->key_length);
            ws_sb_byte(b, ':');
            ok = json_value(b, members[i].node, depth + 1);
        }
        ws_sb_byte(b, '}');
        if (members != small) {
            free(members);
        }
        return ok;
    }
    }
    return false;
}

bool ws_json_value(ws_sb *b, const jnode *node)
{
    return json_value(b, node, 0) && !b->failed;
}

/* ---- UTF-8 ---- */

bool ws_utf8_valid(const unsigned char *s, size_t length)
{
    size_t i = 0;
    while (i < length) {
        /* ASCII fast path, 8 bytes at a time */
        while (i + 8 <= length) {
            uint64_t word;
            memcpy(&word, s + i, 8);
            if (word & 0x8080808080808080ull) {
                break;
            }
            i += 8;
        }
        if (i >= length) {
            break;
        }
        unsigned char c = s[i];
        if (c < 0x80) {
            i++;
            continue;
        }
        size_t need;
        uint32_t min;
        uint32_t code;
        if (c >= 0xC2 && c <= 0xDF) {
            need = 1, min = 0x80, code = c & 0x1F;
        } else if (c >= 0xE0 && c <= 0xEF) {
            need = 2, min = 0x800, code = c & 0x0F;
        } else if (c >= 0xF0 && c <= 0xF4) {
            need = 3, min = 0x10000, code = c & 0x07;
        } else {
            return false;
        }
        if (length - i <= need) {
            return false;
        }
        for (size_t k = 1; k <= need; k++) {
            unsigned char next = s[i + k];
            if ((next & 0xC0) != 0x80) {
                return false;
            }
            code = (code << 6) | (next & 0x3F);
        }
        if (code < min || code > 0x10FFFF || (code >= 0xD800 && code <= 0xDFFF)) {
            return false;
        }
        i += need + 1;
    }
    return true;
}

/* ---- handshake, tokens ---- */

size_t ws_base64_encode(const unsigned char *in, size_t length, char *out)
{
    size_t written = 0;
    /* EVP_EncodeBlock takes an int length: encode in large slices (multiple of 3) */
    const size_t slice = 3u * 1024u * 1024u;
    while (length > 0) {
        size_t n = length > slice ? slice : length;
        written += (size_t) EVP_EncodeBlock((unsigned char *) out + written, in, (int) n);
        in += n;
        length -= n;
    }
    out[written] = '\0';
    return written;
}

void ws_accept_key(const char *key, size_t key_length, char out[29])
{
    static const char guid[] = "258EAFA5-E914-47DA-95CA-C5AB0DC85B11";
    unsigned char digest[EVP_MAX_MD_SIZE];
    unsigned int digest_length = 0;
    EVP_MD_CTX *context = EVP_MD_CTX_new();
    if (context == NULL || EVP_DigestInit_ex(context, EVP_sha1(), NULL) != 1 || EVP_DigestUpdate(context, key, key_length) != 1
        || EVP_DigestUpdate(context, guid, sizeof guid - 1) != 1 || EVP_DigestFinal_ex(context, digest, &digest_length) != 1) {
        digest_length = 0;
    }
    EVP_MD_CTX_free(context);
    ws_base64_encode(digest, digest_length, out);
}

static bool resume_signature(const char *secret, size_t secret_length, const char *session, size_t session_length,
                             uint64_t expires, unsigned char out[32])
{
    static const char domain[] = "pam.websocket.resume.v1";
    unsigned char message[sizeof domain + 128 + 1 + 24];
    if (session_length > 128) {
        return false;
    }
    size_t n = 0;
    memcpy(message, domain, sizeof domain); /* includes the NUL separator */
    n += sizeof domain;
    memcpy(message + n, session, session_length);
    n += session_length;
    message[n++] = ':';
    n += (size_t) snprintf((char *) message + n, 24, "%llu", (unsigned long long) expires);
    unsigned int length = 0;
    return HMAC(EVP_sha256(), secret, (int) secret_length, message, n, out, &length) != NULL && length == 32;
}

size_t ws_resume_token(const char *secret, size_t secret_length, const char *session, size_t session_length,
                       uint64_t expires, char *out, size_t out_size)
{
    static const char hex[] = "0123456789abcdef";
    unsigned char signature[32];
    if (out_size < 96 || !resume_signature(secret, secret_length, session, session_length, expires, signature)) {
        return 0;
    }
    int n = snprintf(out, out_size, "%llu.", (unsigned long long) expires);
    for (size_t i = 0; i < 32; i++) {
        out[n++] = hex[signature[i] >> 4];
        out[n++] = hex[signature[i] & 15];
    }
    out[n] = '\0';
    return (size_t) n;
}

static int hex_value(char c)
{
    if (c >= '0' && c <= '9') {
        return c - '0';
    }
    if (c >= 'a' && c <= 'f') {
        return c - 'a' + 10;
    }
    if (c >= 'A' && c <= 'F') {
        return c - 'A' + 10;
    }
    return -1;
}

bool ws_resume_verify(const char *secret, size_t secret_length, const char *session, size_t session_length,
                      const char *token, size_t token_length, uint64_t now_seconds)
{
    const char *dot = memchr(token, '.', token_length);
    if (dot == NULL) {
        return false;
    }
    /* Rust u64::from_str: optional '+', then 1..20 digits, no overflow */
    const char *p = token;
    if (p < dot && *p == '+') {
        p++;
    }
    if (p == dot) {
        return false;
    }
    uint64_t expires = 0;
    for (; p < dot; p++) {
        if (*p < '0' || *p > '9') {
            return false;
        }
        unsigned digit = (unsigned) (*p - '0');
        if (expires > (UINT64_MAX - digit) / 10) {
            return false;
        }
        expires = expires * 10 + digit;
    }
    if (expires < now_seconds) {
        return false;
    }
    const char *hex = dot + 1;
    size_t hex_length = token_length - (size_t) (hex - token);
    if (hex_length != 64) {
        return false;
    }
    unsigned char given[32];
    for (size_t i = 0; i < 32; i++) {
        int high = hex_value(hex[2 * i]), low = hex_value(hex[2 * i + 1]);
        if (high < 0 || low < 0) {
            return false;
        }
        given[i] = (unsigned char) ((high << 4) | low);
    }
    unsigned char expected[32];
    if (!resume_signature(secret, secret_length, session, session_length, expires, expected)) {
        return false;
    }
    return CRYPTO_memcmp(given, expected, 32) == 0;
}

bool ws_safe_session_id(const char *s, size_t length)
{
    if (length == 0 || length > 128) {
        return false;
    }
    for (size_t i = 0; i < length; i++) {
        char c = s[i];
        if (!((c >= 'a' && c <= 'z') || (c >= 'A' && c <= 'Z') || (c >= '0' && c <= '9') || c == '-' || c == '_' || c == '.')) {
            return false;
        }
    }
    return true;
}

size_t ws_new_socket_id(char out[WS_SOCKET_ID_SIZE])
{
    static const char digits[] = "0123456789abcdef";
    static const char prefix[] = "socket-";
    unsigned char random[16];
    if (getrandom(random, sizeof random, 0) != (ssize_t) sizeof random) {
        return 0;
    }
    size_t n = sizeof prefix - 1;
    memcpy(out, prefix, n);
    for (size_t i = 0; i < sizeof random; i++) {
        out[n++] = digits[random[i] >> 4];
        out[n++] = digits[random[i] & 15];
    }
    out[n] = '\0';
    return n;
}

bool ws_query_param(const char *query, size_t query_length, const char *name, const char **value, size_t *value_length)
{
    if (query == NULL) {
        return false;
    }
    size_t name_length = strlen(name);
    const char *p = query, *end = query + query_length;
    for (;;) {
        const char *amp = memchr(p, '&', (size_t) (end - p));
        const char *pair_end = amp != NULL ? amp : end;
        const char *eq = memchr(p, '=', (size_t) (pair_end - p));
        const char *key_end = eq != NULL ? eq : pair_end;
        if ((size_t) (key_end - p) == name_length && memcmp(p, name, name_length) == 0) {
            *value = eq != NULL ? eq + 1 : pair_end;
            *value_length = (size_t) (pair_end - *value);
            return true;
        }
        if (amp == NULL) {
            break;
        }
        p = amp + 1;
    }
    return false;
}

static bool is_space(char c)
{
    return c == ' ' || c == '\t';
}

bool ws_parse_deflate_offer(const char *value, size_t length, bool *server_no_context, bool *client_no_context)
{
    static const char tag[] = "permessage-deflate";
    *server_no_context = *client_no_context = false;
    if (length < sizeof tag - 1 || memcmp(value, tag, sizeof tag - 1) != 0) {
        return false;
    }
    const char *p = value + sizeof tag - 1, *end = value + length;
    bool server = false, client = false;
    while (p < end) {
        while (p < end && is_space(*p)) {
            p++;
        }
        if (p == end || *p != ';') {
            return false;
        }
        p++;
        while (p < end && is_space(*p)) {
            p++;
        }
        const char *key = p;
        while (p < end && ((*p >= 'a' && *p <= 'z') || (*p >= 'A' && *p <= 'Z') || (*p >= '0' && *p <= '9') || *p == '_')) {
            p++;
        }
        size_t key_length = (size_t) (p - key);
        if (key_length == 0) {
            return false;
        }
        /* optional `space0 '=' space0 digits0` */
        const char *q = p;
        while (q < end && is_space(*q)) {
            q++;
        }
        if (q < end && *q == '=') {
            q++;
            while (q < end && is_space(*q)) {
                q++;
            }
            while (q < end && *q >= '0' && *q <= '9') {
                q++;
            }
            p = q;
        }
        if (key_length == 26 && memcmp(key, "server_no_context_takeover", 26) == 0) {
            server = true;
        } else if (key_length == 26 && memcmp(key, "client_no_context_takeover", 26) == 0) {
            client = true;
        }
    }
    *server_no_context = server;
    *client_no_context = client;
    return true;
}

bool ws_close_code_allowed(unsigned code)
{
    return (code >= 1000 && code <= 1003) || (code >= 1007 && code <= 1013) || (code >= 3000 && code <= 4999);
}

void ws_unmask(unsigned char *data, size_t length, const unsigned char key[4])
{
    uint32_t k32;
    memcpy(&k32, key, 4);
    uint64_t k64 = ((uint64_t) k32 << 32) | k32;
    size_t i = 0;
    for (; i + 8 <= length; i += 8) {
        uint64_t word;
        memcpy(&word, data + i, 8);
        word ^= k64;
        memcpy(data + i, &word, 8);
    }
    for (; i < length; i++) {
        data[i] ^= key[i & 3];
    }
}

size_t ws_frame_head(unsigned char *out, unsigned opcode, bool rsv1, uint64_t length)
{
    out[0] = (unsigned char) (0x80u | (rsv1 ? 0x40u : 0u) | (opcode & 0x0Fu));
    if (length < 126) {
        out[1] = (unsigned char) length;
        return 2;
    }
    if (length < 65536) {
        out[1] = 126;
        out[2] = (unsigned char) (length >> 8);
        out[3] = (unsigned char) length;
        return 4;
    }
    out[1] = 127;
    for (int i = 0; i < 8; i++) {
        out[2 + i] = (unsigned char) (length >> (56 - 8 * i));
    }
    return 10;
}
