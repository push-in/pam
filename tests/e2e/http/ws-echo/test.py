"""Text and binary messages, acknowledgements, errors and the connection context."""
import os
import sys

sys.path.insert(0, os.environ["PAM_E2E_LIB"])
from wsclient import *  # noqa: E402,F403



def test(host, port):
    c = Client(host, port, path="/ws?room=a&x=1", headers=[("X-Trace", "abc")])
    welcome = c.expect_event("welcome")

    # data comes back re-serialized like serde_json: sorted keys, raw UTF-8, '/' unescaped
    c.send_text('{"event":"echo","data":{"b":1,"a":[1.5,0.1,-2,"x\\/y","\\u2028","\u00e9","\\u0001",true,null],"z":{}}}')
    opcode, payload = c.recv_message()
    expected = ('{"event":"echo","data":{"a":[1.5,0.1,-2,"x/y","\u2028","\u00e9","\\u0001",true,null],'
                '"b":1,"z":[]}}').encode()
    check(opcode == TEXT and payload == expected, "echo %r != %r" % (payload, expected))

    c.send_event("ack", 5, id=7)
    opcode, payload = c.recv_message()
    check(payload == b'{"ack":"7","data":{"got":5}}', "ack %r" % payload)

    data = bytes(range(256)) * 3
    c.send_binary(data)
    opcode, payload = c.recv_message()
    check(opcode == BINARY and payload == data[::-1], "binary echo")

    c.send_event("nope")
    check(c.expect_event("error") == {"message": "The WebSocket event failed."}, "error event")
    c.send_text("not json")
    c.expect_event("error")

    # 16-bit and 64-bit payload lengths, both directions
    big = "y" * 70000
    c.send_event("echo", big)
    check(c.expect_event("echo") == big, "large echo")
    c.send_event("size", 300000)
    check(c.expect_event("size") == "s" * 300000, "large server message")

    c.send_event("context")
    context = c.expect_event("context")
    check(context["path"] == "/ws" and context["query"] == "room=a&x=1", "context %r" % context)
    check(context["sessionId"] == welcome["id"], "context session id")
    check(context["headers"].get("x-trace") == "abc", "context headers %r" % context["headers"])
    check("resumeToken" not in context, "no resume token without a secret")
    check(list(context) == sorted(context), "context keys are sorted like serde_json")


main(test)
