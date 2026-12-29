#!/bin/bash
#
# E2E test of revproxy/templates/*.conf.template using the official
# nginx:stable image (single-stage and chained/multi-stage).
#
# Usage: test/revproxy-e2e.sh

set -eu -o pipefail

TOP=$(cd "$(dirname "$0")/.." && pwd)
TEMPLATES="$TOP/revproxy/templates"
IMAGE="${NGINX_IMAGE:-nginx:stable}"
NET="nc-revproxy-test-$$"
WORK=$(mktemp -d)
PASS=0
FAIL=0

cleanup() {
    docker rm -f "$NET-front" "$NET-mid" "$NET-http" "$NET-up" > /dev/null 2>&1 || true
    docker network rm "$NET" > /dev/null 2>&1 || true
    rm -rf "$WORK"
}
trap cleanup EXIT

check() {
    local desc="$1"; shift
    if "$@"; then
        echo "  PASS: $desc"
        PASS=$((PASS + 1))
    else
        echo "  FAIL: $desc"
        FAIL=$((FAIL + 1))
    fi
}

echo "### setup ($IMAGE)"
docker network create "$NET" > /dev/null
mkdir -p "$WORK/certs"
docker run --rm -v "$WORK/certs:/certs" --entrypoint openssl "$IMAGE" \
    req -x509 -newkey rsa:2048 -nodes -days 1 \
    -subj "/CN=revproxy.test" \
    -addext "subjectAltName=DNS:revproxy.test" \
    -keyout /certs/revproxy.test.key -out /certs/revproxy.test.crt 2> /dev/null

cat > "$WORK/upstream.conf" <<'EOF'
server {
    listen 8080;
    client_max_body_size 0;
    location / {
        add_header X-Powered-By "PHP/8.5-test" always;
        return 200 "host=$http_host|realip=$http_x_real_ip|xff=$http_x_forwarded_for|proto=$http_x_forwarded_proto|fhost=$http_x_forwarded_host\n";
    }
    location = /upload {
        client_max_body_size 0;
        add_header X-Powered-By "PHP/8.5-test" always;
        return 200 "len=$http_content_length\n";
    }
}
EOF

docker run -d --name "$NET-up" --network "$NET" \
    -v "$WORK/upstream.conf:/etc/nginx/conf.d/default.conf:ro" \
    "$IMAGE" > /dev/null

# HTTP-only front proxy (single-stage)
docker run -d --name "$NET-http" --network "$NET" \
    -p 127.0.0.1::58080 \
    -e SERVER_NAME=revproxy.test -e HTTP_PORT=58080 \
    -e UPSTREAM_URL="http://$NET-up:8080" \
    -e 'NGINX_ENVSUBST_FILTER=^(SERVER_NAME|HTTP_PORT|HTTPS_PORT|UPSTREAM_URL|MID_PORT)$' \
    -v "$TEMPLATES/http.conf.template:/etc/nginx/templates/default.conf.template:ro" \
    "$IMAGE" > /dev/null
P_HTTP=$(docker port "$NET-http" 58080/tcp | sed 's/.*://')

# HTTPS front proxy (single-stage)
docker run -d --name "$NET-front" --network "$NET" \
    -p 127.0.0.1::58080 -p 127.0.0.1::58443 \
    -e SERVER_NAME=revproxy.test -e HTTP_PORT=58080 -e HTTPS_PORT=58443 \
    -e UPSTREAM_URL="http://$NET-up:8080" \
    -e 'NGINX_ENVSUBST_FILTER=^(SERVER_NAME|HTTP_PORT|HTTPS_PORT|UPSTREAM_URL|MID_PORT)$' \
    -v "$TEMPLATES/https.conf.template:/etc/nginx/templates/default.conf.template:ro" \
    -v "$WORK/certs:/etc/nginx/certs:ro" \
    "$IMAGE" > /dev/null
P_FRONT_HTTP=$(docker port "$NET-front" 58080/tcp | sed 's/.*://')
P_FRONT_HTTPS=$(docker port "$NET-front" 58443/tcp | sed 's/.*://')

wait_url() {
    local url="$1" host="$2"
    for _ in $(seq 30); do
        curl -sk --resolve "$host" -o /dev/null "$url" && return 0
        sleep 0.5
    done
    return 1
}
wait_url "http://revproxy.test:$P_HTTP/" "revproxy.test:$P_HTTP:127.0.0.1"
wait_url "https://revproxy.test:$P_FRONT_HTTPS/" "revproxy.test:$P_FRONT_HTTPS:127.0.0.1"

echo "### single-stage (HTTP)"
hdr=$(curl -sD - -o "$WORK/body" --resolve "revproxy.test:$P_HTTP:127.0.0.1" \
    -H "X-Forwarded-For: 203.0.113.9" \
    -H "X-Forwarded-Proto: https" \
    -H "X-Forwarded-Host: evil.example" \
    "http://revproxy.test:$P_HTTP/")
body=$(cat "$WORK/body")
check "HTTP: X-Forwarded-For overwritten" grep -qv 'xff=203.0.113.9' <<< "$body"
check "HTTP: X-Forwarded-Proto overwritten to http" grep -q 'proto=http|' <<< "$body"
check "HTTP: X-Forwarded-Host overwritten to revproxy.test:$P_HTTP" grep -q "fhost=revproxy.test:$P_HTTP" <<< "$body"
check "HTTP: no HSTS header" bash -c "! grep -qi '^strict-transport-security:' <<< \"\$1\"" _ "$hdr"
check "HTTP: no X-XSS-Protection header" bash -c "! grep -qi '^x-xss-protection:' <<< \"\$1\"" _ "$hdr"
check "HTTP: X-Powered-By hidden" bash -c "! grep -qi '^x-powered-by:' <<< \"\$1\"" _ "$hdr"
check "HTTP: Server version hidden" bash -c "! grep -qiE '^server: nginx/[0-9]' <<< \"\$1\"" _ "$hdr"

echo "### single-stage (HTTPS)"
hdr=$(curl -skD - -o "$WORK/body" --resolve "revproxy.test:$P_FRONT_HTTPS:127.0.0.1" \
    -H "X-Forwarded-For: 203.0.113.9" \
    -H "X-Forwarded-Proto: http" \
    -H "X-Forwarded-Host: evil.example" \
    "https://revproxy.test:$P_FRONT_HTTPS/")
body=$(cat "$WORK/body")
check "HTTPS: X-Forwarded-For overwritten" grep -qv 'xff=203.0.113.9' <<< "$body"
check "HTTPS: X-Forwarded-Proto overwritten to https" grep -q 'proto=https|' <<< "$body"
check "HTTPS: X-Forwarded-Host overwritten to revproxy.test:$P_FRONT_HTTPS" grep -q "fhost=revproxy.test:$P_FRONT_HTTPS" <<< "$body"
check "HTTPS: HSTS header present" grep -qi '^strict-transport-security:.*max-age=31536000' <<< "$hdr"
check "HTTPS: no X-XSS-Protection header" bash -c "! grep -qi '^x-xss-protection:' <<< \"\$1\"" _ "$hdr"
check "HTTPS: X-Powered-By hidden" bash -c "! grep -qi '^x-powered-by:' <<< \"\$1\"" _ "$hdr"

for wk in carddav caldav webfinger nodeinfo; do
    loc=$(curl -skI --resolve "revproxy.test:$P_FRONT_HTTPS:127.0.0.1" "https://revproxy.test:$P_FRONT_HTTPS/.well-known/$wk" | tr -d '\r' | grep -i '^location:' || true)
    check "HTTPS: /.well-known/$wk redirects with port $P_FRONT_HTTPS" grep -q "https://revproxy.test:$P_FRONT_HTTPS/" <<< "$loc"
done

redir=$(curl -sI --resolve "revproxy.test:$P_FRONT_HTTP:127.0.0.1" "http://revproxy.test:$P_FRONT_HTTP/foo" | tr -d '\r' | grep -i '^location:' || true)
check "HTTP->HTTPS redirect uses HTTPS_PORT 58443 and preserves path" grep -q 'https://revproxy.test:58443/foo' <<< "$redir"

dd if=/dev/zero of="$WORK/big.bin" bs=1M count=5 status=none
up_out=$(curl -sk -w '\n%{http_code}' --resolve "revproxy.test:$P_FRONT_HTTPS:127.0.0.1" -X PUT -T "$WORK/big.bin" "https://revproxy.test:$P_FRONT_HTTPS/upload")
up_code=$(tail -n 1 <<< "$up_out")
up_len=$(head -n 1 <<< "$up_out")
check "HTTPS: 5 MB upload succeeds and reports Content-Length (HTTP $up_code, $up_len)" \
    test "$up_code" = 200 -a "$up_len" = "len=5242880"

echo "### multi-stage (HTTPS front -> HTTP mid -> upstream)"
docker rm -f "$NET-front" > /dev/null
docker run -d --name "$NET-mid" --network "$NET" \
    -e SERVER_NAME=revproxy.test -e MID_PORT=8080 \
    -e UPSTREAM_URL="http://$NET-up:8080" \
    -e 'NGINX_ENVSUBST_FILTER=^(SERVER_NAME|HTTP_PORT|HTTPS_PORT|UPSTREAM_URL|MID_PORT)$' \
    -v "$TEMPLATES/mid.conf.template:/etc/nginx/templates/default.conf.template:ro" \
    "$IMAGE" > /dev/null

docker run -d --name "$NET-front" --network "$NET" \
    -p 127.0.0.1::58443 \
    -e SERVER_NAME=revproxy.test -e HTTP_PORT=58080 -e HTTPS_PORT=58443 \
    -e UPSTREAM_URL="http://$NET-mid:8080" \
    -e 'NGINX_ENVSUBST_FILTER=^(SERVER_NAME|HTTP_PORT|HTTPS_PORT|UPSTREAM_URL|MID_PORT)$' \
    -v "$TEMPLATES/https.conf.template:/etc/nginx/templates/default.conf.template:ro" \
    -v "$WORK/certs:/etc/nginx/certs:ro" \
    "$IMAGE" > /dev/null
P_CHAIN_HTTPS=$(docker port "$NET-front" 58443/tcp | sed 's/.*://')

wait_url "https://revproxy.test:$P_CHAIN_HTTPS/" "revproxy.test:$P_CHAIN_HTTPS:127.0.0.1"
body=$(curl -sk --resolve "revproxy.test:$P_CHAIN_HTTPS:127.0.0.1" \
    -H "X-Forwarded-For: 203.0.113.9" \
    -H "X-Forwarded-Proto: http" \
    -H "X-Forwarded-Host: evil.example" \
    "https://revproxy.test:$P_CHAIN_HTTPS/")
check "chained: X-Forwarded-For excludes spoofed IP" grep -qv '203.0.113.9' <<< "$body"
check "chained: X-Forwarded-For appends front IP (contains comma)" grep -qE 'xff=[^,|]+, [^|]+' <<< "$body"
check "chained: X-Real-IP preserved (not mid's remote_addr)" grep -qE 'realip=[^|]+' <<< "$body"
check "chained: X-Real-IP matches first IP in X-Forwarded-For" bash -c '
    r=$(sed -n "s/.*realip=\([^|]*\).*/\1/p" <<< "$1")
    f=$(sed -n "s/.*xff=\([^,|]*\).*/\1/p" <<< "$1")
    [ -n "$r" ] && [ "$r" = "$f" ]' _ "$body"
check "chained: X-Forwarded-Proto preserved as https" grep -q 'proto=https|' <<< "$body"
check "chained: X-Forwarded-Host preserved as revproxy.test:$P_CHAIN_HTTPS" grep -q "fhost=revproxy.test:$P_CHAIN_HTTPS" <<< "$body"

echo
echo "### result: PASS=$PASS FAIL=$FAIL"
[ "$FAIL" -eq 0 ]
