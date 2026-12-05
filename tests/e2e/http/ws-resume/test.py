"""Resume tokens (websocketResumeSecret): format, signature, resume, rejections."""
import os
import sys

sys.path.insert(0, os.environ["PAM_E2E_LIB"])
from wsclient import *  # noqa: E402,F403
import hashlib  # noqa: E402
import hmac  # noqa: E402
import time  # noqa: E402

SECRET = b"e2e-resume-secret-0123456789abcdef"


def sign(session, expires):
    message = b"pam.websocket.resume.v1\0" + session.encode() + b":" + str(expires).encode()
    return "%d.%s" % (expires, hmac.new(SECRET, message, hashlib.sha256).hexdigest())


def rejected(host, port, query):
    c = Client(host, port, path="/ws?" + query, expect_status=401)
    check(c.body == b'{"error":"Unauthorized","message":"WebSocket reconnection requires a valid server-issued resume token"}',
          "401 body %r" % c.body)


def test(host, port):
    first = Client(host, port)
    welcome = first.expect_event("welcome")
    session, token = welcome["id"], welcome["resumeToken"]
    expires = int(token.split(".")[0])
    check(abs(expires - (time.time() + 600)) < 30, "token expiry %d" % expires)
    check(token == sign(session, expires), "token signature %r" % token)
    first.send_event("context")
    check(first.expect_event("context")["resumeToken"] == token, "context carries the token")

    resumed = Client(host, port, path="/ws?sessionId=%s&resumeToken=%s" % (session, token))
    check(resumed.expect_event("welcome")["id"] == session, "resumed session keeps its id")
    first.expect_close(1000, reason="session replaced")
    resumed.send_event("echo", "resumed")
    check(resumed.expect_event("echo") == "resumed", "resumed session works")
    first.close()
    first.shutdown()
    if not REFERENCE:
        # the replaced connection ending must not tear down the resumed session
        # (the reference dispatches its Disconnect and drops the new handlers)
        time.sleep(0.2)
        resumed.send_event("echo", "still")
        check(resumed.expect_event("echo") == "still", "resumed session survives the old one")

    # a token signed for a session can be used with any valid id format only for that session
    other = Client(host, port)
    other_id = other.expect_event("welcome")["id"]
    rejected(host, port, "sessionId=%s&resumeToken=%s" % (other_id, token))
    rejected(host, port, "sessionId=%s" % session)
    rejected(host, port, "resumeToken=%s" % token)
    rejected(host, port, "sessionId=%s&resumeToken=%s" % (session, token[:-1] + ("0" if token[-1] != "0" else "1")))
    rejected(host, port, "sessionId=%s&resumeToken=%s" % (session, sign(session, int(time.time()) - 5)))
    rejected(host, port, "sessionId=a%%20b&resumeToken=%s" % sign("a%20b", expires))
    # a forged but well signed session id is accepted (the secret is the authority)
    custom = Client(host, port, path="/ws?sessionId=device-42&resumeToken=%s" % sign("device-42", expires))
    check(custom.expect_event("welcome")["id"] == "device-42", "server-signed custom id")


main(test)
