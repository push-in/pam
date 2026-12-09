/* Unit tests of the WebSocket helpers (ws_util.c). Run with `make ws-test`. */
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#include "jsondom.h"
#include "ws_util.h"

static int failures;

#define CHECK(condition)                                                        \
    do {                                                                        \
        if (!(condition)) {                                                     \
            fprintf(stderr, "%s:%d: check failed: %s\n", __FILE__, __LINE__, #condition); \
            failures++;                                                         \
        }                                                                       \
    } while (0)

static void reserialize(const char *json, const char *expected)
{
    jdoc doc;
    CHECK(jdoc_parse(&doc, json, strlen(json)));
    ws_sb b = {0};
    CHECK(ws_json_value(&b, doc.root));
    ws_sb_byte(&b, '\0');
    if (strcmp(b.data, expected) != 0) {
        fprintf(stderr, "reserialize %s\n  got      %s\n  expected %s\n", json, b.data, expected);
        failures++;
    }
    free(b.data);
    jdoc_free(&doc);
}

static void number(double value, const char *expected)
{
    ws_sb b = {0};
    ws_json_double(&b, value);
    ws_sb_byte(&b, '\0');
    if (strcmp(b.data, expected) != 0) {
        fprintf(stderr, "double %.17g: got %s expected %s\n", value, b.data, expected);
        failures++;
    }
    free(b.data);
}

static void test_json(void)
{
    reserialize("{\"b\":1,\"a\":[true,false,null],\"c\":{}}", "{\"a\":[true,false,null],\"b\":1,\"c\":{}}");
    reserialize("{\"k\":1,\"k\":2}", "{\"k\":2}");
    reserialize("\"x\\/y \\u00e9 \\u2028 \\u0001 \\\" \\\\ \\n\\t\"", "\"x/y \xc3\xa9 \xe2\x80\xa8 \\u0001 \\\" \\\\ \\n\\t\"");
    reserialize("[1.5,0.1,-2,1.0e+25,1.0e-7,0.0001,123456.5,-0.5]",
                "[1.5,0.1,-2,1e+25,1e-7,0.0001,123456.5,-0.5]");
    reserialize("{\"ab\":1,\"a\":2,\"b\":3}", "{\"a\":2,\"ab\":1,\"b\":3}");
    number(1.0, "1.0");
    number(0.0, "0.0");
    number(1e15, "1000000000000000.0");
    number(1e16, "1e+16");
    number(1.2345678901234568e17, "1.2345678901234568e+17");
    number(0.00001, "0.00001");
    number(0.000001, "1e-6");
    number(-3.25, "-3.25");
}

static void test_utf8(void)
{
    CHECK(ws_utf8_valid((const unsigned char *) "plain ascii text", 16));
    CHECK(ws_utf8_valid((const unsigned char *) "\xc3\xa9\xe2\x82\xac\xf0\x9f\x98\x80", 9));
    CHECK(!ws_utf8_valid((const unsigned char *) "\xff", 1));
    CHECK(!ws_utf8_valid((const unsigned char *) "\xc0\xaf", 2));         /* overlong */
    CHECK(!ws_utf8_valid((const unsigned char *) "\xed\xa0\x80", 3));     /* surrogate */
    CHECK(!ws_utf8_valid((const unsigned char *) "\xf4\x90\x80\x80", 4)); /* > U+10FFFF */
    CHECK(!ws_utf8_valid((const unsigned char *) "abcdefgh\xe2\x82", 10)); /* truncated */
}

static void test_handshake(void)
{
    char accept[29];
    ws_accept_key("dGhlIHNhbXBsZSBub25jZQ==", 24, accept);
    CHECK(strcmp(accept, "s3pPLMBiTxaQ9kYGzzhZRbK+xOo=") == 0);
    char out[16];
    CHECK(ws_base64_encode((const unsigned char *) "ab", 2, out) == 4 && strcmp(out, "YWI=") == 0);

    bool server = true, client = true;
    CHECK(ws_parse_deflate_offer("permessage-deflate", 18, &server, &client) && !server && !client);
    const char *both = "permessage-deflate; server_no_context_takeover ;client_no_context_takeover";
    CHECK(ws_parse_deflate_offer(both, strlen(both), &server, &client) && server && client);
    const char *bits = "permessage-deflate; client_max_window_bits = 10";
    CHECK(ws_parse_deflate_offer(bits, strlen(bits), &server, &client));
    const char *two = "permessage-deflate, permessage-deflate";
    CHECK(!ws_parse_deflate_offer(two, strlen(two), &server, &client));
    CHECK(!ws_parse_deflate_offer("x-webkit-deflate-frame", 22, &server, &client));
    CHECK(!ws_parse_deflate_offer("permessage-deflate;", 19, &server, &client));

    const char *value;
    size_t length;
    const char *query = "a=1&sessionId=abc&resumeToken=&flag";
    CHECK(ws_query_param(query, strlen(query), "sessionId", &value, &length) && length == 3 && memcmp(value, "abc", 3) == 0);
    CHECK(ws_query_param(query, strlen(query), "resumeToken", &value, &length) && length == 0);
    CHECK(ws_query_param(query, strlen(query), "flag", &value, &length) && length == 0);
    CHECK(!ws_query_param(query, strlen(query), "session", &value, &length));
    CHECK(ws_safe_session_id("socket-1_a.b", 12) && !ws_safe_session_id("a b", 3) && !ws_safe_session_id("", 0));
    CHECK(ws_close_code_allowed(1000) && ws_close_code_allowed(4999) && !ws_close_code_allowed(1005)
          && !ws_close_code_allowed(1004) && !ws_close_code_allowed(2000) && !ws_close_code_allowed(999));
}

static void test_resume(void)
{
    const char *secret = "0123456789abcdef0123456789abcdef";
    char token[128];
    size_t length = ws_resume_token(secret, 32, "socket-3", 8, 1796322204u, token, sizeof token);
    /* the reference issued this token for the same secret, session and expiry */
    CHECK(length > 0 && strcmp(token, "1796322204.21704e19d3edc5da5768ca5c298cb10f5ed0d6e8351d194105c2ee2f58bf8453") == 0);
    CHECK(ws_resume_verify(secret, 32, "socket-3", 8, token, length, 1796322204u));
    CHECK(!ws_resume_verify(secret, 32, "socket-3", 8, token, length, 1796322205u)); /* expired */
    CHECK(!ws_resume_verify(secret, 32, "socket-4", 8, token, length, 0));
    token[length - 1] = token[length - 1] == '0' ? '1' : '0';
    CHECK(!ws_resume_verify(secret, 32, "socket-3", 8, token, length, 0));
    CHECK(!ws_resume_verify(secret, 32, "socket-3", 8, "123", 3, 0));
    CHECK(!ws_resume_verify(secret, 32, "socket-3", 8, "x.00", 4, 0));
}

static void test_socket_ids(void)
{
    char first[WS_SOCKET_ID_SIZE], second[WS_SOCKET_ID_SIZE];
    size_t length = ws_new_socket_id(first);
    CHECK(length == 39 && strlen(first) == 39 && memcmp(first, "socket-", 7) == 0);
    CHECK(strspn(first + 7, "0123456789abcdef") == 32);
    CHECK(ws_safe_session_id(first, length)); /* resumable */
    CHECK(ws_new_socket_id(second) == 39 && strcmp(first, second) != 0);
}

static void test_frames(void)
{
    unsigned char head[10];
    CHECK(ws_frame_head(head, 1, false, 5) == 2 && head[0] == 0x81 && head[1] == 5);
    CHECK(ws_frame_head(head, 2, true, 300) == 4 && head[0] == 0xC2 && head[1] == 126 && head[2] == 1 && head[3] == 44);
    CHECK(ws_frame_head(head, 1, false, 70000) == 10 && head[1] == 127 && head[7] == 1 && head[8] == 0x11 && head[9] == 0x70);
    unsigned char data[19];
    unsigned char key[4] = {1, 2, 3, 4};
    for (int i = 0; i < 19; i++) {
        data[i] = (unsigned char) i;
    }
    ws_unmask(data, sizeof data, key);
    ws_unmask(data, sizeof data, key);
    for (int i = 0; i < 19; i++) {
        CHECK(data[i] == i);
    }
    ws_unmask(data, 3, key);
    CHECK(data[0] == 1 && data[1] == 3 && data[2] == 1);
}

int main(void)
{
    test_json();
    test_utf8();
    test_handshake();
    test_resume();
    test_socket_ids();
    test_frames();
    if (failures > 0) {
        fprintf(stderr, "ws_test: %d failure(s)\n", failures);
        return 1;
    }
    puts("ws_test: all checks passed");
    return 0;
}
