#!/bin/bash
#
# Prepare docker/dist of Gfarm for the test of Nextcloud-Gfarm.
# Called by test/ci/run.sh (CI_GFARM=docker-dist).
#
# usage: test/ci/docker-dist/setup.sh create|delete
#   create: create the test user in Keycloak and Gfarm, the Gfarm
#           directory of the user, and the files for the client:
#             $OUT_DIR/gfarm_conf/gfarm2.conf  (GFARM_CONF_DIR)
#             $OUT_DIR/certs/                  (TLS_CERTIFICATES_DIR)
#             $OUT_DIR/passphrase              (passphrase for jwt-agent)
#   delete: delete the test user and the Gfarm directory
#
# docker/dist must have been started and configured (all.sh, and
# "make init" or "make init-jwt-server1" of jwt-server).  The users and
# ~/.gfarm2rc on the client container (gfarm-c1) are not modified.

set -eu -o pipefail

: "${OUT_DIR:?}"
: "${TEST_USER:?}"
: "${GFARM_DIR:?}"
: "${DOCKER_DIST_DIR:?}"
: "${DOCKER_DIST_NETWORK:?}"
: "${DOCKER_DIST_CLIENT:?}"
: "${DOCKER_DIST_USER:?}"
: "${JWT_SERVER_URL:?}"

HERE=$(cd "$(dirname "$0")" && pwd)

client() { docker exec -i -u "$DOCKER_DIST_USER" "$DOCKER_DIST_CLIENT" "$@"; }

oidc_user() {
	docker run --rm --network "$DOCKER_DIST_NETWORK" \
		-v "$DOCKER_DIST_DIR/minica/minica.pem:/myca.pem:ro" \
		-v "$DOCKER_DIST_DIR/jwt-server/setup-keycloak:/setup-keycloak:ro" \
		-v "$HERE/oidc-user.py:/oidc-user.py:ro" \
		-v "$OUT_DIR:/out" \
		-e OUT_DIR=/out -e OUT_UID="$(id -u)" -e OUT_GID="$(id -g)" \
		-e TEST_USER="$TEST_USER" -e JWT_SERVER_URL="$JWT_SERVER_URL" \
		gfarm-setup-keycloak python3 /oidc-user.py "$1" 2> "$OUT_DIR/oidc-user.log" || {
		cat "$OUT_DIR/oidc-user.log"
		return 1
	}
}

gfarm_user_delete() {
	client bash -ls "$TEST_USER" "$GFARM_DIR" <<-'EOS'
	set -eu
	if gftest -d "$2"; then gfsudo gfrm -rf "$2"; fi
	if gfuser "$1" > /dev/null 2>&1; then gfuser -d "$1"; fi
	EOS
}

gfarm_user_create() {
	client bash -ls "$TEST_USER" "$GFARM_DIR" <<-'EOS'
	set -eu
	gfuser -c "$1" "$1" "$2" ""
	gfuser -A "$1" SASL "$1"
	gfsudo gfmkdir "$2"
	tmp=$(mktemp)
	trap 'rm -f "$tmp"' EXIT
	for i in 1 2 3; do
		echo "file$i" > "$tmp"
		gfsudo gfreg "$tmp" "$2/file$i.txt"
		gfsudo gfchown "$1" "$2/file$i.txt"
	done
	gfsudo gfmkdir "$2/dir"
	gfsudo gfchown "$1" "$2/dir" "$2"
	EOS
}

client_files() {
	mkdir -p "$OUT_DIR/gfarm_conf" "$OUT_DIR/certs"
	client sh -c 'cat /usr/local/etc/gfarm2.conf 2> /dev/null || cat /etc/gfarm2.conf' \
		> "$OUT_DIR/gfarm_conf/gfarm2.conf"
	# CA of the Gfarm servers, and CA of the jwt-server and Keycloak
	client tar -C /etc/pki/tls/certs/gfarm/ -cf - . | tar -C "$OUT_DIR/certs" -xf -
	cp "$DOCKER_DIST_DIR/minica/minica.pem" "$OUT_DIR/certs/minica.crt"
	openssl rehash "$OUT_DIR/certs" 2> /dev/null
	chmod -R a+rX "$OUT_DIR/gfarm_conf" "$OUT_DIR/certs"
}

case "${1:-}" in
create)
	gfarm_user_delete
	gfarm_user_create
	client_files
	oidc_user create
	;;
delete)
	status=0
	gfarm_user_delete || status=1
	oidc_user delete || status=1
	exit $status
	;;
*) echo "usage: $0 create|delete"; exit 2 ;;
esac
