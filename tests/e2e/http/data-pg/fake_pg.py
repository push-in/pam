#!/usr/bin/env python3
"""A tiny fake Postgres server for pam-pg tests (stdlib only, localhost only).

Usage: fake_pg.py AUTH [PORT_FILE]
  (FAKE_PG_CERT / FAKE_PG_KEY: answer SSLRequest with TLS)
  AUTH: trust | cleartext | md5 | scram   (user "pam", password "secret")
Listens on 127.0.0.1 on a random port, writes the port to PORT_FILE (or
stdout) and serves until killed. It answers a handful of canned statements
through both the simple and the extended query protocols.
"""
import base64
import hashlib
import hmac
import os
import socketserver
import ssl
import struct
import sys
import threading

USER, PASSWORD = "pam", "secret"
AUTH = sys.argv[1] if len(sys.argv) > 1 else "trust"
INT4, TEXT = 23, 25


def msg(kind, body=b""):
    return kind + struct.pack("!I", len(body) + 4) + body


def cstr(text):
    return text.encode() + b"\0"


def error(code, text):
    return msg(b"E", b"SERROR\0VERROR\0C" + cstr(code) + b"M" + cstr(text) + b"\0")


def row_description(columns):
    body = struct.pack("!H", len(columns))
    for name, oid in columns:
        body += cstr(name) + struct.pack("!IhIhih", 0, 0, oid, -1, -1, 0)
    return msg(b"T", body)


def data_row(values):
    body = struct.pack("!H", len(values))
    for value in values:
        if value is None:
            body += struct.pack("!i", -1)
        else:
            raw = value if isinstance(value, bytes) else str(value).encode()
            body += struct.pack("!i", len(raw)) + raw
    return msg(b"D", body)


def plan(sql):
    """(columns, rows_fn, tag_fn) or an error tuple for a statement."""
    s = " ".join(sql.strip().rstrip(";").split())
    low = s.lower()
    if low == "select $1::int + $2::int as sum":
        return [("sum", INT4)], lambda p: [[int(p[0]) + int(p[1])]], lambda n: "SELECT 1"
    if low == "select $1::text as echo":
        return [("echo", TEXT)], lambda p: [[p[0]]], lambda n: "SELECT 1"
    if low in ("select id, name from fake_rows", "select id, name from fake_rows order by id"):
        rows = [[1, "one"], [2, None], [3, "three"]]
        return [("id", INT4), ("name", TEXT)], lambda p: rows, lambda n: "SELECT 3"
    if low.startswith("insert into fake_rows"):
        return [], lambda p: [], lambda n: "INSERT 0 1"
    if low.startswith("update fake_rows"):
        return [], lambda p: [], lambda n: "UPDATE 2"
    if low in ("begin", "commit", "rollback"):
        return [], lambda p: [], lambda n: low.upper()
    if low == "select 1":
        return [("?column?", INT4)], lambda p: [[1]], lambda n: "SELECT 1"
    if low.startswith("select boom"):
        return ("42703", 'column "boom" does not exist')
    return ("42601", "syntax error at or near \"%s\"" % s[:20])


class Session(socketserver.BaseRequestHandler):
    def read(self, n):
        data = b""
        while len(data) < n:
            chunk = self.request.recv(n - len(data))
            if not chunk:
                raise EOFError
            data += chunk
        return data

    def message(self):
        kind = self.read(1)
        (length,) = struct.unpack("!I", self.read(4))
        return kind, self.read(length - 4)

    def send(self, data):
        self.request.sendall(data)

    def startup(self):
        while True:
            (length,) = struct.unpack("!I", self.read(4))
            body = self.read(length - 4)
            (code,) = struct.unpack("!I", body[:4])
            if code == 80877103:
                cert, key = os.environ.get("FAKE_PG_CERT"), os.environ.get("FAKE_PG_KEY")
                if cert and key and not isinstance(self.request, ssl.SSLSocket):
                    self.send(b"S")
                    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
                    context.load_cert_chain(cert, key)
                    self.request = context.wrap_socket(self.request, server_side=True)
                else:
                    self.send(b"N")
                continue
            parts = body[4:].split(b"\0")
            return dict(zip(parts[0::2], parts[1::2]))

    def authenticate(self, params):
        user = params.get(b"user", b"").decode()
        if AUTH == "trust":
            return True
        if AUTH == "cleartext":
            self.send(msg(b"R", struct.pack("!I", 3)))
            _, body = self.message()
            return user == USER and body.rstrip(b"\0").decode() == PASSWORD
        if AUTH == "md5":
            salt = os.urandom(4)
            self.send(msg(b"R", struct.pack("!I", 5) + salt))
            _, body = self.message()
            inner = hashlib.md5((PASSWORD + user).encode()).hexdigest()
            expected = "md5" + hashlib.md5(inner.encode() + salt).hexdigest()
            return user == USER and body.rstrip(b"\0").decode() == expected
        # SCRAM-SHA-256
        self.send(msg(b"R", struct.pack("!I", 10) + b"SCRAM-SHA-256\0\0"))
        _, body = self.message()
        mechanism, rest = body.split(b"\0", 1)
        (size,) = struct.unpack("!i", rest[:4])
        client_first = rest[4:4 + size].decode()
        assert mechanism == b"SCRAM-SHA-256" and client_first.startswith("n,,")
        bare = client_first[3:]
        client_nonce = dict(p.split("=", 1) for p in bare.split(","))["r"]
        salt, iterations = os.urandom(16), 4096
        nonce = client_nonce + base64.b64encode(os.urandom(18)).decode()
        server_first = "r=%s,s=%s,i=%d" % (nonce, base64.b64encode(salt).decode(), iterations)
        self.send(msg(b"R", struct.pack("!I", 11) + server_first.encode()))
        _, body = self.message()
        final = body.decode()
        without_proof, proof = final.rsplit(",p=", 1)
        fields = dict(p.split("=", 1) for p in without_proof.split(","))
        if fields.get("r") != nonce or fields.get("c") != "biws":
            return False
        salted = hashlib.pbkdf2_hmac("sha256", PASSWORD.encode(), salt, iterations)
        client_key = hmac.new(salted, b"Client Key", "sha256").digest()
        stored_key = hashlib.sha256(client_key).digest()
        auth = ",".join([bare, server_first, without_proof]).encode()
        signature = hmac.new(stored_key, auth, "sha256").digest()
        recovered = bytes(a ^ b for a, b in zip(base64.b64decode(proof), signature))
        if hashlib.sha256(recovered).digest() != stored_key:
            return False
        server_key = hmac.new(salted, b"Server Key", "sha256").digest()
        server_signature = base64.b64encode(hmac.new(server_key, auth, "sha256").digest())
        self.send(msg(b"R", struct.pack("!I", 12) + b"v=" + server_signature))
        return True

    def handle(self):
        try:
            params = self.startup()
            if not self.authenticate(params):
                self.send(error("28P01", 'password authentication failed for user "%s"' % params.get(b"user", b"").decode()))
                return
            self.send(msg(b"R", struct.pack("!I", 0)))
            for name, value in (("server_version", "16.0 (fake)"), ("TimeZone", "UTC"), ("client_encoding", "UTF8")):
                self.send(msg(b"S", cstr(name) + cstr(value)))
            self.send(msg(b"K", struct.pack("!II", os.getpid(), 42)))
            self.status = b"I"
            self.send(msg(b"Z", self.status))
            self.statements = {}
            self.loop()
        except (EOFError, ConnectionError):
            pass

    def run(self, sql, params, describe_only=False):
        """Returns (messages, ok)."""
        p = plan(sql)
        if isinstance(p, tuple) and len(p) == 2 and isinstance(p[0], str):
            if self.status == b"T":
                self.status = b"E"
            return error(*p), False
        columns, rows_fn, tag_fn = p
        low = " ".join(sql.split()).lower().rstrip(";")
        if self.status == b"E" and low not in ("commit", "rollback"):
            return error("25P02", "current transaction is aborted, commands ignored until end of transaction block"), False
        out = b""
        rows = rows_fn(params)
        for row in rows:
            out += data_row(row)
        out += msg(b"C", cstr(tag_fn(len(rows))))
        if low == "begin":
            self.status = b"T"
        elif low in ("commit", "rollback"):
            self.status = b"I"
        return out, True

    def loop(self):
        failed = False
        while True:
            kind, body = self.message()
            if kind == b"X":
                return
            if kind == b"Q":
                sql = body.rstrip(b"\0").decode()
                p = plan(sql)
                if not isinstance(p, tuple) or not isinstance(p[0], str):
                    self.send(row_description(p[0])) if p[0] else None
                out, _ = self.run(sql, [])
                self.send(out + msg(b"Z", self.status))
            elif kind == b"P":
                name, rest = body.split(b"\0", 1)
                query = rest.split(b"\0", 1)[0].decode()
                if failed:
                    continue
                p = plan(query)
                if isinstance(p, tuple) and isinstance(p[0], str):
                    self.send(error(*p))
                    if self.status == b"T":
                        self.status = b"E"
                    failed = True
                    continue
                self.statements[name] = query
                self.send(msg(b"1"))
            elif kind == b"D":
                if failed:
                    continue
                name = body[1:].rstrip(b"\0")
                columns = plan(self.statements[name])[0]
                count = self.statements[name].count("$")
                self.send(msg(b"t", struct.pack("!H", count) + struct.pack("!I", 0) * count))
                self.send(row_description(columns) if columns else msg(b"n"))
            elif kind == b"B":
                if failed:
                    continue
                portal, rest = body.split(b"\0", 1)
                name, rest = rest.split(b"\0", 1)
                (nformats,) = struct.unpack("!H", rest[:2])
                rest = rest[2 + 2 * nformats:]
                (nparams,) = struct.unpack("!H", rest[:2])
                rest = rest[2:]
                values = []
                for _ in range(nparams):
                    (size,) = struct.unpack("!i", rest[:4])
                    rest = rest[4:]
                    if size < 0:
                        values.append(None)
                    else:
                        values.append(rest[:size].decode())
                        rest = rest[size:]
                if name not in self.statements:
                    self.send(error("26000", 'prepared statement "%s" does not exist' % name.decode()))
                    failed = True
                    continue
                self.portal = (self.statements[name], values)
                self.send(msg(b"2"))
            elif kind == b"E":
                if failed:
                    continue
                sql, values = self.portal
                out, ok = self.run(sql, values)
                self.send(out)
                failed = not ok
            elif kind == b"C":
                if not failed:
                    self.statements.pop(body[1:].rstrip(b"\0"), None)
                    self.send(msg(b"3"))
            elif kind == b"S":
                failed = False
                self.send(msg(b"Z", self.status))
            elif kind == b"f":
                pass
            else:
                self.send(error("08P01", "unsupported message"))


class Server(socketserver.ThreadingTCPServer):
    daemon_threads = True
    allow_reuse_address = True


def main():
    server = Server(("127.0.0.1", 0), Session)
    port = str(server.server_address[1])
    if len(sys.argv) > 2:
        with open(sys.argv[2] + ".tmp", "w") as handle:
            handle.write(port)
        os.rename(sys.argv[2] + ".tmp", sys.argv[2])
    else:
        print(port, flush=True)
    threading.Thread(target=server.serve_forever, daemon=True).start()
    try:
        threading.Event().wait()
    except KeyboardInterrupt:
        pass


if __name__ == "__main__":
    main()
