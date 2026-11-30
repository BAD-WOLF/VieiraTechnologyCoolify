"""Servers for ServiceProbeTest, one per kind of answer, on free ports of 127.0.0.1.

    python3 servers.py <ports file> <certificate> <key>

Writes {"banner": port, "error": port, "binary": port, "tls": port, "silent": port, "https": port,
"slow": port, "warming": port, "closed": port} to the ports file once every server listens, then
serves until it is stopped.
"""

import http.server
import json
import os
import socket
import ssl
import sys
import threading
import time


def listen():
    sock = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    sock.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
    sock.bind(("127.0.0.1", 0))
    sock.listen(16)
    return sock


def serve(sock, answer):
    def loop():
        while True:
            conn, _ = sock.accept()
            threading.Thread(target=answer, args=(conn,), daemon=True).start()

    threading.Thread(target=loop, daemon=True).start()


def banner(conn):
    # Speaks first, like SMTP, FTP, SSH or MySQL.
    conn.sendall(b"220 mail.example ESMTP ready\r\n")
    time.sleep(2)
    conn.close()


def error(conn):
    # Answers whatever it gets with something that is not HTTP, like Redis.
    conn.recv(4096)
    conn.sendall(b"-ERR unknown command 'GET'\r\n")
    conn.close()


def binary(conn):
    # Answers with bytes that are not text, like the protocol of a database.
    conn.recv(4096)
    conn.sendall(bytes([0, 1, 2, 3, 0xFE, 0xFF, 7, 8]) * 6)
    conn.close()


def tls(conn):
    # A TLS server that turns away what is not a handshake it accepts: an alert record.
    conn.recv(4096)
    conn.sendall(bytes([0x15, 0x03, 0x03, 0x00, 0x02, 0x02, 0x46]))
    conn.close()


def silent(conn):
    conn.recv(4096)
    time.sleep(30)
    conn.close()


class Hello(http.server.BaseHTTPRequestHandler):
    # Like Apache (RequestReadTimeout), a request that does not come in a few seconds is dropped.
    timeout = 4

    def do_GET(self):
        self.send_response(200)
        self.send_header("Content-Length", "2")
        self.end_headers()
        self.wfile.write(b"ok")

    def log_message(self, *args):
        pass


class Slow(Hello):
    # Every answer takes 2 seconds, like an application on a small share of CPU.
    def do_GET(self):
        time.sleep(2)
        super().do_GET()


class Warming(Hello):
    # The first answer takes 6 seconds (an application that warms up), the next ones are quick.
    started = []

    def do_GET(self):
        if not Warming.started:
            Warming.started.append(True)
            time.sleep(6)
        super().do_GET()


class Quiet(http.server.ThreadingHTTPServer):
    # A probe that stops waiting closes the connection: nothing to report.
    def handle_error(self, request, client_address):
        pass


def http_server(handler):
    server = Quiet(("127.0.0.1", 0), handler)
    threading.Thread(target=server.serve_forever, daemon=True).start()
    return server.server_address[1]


def main():
    ports_file, certificate, key = sys.argv[1:4]
    ports = {}
    for name, answer in (("banner", banner), ("error", error), ("binary", binary), ("tls", tls), ("silent", silent)):
        sock = listen()
        ports[name] = sock.getsockname()[1]
        serve(sock, answer)

    https = Quiet(("127.0.0.1", 0), Hello)
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    context.load_cert_chain(certificate, key)
    https.socket = context.wrap_socket(https.socket, server_side=True)
    ports["https"] = https.server_address[1]
    threading.Thread(target=https.serve_forever, daemon=True).start()

    ports["slow"] = http_server(Slow)
    ports["warming"] = http_server(Warming)

    closed = listen()
    ports["closed"] = closed.getsockname()[1]
    closed.close()

    with open(ports_file + ".tmp", "w") as handle:
        json.dump(ports, handle)
    os.replace(ports_file + ".tmp", ports_file)
    while True:
        time.sleep(3600)


main()
