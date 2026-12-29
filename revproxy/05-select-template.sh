#!/bin/sh
# Select HTTP or HTTPS template before nginx's envsubst entrypoint runs.
# When HTTPS is requested but certificate/key files are missing, fall back
# to HTTP only (matching the documented behavior).
set -eu

SRC_DIR=/usr/local/share/nginx-templates
DST_DIR=/etc/nginx/templates
DST="$DST_DIR/default.conf.template"
MODE="${REVPROXY_MODE:-https}"

required="SERVER_NAME UPSTREAM_URL"
case "$MODE" in
    mid) required="$required MID_PORT" ;;
    https) required="$required HTTP_PORT HTTPS_PORT" ;;
    *) required="$required HTTP_PORT" ;;
esac
missing=""
for v in $required; do
    eval "val=\${$v:-}"
    [ -n "$val" ] || missing="$missing $v"
done
if [ -n "$missing" ]; then
    echo "ERROR: missing required revproxy environment variable(s):$missing" >&2
    echo "ERROR: your docker-compose.override.yml may be for the old nginx-proxy setup; please migrate it to the new revproxy template (see doc/operation.md)." >&2
    exit 1
fi

mkdir -p "$DST_DIR"

if [ "$MODE" = "https" ]; then
    CERT="/etc/nginx/certs/${SERVER_NAME}.crt"
    KEY="/etc/nginx/certs/${SERVER_NAME}.key"
    if [ -s "$CERT" ] && [ -s "$KEY" ]; then
        SRC="$SRC_DIR/https.conf.template"
    else
        echo "WARN: certificate or key not found ($CERT, $KEY); starting with HTTP only" >&2
        SRC="$SRC_DIR/http.conf.template"
    fi
elif [ "$MODE" = "mid" ]; then
    SRC="$SRC_DIR/mid.conf.template"
else
    SRC="$SRC_DIR/http.conf.template"
fi

TMP=$(mktemp "$DST_DIR/.default.conf.template.XXXXXX")
cp "$SRC" "$TMP"
mv -f "$TMP" "$DST"
