#!/usr/bin/env bash
# shellcheck disable=SC2016 # the inner bash expands its own arguments
# Tells which protocol a TCP port of a service speaks, the way a reverse proxy would find out,
# and how an HTTP server answers each Host it may be reached by.
#
#   probe-service.sh <host> <port> [<Host header>...]
#
# Prints "protocol <name> [<what it answered>]", then for HTTP one "status <Host> <code>" per
# Host header. Names: http, https (HTTP inside TLS), fastcgi (answers a FastCGI request), tcp (a
# server that speaks first or answered the HTTP request with something else), silent (accepts
# connections and says nothing), closed (refuses connections). Nothing depends on what the
# service is: only on what it answers.
set -u

HOST=${1:?usage: probe-service.sh <host> <port> [<Host header>...]}
PORT=${2:?usage: probe-service.sh <host> <port> [<Host header>...]}
shift 2
[ $# -gt 0 ] || set -- "$HOST"
WAIT=${PROBE_TIMEOUT:-5}

# Bytes a connection gets back for what is sent (printf format), shown as printable text.
exchange() {
    timeout "$WAIT" bash -c 'exec 3<>"/dev/tcp/$0/$1" || exit 1; [ -n "$2" ] && printf "$2" >&3; head -c 48 <&3' "$HOST" "$PORT" "$1" 2>/dev/null
}

status() {
    curl -s -o /dev/null -w '%{http_code}' --max-time "$WAIT" --http1.1 -H "Host: $1" -H 'User-Agent: hostrema-probe' "$2://$HOST:$PORT/" 2>/dev/null
}

if ! timeout "$WAIT" bash -c 'exec 3<>"/dev/tcp/$0/$1"' "$HOST" "$PORT" 2>/dev/null; then
    echo 'protocol closed'
    exit 0
fi

code=$(status "$1" http)
if [ -n "$code" ] && [ "$code" != 000 ]; then
    echo 'protocol http'
    for name in "$@"; do
        echo "status $name $(status "$name" http)"
    done
    exit 0
fi

code=$(curl -s -k -o /dev/null -w '%{http_code}' --max-time "$WAIT" "https://$HOST:$PORT/" 2>/dev/null)
if [ -n "$code" ] && [ "$code" != 000 ]; then
    echo 'protocol https'
    exit 0
fi

# A FastCGI request without a script (BEGIN_REQUEST as responder, empty PARAMS and STDIN): a
# FastCGI server answers with its records (STDOUT 6, STDERR 7 or END_REQUEST 3), runs nothing.
reply=$(exchange '\x01\x01\x00\x01\x00\x08\x00\x00\x00\x01\x00\x00\x00\x00\x00\x00\x01\x04\x00\x01\x00\x00\x00\x00\x01\x05\x00\x01\x00\x00\x00\x00' | head -c 2 | od -An -tx1 | tr -d ' \n')
if [ "$reply" = 0106 ] || [ "$reply" = 0107 ] || [ "$reply" = 0103 ]; then
    echo 'protocol fastcgi'
    exit 0
fi

banner=$(exchange '' | tr -c '[:print:]' '.')
if [ -n "$banner" ]; then
    echo "protocol tcp $banner"
    exit 0
fi
reply=$(exchange 'GET / HTTP/1.1\r\nHost: probe\r\n\r\n' | tr -c '[:print:]' '.')
if [ -n "$reply" ]; then
    echo "protocol tcp $reply"
    exit 0
fi
echo 'protocol silent'
