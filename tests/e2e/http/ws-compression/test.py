"""permessage-deflate: negotiation like the reference, compressed traffic both ways."""
import os
import sys

sys.path.insert(0, os.environ["PAM_E2E_LIB"])
from wsclient import *  # noqa: E402,F403
import zlib  # noqa: E402

OFFERS = [
    ("permessage-deflate", "permessage-deflate"),
    ("permessage-deflate; client_max_window_bits", "permessage-deflate"),
    ("permessage-deflate; client_max_window_bits=10; server_max_window_bits=12", "permessage-deflate"),
    ("permessage-deflate; server_no_context_takeover; client_no_context_takeover",
     "permessage-deflate; server_no_context_takeover; client_no_context_takeover"),
    ("permessage-deflate;client_no_context_takeover", "permessage-deflate; client_no_context_takeover"),
    ("permessage-deflate; client_max_window_bits, permessage-deflate", None),
    ("x-webkit-deflate-frame", None),
]


def test(host, port):
    for offer, expected in OFFERS:
        c = Client(host, port, extensions=offer)
        got = c.headers.get("sec-websocket-extensions")
        check(got == expected, "offer %r: %r != %r" % (offer, got, expected))
        c.shutdown()

    for offer in ("permessage-deflate; client_max_window_bits",
                  "permessage-deflate; server_no_context_takeover; client_no_context_takeover"):
        c = Client(host, port, extensions=offer)
        welcome = c.expect_event("welcome")
        check(c.last_compressed, "server messages are compressed")
        # context takeover from the client: the second message refers to the first
        for _ in range(3):
            c.send_event("echo", {"text": "hello " * 50, "id": welcome["id"]})
            check(c.expect_event("echo") == {"id": welcome["id"], "text": "hello " * 50}, "compressed echo")
            check(c.last_compressed, "echo is compressed")
        # uncompressed frames stay legal on a compressed connection
        c.send_text('{"event":"echo","data":"plain"}', compress=False)
        check(c.expect_event("echo") == "plain", "uncompressed message")
        # a compressed message split in fragments (RSV1 on the first frame only)
        deflater = zlib.compressobj(6, zlib.DEFLATED, -15)
        data = deflater.compress(b'{"event":"echo","data":"' + b"z" * 5000 + b'"}') + deflater.flush(zlib.Z_SYNC_FLUSH)
        data = data[:-4]
        c.send_frame(TEXT, data[:5], fin=False, rsv1=True)
        c.send_frame(CONT, data[5:])
        check(c.expect_event("echo") == "z" * 5000, "fragmented compressed message")
        if c.client_no_context:
            pass
        else:
            c.deflater = zlib.compressobj(6, zlib.DEFLATED, -15)  # the fragment above used its own stream
            c.client_no_context = True  # keep the server and client streams in step from here
        # large, highly compressible, both directions
        c.send_event("echo", "a" * 300000)
        check(c.expect_event("echo") == "a" * 300000, "large compressed echo")
        data = bytes(range(256)) * 100
        c.send_binary(data)
        opcode, payload = c.recv_message()
        check(opcode == BINARY and payload == data[::-1], "compressed binary")
        c.close()
        c.expect_close(1000)


main(test)
