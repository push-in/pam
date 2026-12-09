"""Minimal RFC 6455 WebSocket client for the e2e suite (python3 stdlib only).

Speaks raw frames so tests can send what a browser never would: fragments,
unmasked frames, bad close codes, oversized payloads. Supports the
permessage-deflate extension (RFC 7692) through zlib.
"""

import base64
import hashlib
import json
import os
import socket
import struct
import sys
import time
import zlib

REFERENCE = os.environ.get("PAM_E2E_REFERENCE") == "1"

GUID = b"258EAFA5-E914-47DA-95CA-C5AB0DC85B11"

CONT, TEXT, BINARY, CLOSE, PING, PONG = 0x0, 0x1, 0x2, 0x8, 0x9, 0xA


class Closed(Exception):
    """The TCP connection ended."""


class Failure(Exception):
    pass


def check(condition, message):
    if not condition:
        raise Failure(message)


class Frame:
    def __init__(self, fin, rsv1, opcode, payload):
        self.fin, self.rsv1, self.opcode, self.payload = fin, rsv1, opcode, payload

    def close_code(self):
        if self.opcode != CLOSE or len(self.payload) < 2:
            return None
        return struct.unpack("!H", self.payload[:2])[0]

    def close_reason(self):
        return self.payload[2:].decode("utf-8", "replace")

    def __repr__(self):
        return "Frame(fin=%s rsv1=%s op=%d len=%d %r)" % (
            self.fin, self.rsv1, self.opcode, len(self.payload), self.payload[:60])


def http_request(host, port, path, headers, method="GET"):
    """Sends a raw HTTP/1.1 request; returns (socket, status, headers dict, leftover bytes)."""
    sock = socket.create_connection((host, port), timeout=10)
    lines = ["%s %s HTTP/1.1" % (method, path), "Host: %s:%d" % (host, port)]
    for name, value in headers:
        lines.append("%s: %s" % (name, value))
    sock.sendall(("\r\n".join(lines) + "\r\n\r\n").encode("latin-1"))
    data = b""
    while b"\r\n\r\n" not in data:
        chunk = sock.recv(65536)
        if not chunk:
            raise Closed("connection closed before the response head: %r" % data)
        data += chunk
    head, rest = data.split(b"\r\n\r\n", 1)
    head_lines = head.decode("latin-1").split("\r\n")
    status = int(head_lines[0].split(" ")[1])
    response_headers = {}
    for line in head_lines[1:]:
        name, _, value = line.partition(":")
        response_headers[name.strip().lower()] = value.strip()
    return sock, status, response_headers, rest


def read_body(sock, headers, rest):
    length = int(headers.get("content-length", "0"))
    body = rest
    while len(body) < length:
        chunk = sock.recv(65536)
        if not chunk:
            break
        body += chunk
    return body[:length]


def http_post(host, port, path):
    """An empty POST on its own connection; returns (status, body bytes)."""
    sock, status, headers, rest = http_request(
        host, port, path, [("Content-Length", "0"), ("Connection", "close")], method="POST")
    try:
        return status, read_body(sock, headers, rest)
    finally:
        sock.close()


class Client:
    def __init__(self, host, port, path="/ws", headers=None, extensions=None, key=None, version="13",
                 expect_status=101):
        self.key = key or base64.b64encode(os.urandom(16)).decode()
        request_headers = [
            ("Upgrade", "websocket"),
            ("Connection", "Upgrade"),
            ("Sec-WebSocket-Key", self.key),
            ("Sec-WebSocket-Version", version),
        ]
        if extensions:
            request_headers.append(("Sec-WebSocket-Extensions", extensions))
        request_headers.extend(headers or [])
        self.sock, self.status, self.headers, self.buffer = http_request(host, port, path, request_headers)
        self.body = b""
        self.deflate = False
        if self.status != 101:
            self.body = read_body(self.sock, self.headers, self.buffer)
            check(self.status == expect_status, "status %d != %d: %r" % (self.status, expect_status, self.body))
            return
        check(expect_status == 101, "expected status %d, got 101" % expect_status)
        accept = base64.b64encode(hashlib.sha1(self.key.encode() + GUID).digest()).decode()
        check(self.headers.get("sec-websocket-accept") == accept, "bad accept header: %r" % self.headers)
        check(self.headers.get("upgrade", "").lower() == "websocket", "bad upgrade header: %r" % self.headers)
        negotiated = self.headers.get("sec-websocket-extensions")
        if negotiated:
            params = [p.strip() for p in negotiated.split(";")]
            check(params[0] == "permessage-deflate", "unexpected extension %r" % negotiated)
            self.deflate = True
            self.server_no_context = "server_no_context_takeover" in params
            self.client_no_context = "client_no_context_takeover" in params
            self.inflater = zlib.decompressobj(-15)
            self.deflater = zlib.compressobj(6, zlib.DEFLATED, -15)

    # ---- raw frames ----

    def send_frame(self, opcode, payload=b"", fin=True, rsv1=False, mask=True, length_override=None):
        if isinstance(payload, str):
            payload = payload.encode()
        first = (0x80 if fin else 0) | (0x40 if rsv1 else 0) | opcode
        length = len(payload) if length_override is None else length_override
        mask_bit = 0x80 if mask else 0
        if length < 126:
            head = struct.pack("!BB", first, mask_bit | length)
        elif length < 65536:
            head = struct.pack("!BBH", first, mask_bit | 126, length)
        else:
            head = struct.pack("!BBQ", first, mask_bit | 127, length)
        if mask:
            key = os.urandom(4)
            body = bytes(b ^ key[i % 4] for i, b in enumerate(payload)) if len(payload) < 4096 else _mask_fast(payload, key)
            self.sock.sendall(head + key + body)
        else:
            self.sock.sendall(head + payload)

    def _read_exact(self, n):
        while len(self.buffer) < n:
            try:
                chunk = self.sock.recv(max(65536, n - len(self.buffer)))
            except ConnectionResetError:
                chunk = b""
            if not chunk:
                raise Closed("connection closed (wanted %d bytes, have %d)" % (n, len(self.buffer)))
            self.buffer += chunk
        data, self.buffer = self.buffer[:n], self.buffer[n:]
        return data

    def recv_frame(self, timeout=10):
        self.sock.settimeout(timeout)
        b0, b1 = self._read_exact(2)
        length = b1 & 0x7F
        check(not (b1 & 0x80), "server frames must not be masked")
        if length == 126:
            length = struct.unpack("!H", self._read_exact(2))[0]
        elif length == 127:
            length = struct.unpack("!Q", self._read_exact(8))[0]
        payload = self._read_exact(length)
        return Frame(bool(b0 & 0x80), bool(b0 & 0x40), b0 & 0x0F, payload)

    # ---- messages ----

    def send_text(self, text, compress=None):
        self._send_message(TEXT, text.encode() if isinstance(text, str) else text, compress)

    def send_binary(self, data, compress=None):
        self._send_message(BINARY, data, compress)

    def send_event(self, event, data=None, id=None):
        message = {"event": event, "data": data}
        if id is not None:
            message["id"] = id
        self.send_text(json.dumps(message))

    def _send_message(self, opcode, payload, compress):
        if compress is None:
            compress = self.deflate
        if compress:
            if self.client_no_context:
                self.deflater = zlib.compressobj(6, zlib.DEFLATED, -15)
            data = self.deflater.compress(payload) + self.deflater.flush(zlib.Z_SYNC_FLUSH)
            check(data.endswith(b"\x00\x00\xff\xff"), "deflate tail")
            self.send_frame(opcode, data[:-4], rsv1=True)
        else:
            self.send_frame(opcode, payload)

    def recv_message(self, timeout=10, skip_pings=True):
        """Next data message as (opcode, payload); control frames other than ping raise via Frame."""
        parts, opcode, compressed = [], None, False
        while True:
            frame = self.recv_frame(timeout)
            if frame.opcode == PING and skip_pings:
                continue
            if frame.opcode in (CLOSE, PONG, PING):
                return frame.opcode, frame
            if frame.opcode != CONT:
                opcode, compressed = frame.opcode, frame.rsv1
            parts.append(frame.payload)
            if frame.fin:
                break
        payload = b"".join(parts)
        if compressed:
            if self.server_no_context:
                self.inflater = zlib.decompressobj(-15)
            payload = self.inflater.decompress(payload + b"\x00\x00\xff\xff")
        self.last_compressed = compressed
        return opcode, payload

    def recv_event(self, timeout=10):
        opcode, payload = self.recv_message(timeout)
        check(opcode == TEXT, "expected a text message, got opcode %d %r" % (opcode, payload))
        return json.loads(payload)

    def expect_event(self, name, timeout=10):
        message = self.recv_event(timeout)
        check(message.get("event") == name, "expected event %r, got %r" % (name, message))
        return message.get("data")

    def expect_close(self, code=None, timeout=10, reason=None):
        """Reads until a close frame; returns it (or None when TCP closed without one).

        The Rust reference drops the close frames it queues while a session
        ends (the writer task is aborted first), so against it a bare TCP
        close is accepted; every other binary must send the close frame.
        """
        while True:
            try:
                frame = self.recv_frame(timeout)
            except Closed:
                check(code is None or REFERENCE, "connection closed without a close frame (wanted %s)" % code)
                return None
            if frame.opcode == CLOSE:
                if code is not None:
                    check(frame.close_code() == code, "close code %s != %s (%r)" % (frame.close_code(), code, frame))
                if reason is not None:
                    check(frame.close_reason() == reason, "close reason %r != %r" % (frame.close_reason(), reason))
                return frame

    def expect_eof(self, timeout=10):
        self.sock.settimeout(timeout)
        try:
            while True:
                if self.buffer:
                    self.buffer = b""
                chunk = self.sock.recv(65536)
                if not chunk:
                    return
        except ConnectionResetError:
            return

    def close(self, code=1000, reason=b""):
        try:
            self.send_frame(CLOSE, struct.pack("!H", code) + reason)
        except OSError:
            pass

    def shutdown(self):
        try:
            self.sock.close()
        except OSError:
            pass


def _mask_fast(payload, key):
    n = len(payload)
    k = int.from_bytes((key * ((n + 3) // 4))[:n], "big")
    return (int.from_bytes(payload, "big") ^ k).to_bytes(n, "big")


def main(test):
    """Runs test(host, port) from argv; exit code 1 and a message on failure."""
    host, port = sys.argv[1], int(sys.argv[2])
    try:
        test(host, port)
    except (Failure, Closed, OSError, ValueError) as error:
        print("FAIL: %s: %s" % (type(error).__name__, error), file=sys.stderr)
        sys.exit(1)
