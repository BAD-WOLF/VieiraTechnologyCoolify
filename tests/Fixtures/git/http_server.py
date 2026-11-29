#!/usr/bin/env python3
"""Smart HTTP Git server for the tests: git http-backend behind per-repository rules.

    http_server.py <root> <port file> [<rules json>]

Rules, by repository path under <root> (e.g. "owner/app.git"):
    {"token": "secret"}               basic authentication with that password (401 without it)
    {"forbidden_tokens": ["other"]}  those passwords get 403
    {"fail": 2}                       the first 2 requests get 503
    {"delay": 3}                      every request waits 3 seconds
"""
import base64
import json
import os
import subprocess
import sys
import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

ROOT = sys.argv[1]
PORT_FILE = sys.argv[2]
RULES = json.load(open(sys.argv[3])) if len(sys.argv) > 3 else {}
COUNTERS = {}
LOCK = threading.Lock()


def read_chunked(stream):
    body = b''
    while True:
        size = int(stream.readline().strip() or b'0', 16)
        if size == 0:
            stream.readline()
            return body
        body += stream.read(size)
        stream.readline()


class Handler(BaseHTTPRequestHandler):
    protocol_version = 'HTTP/1.1'

    def log_message(self, *args):
        pass

    def reply(self, status, body, headers=()):
        self.send_response(status)
        for key, value in headers:
            if key.lower() != 'content-length':
                self.send_header(key, value)
        self.send_header('Content-Length', str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def handle_any(self):
        path, _, query = self.path.partition('?')
        repo = next((name for name in RULES if path == '/' + name or path.startswith('/' + name + '/')), None)
        rule = RULES.get(repo, {}) if repo else {}
        if rule.get('delay'):
            time.sleep(rule['delay'])
        if rule.get('fail'):
            with LOCK:
                seen = COUNTERS.get(repo, 0)
                COUNTERS[repo] = seen + 1
            if seen < rule['fail']:
                return self.reply(503, b'unavailable\n')
        if 'token' in rule or 'forbidden_tokens' in rule:
            header = self.headers.get('Authorization', '')
            password = None
            if header.startswith('Basic '):
                password = base64.b64decode(header[6:]).decode().partition(':')[2]
            if password in rule.get('forbidden_tokens', []):
                return self.reply(403, b'forbidden\n')
            if password is None or password != rule.get('token'):
                return self.reply(401, b'authentication required\n', [('WWW-Authenticate', 'Basic realm="git"')])
        if self.headers.get('Transfer-Encoding', '').lower() == 'chunked':
            body = read_chunked(self.rfile)
        else:
            length = int(self.headers.get('Content-Length') or 0)
            body = self.rfile.read(length) if length else b''
        env = dict(os.environ, GIT_PROJECT_ROOT=ROOT, GIT_HTTP_EXPORT_ALL='1', PATH_INFO=path, QUERY_STRING=query,
                   REQUEST_METHOD=self.command, CONTENT_TYPE=self.headers.get('Content-Type', ''),
                   CONTENT_LENGTH=str(len(body)), REMOTE_ADDR='127.0.0.1')
        if self.headers.get('Git-Protocol'):
            env['GIT_PROTOCOL'] = self.headers['Git-Protocol']
        if self.headers.get('Content-Encoding'):
            env['HTTP_CONTENT_ENCODING'] = self.headers['Content-Encoding']
        result = subprocess.run(['git', 'http-backend'], input=body, env=env, capture_output=True)
        head, _, rest = result.stdout.partition(b'\r\n\r\n')
        status, headers = 200, []
        for line in head.split(b'\r\n'):
            if not line:
                continue
            key, _, value = line.partition(b':')
            if key.lower() == b'status':
                status = int(value.strip().split()[0])
            else:
                headers.append((key.decode(), value.strip().decode()))
        self.reply(status, rest, headers)

    do_GET = handle_any
    do_POST = handle_any


server = ThreadingHTTPServer(('127.0.0.1', 0), Handler)
with open(PORT_FILE + '.tmp', 'w') as handle:
    handle.write(str(server.server_address[1]))
os.replace(PORT_FILE + '.tmp', PORT_FILE)
server.serve_forever()
