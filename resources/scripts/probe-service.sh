#!/usr/bin/env bash
# shellcheck disable=SC2016 # the inner bash expands its own arguments
# Tells which protocol a TCP port of a service speaks, the way a reverse proxy would find out,
# and how an HTTP server answers each Host it may be reached by.
#
#   probe-service.sh <host> <port> [<Host header>...]
#
# Prints "protocol <name> [<what it answered>]", then for HTTP one "status <Host> <code>" per
# Host header. Names: http, https (TLS: HTTP inside it), fastcgi (answers a FastCGI request), tcp
# (a server that speaks first or answered the HTTP request with something else), silent (accepts
# connections and says nothing), closed (refuses connections). Nothing depends on what the
# service is: only on what it answers.
#
# It runs in the helper image, on Alpine: only what BusyBox has as well (its tr, for one, has no
# [:print:] and would make a text answer look binary).
set -u

HOST=${1:?usage: probe-service.sh <host> <port> [<Host header>...]}
PORT=${2:?usage: probe-service.sh <host> <port> [<Host header>...]}
shift 2
[ $# -gt 0 ] || set -- "$HOST"
WAIT=${PROBE_TIMEOUT:-5}
# An HTTP server may take long to answer its first requests (an application that warms up on a
# small share of CPU): it speaks HTTP all the same.
HTTP_WAIT=${PROBE_HTTP_TIMEOUT:-20}

# The first bytes a connection gets back for what is sent (printf format), in hexadecimal: what
# one read returns, written at once (a server may say little and keep the connection open, and
# what a killed reader kept in its buffer would be lost).
exchange() {
    timeout "$WAIT" bash -c 'exec 3<>"/dev/tcp/$0/$1" || exit 1; [ -n "$2" ] && printf "$2" >&3; exec dd bs=48 count=1 <&3 2>/dev/null' "$HOST" "$PORT" "$1" 2>/dev/null |
        od -An -v -tx1 | tr -d ' \n'
}

# Those bytes as text: printable ASCII as it is, any other byte as a dot.
text() {
    local hex=$1 out='' code char
    while [ -n "$hex" ]; do
        code=$((16#${hex:0:2}))
        if [ "$code" -ge 32 ] && [ "$code" -le 126 ]; then
            printf -v char '%b' "\\$(printf '%03o' "$code")"
            out+=$char
        else
            out+=.
        fi
        hex=${hex:2}
    done
    printf '%s' "$out"
}

status() {
    curl -s -o /dev/null -w '%{http_code}' --connect-timeout "$WAIT" --max-time "$HTTP_WAIT" --http1.1 -H "Host: $1" -H 'User-Agent: hostrema-probe' "$2://$HOST:$PORT/" 2>/dev/null
}

http() {
    echo 'protocol http'
    for name in "$@"; do
        echo "status $name $(status "$name" http)"
    done
    exit 0
}

if ! timeout "$WAIT" bash -c 'exec 3<>"/dev/tcp/$0/$1"' "$HOST" "$PORT" 2>/dev/null; then
    echo 'protocol closed'
    exit 0
fi

code=$(status "$1" http)
if [ -n "$code" ] && [ "$code" != 000 ]; then
    http "$@"
fi

code=$(curl -s -k -o /dev/null -w '%{http_code}' --max-time "$WAIT" "https://$HOST:$PORT/" 2>/dev/null)
if [ -n "$code" ] && [ "$code" != 000 ]; then
    echo 'protocol https'
    exit 0
fi

# A FastCGI request without a script (BEGIN_REQUEST as responder, empty PARAMS and STDIN): a
# FastCGI server answers with its records (STDOUT 6, STDERR 7 or END_REQUEST 3), runs nothing.
reply=$(exchange '\x01\x01\x00\x01\x00\x08\x00\x00\x00\x01\x00\x00\x00\x00\x00\x00\x01\x04\x00\x01\x00\x00\x00\x00\x01\x05\x00\x01\x00\x00\x00\x00')
case ${reply:0:4} in
    0106 | 0107 | 0103)
        echo 'protocol fastcgi'
        exit 0
        ;;
esac

# HTTP servers never speak first.
banner=$(exchange '')
if [ -n "$banner" ]; then
    echo "protocol tcp $(text "$banner")"
    exit 0
fi
reply=$(exchange 'GET / HTTP/1.1\r\nHost: probe\r\n\r\n')
case $(text "$reply") in
    # It answers HTTP, later than curl waited for.
    HTTP/*) http "$@" ;;
esac
case ${reply:0:4} in
    # A TLS record (an alert, a handshake): TLS on this port, slower than curl waited for.
    1503 | 1603)
        echo 'protocol https'
        exit 0
        ;;
esac
if [ -n "$reply" ]; then
    echo "protocol tcp $(text "$reply")"
    exit 0
fi
echo 'protocol silent'
