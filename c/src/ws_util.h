/*
 * Pure helpers of the WebSocket module (no loop, no PHP): byte builder,
 * serde_json compatible JSON re-serialization, UTF-8 validation, the
 * handshake digest, resume tokens and extension negotiation.
 */
#ifndef PAMC_WS_UTIL_H
#define PAMC_WS_UTIL_H

#include <stdbool.h>
#include <stddef.h>
#include <stdint.h>

#include "jsondom.h"

/* Growable byte buffer. `failed` latches on allocation failure. */
typedef struct ws_sb {
    char *data;
    size_t length;
    size_t capacity;
    bool failed;
} ws_sb;

bool ws_sb_reserve(ws_sb *b, size_t extra);
void ws_sb_append(ws_sb *b, const void *data, size_t length);
void ws_sb_str(ws_sb *b, const char *text);
void ws_sb_byte(ws_sb *b, char c);
/* Empties the buffer; frees it when it grew beyond `keep` bytes. */
void ws_sb_reset(ws_sb *b, size_t keep);

/* A JSON string literal escaped like serde_json (raw UTF-8, `/` unescaped). */
void ws_json_string(ws_sb *b, const char *s, size_t length);
/* A float formatted like serde_json (shortest round trip, zmij layout). */
void ws_json_double(ws_sb *b, double value);
/*
 * Re-serializes a parsed value like serde_json::Value does: object keys
 * sorted bytewise (last duplicate wins), compact, serde number and string
 * formatting. False when nesting exceeds serde's recursion limit.
 */
bool ws_json_value(ws_sb *b, const jnode *node);

bool ws_utf8_valid(const unsigned char *s, size_t length);

/* Sec-WebSocket-Accept for a client key (28 base64 chars + NUL). */
void ws_accept_key(const char *key, size_t key_length, char out[29]);

/* Standard base64 with padding; returns the length written (out needs 4*ceil(n/3)+1). */
size_t ws_base64_encode(const unsigned char *in, size_t length, char *out);

/* `<expires>.<hex hmac-sha256>`; returns the token length (out needs 96 bytes). */
size_t ws_resume_token(const char *secret, size_t secret_length, const char *session, size_t session_length,
                       uint64_t expires, char *out, size_t out_size);
bool ws_resume_verify(const char *secret, size_t secret_length, const char *session, size_t session_length,
                      const char *token, size_t token_length, uint64_t now_seconds);
bool ws_safe_session_id(const char *s, size_t length);

/*
 * A new session id, `socket-` and 32 hex digits from the kernel CSPRNG (39
 * chars + NUL; out needs WS_SOCKET_ID_SIZE bytes). Applications join ids to
 * rooms and sign them for channel subscriptions, so they must not be
 * guessable. Returns the length, or 0 when no random bytes were available.
 */
#define WS_SOCKET_ID_SIZE 40
size_t ws_new_socket_id(char out[WS_SOCKET_ID_SIZE]);

/* First `name=value` of a raw query string (no percent decoding, like the reference). */
bool ws_query_param(const char *query, size_t query_length, const char *name, const char **value, size_t *value_length);

/*
 * Parses a Sec-WebSocket-Extensions offer the way the reference (yawc) does:
 * one permessage-deflate offer with `; key[=digits]` parameters and nothing
 * else. Returns false when there is no acceptable offer.
 */
bool ws_parse_deflate_offer(const char *value, size_t length, bool *server_no_context, bool *client_no_context);

/* Close codes a peer may send (RFC 6455 7.4, as the reference accepts them). */
bool ws_close_code_allowed(unsigned code);

/* In-place XOR unmasking. */
void ws_unmask(unsigned char *data, size_t length, const unsigned char key[4]);

/* Writes a server frame head (no mask); returns its length (2, 4 or 10). */
size_t ws_frame_head(unsigned char *out, unsigned opcode, bool rsv1, uint64_t length);

#endif
