#!/bin/bash
#
# Build the image of Nextcloud-Gfarm, and run the regression test
# (test/regression.sh) with a Gfarm file system in Docker.  Used by GitHub
# Actions (.github/workflows/regression-arch.yml), and can also be run locally.
#
# usage: test/ci/run.sh [build|save|load|up|test|logs|down|all]
#                                                    (default: all)
#   build: build the image of Nextcloud-Gfarm
#   save:  save the image and its information (source revision, image ID,
#          architecture and build arguments) to CI_IMAGE_DIR
#   load:  load the image saved by "save", and verify it
#   up:    start the containers, and create the test user and the Gfarm
#          storage.  The image is built unless CI_BUILD=0
#   test:  run test/regression.sh, and write the result to
#          CI_WORK_DIR/result.txt
#   logs:  display the logs of the containers and nextcloud.log
#   down:  remove the containers, the volumes and the test user
#   all:   up, test and down (down is skipped when KEEP=1); the logs
#          are displayed when up or test fails
#
# The image is built with docker-compose.yml for users, and the containers
# are started with test/ci/docker-compose.yml.  The containers, the volumes,
# the networks, the port, the image and the secrets are separated from
# those of Nextcloud-Gfarm started by "make" in the same directory.
# Only nextcloud/commit_hash.sh is shared (overwritten by "build").
#
# environment variables:
#   CI_GFARM: Gfarm file system used by the test (default: minimal)
#     minimal:     gfmd and gfsd in a container (test/ci/gfarm-server),
#                  Gfarm shared key
#     docker-dist: docker/dist of the Gfarm source tree, which has been
#                  started in advance, XOAUTH2+jwt-agent.
#                  See doc/development.md
#   CI_IMAGE: image name (default: nextcloud-gfarm:ci)
#   CI_BUILD=0: "up" does not build the image, and uses the existing one,
#     which must have been built from the current revision
#   CI_IMAGE_DIR: directory for save and load (default: test/ci/work/image)
#   CI_PROJECT: docker compose project name (default: nc-ci or nc-ci-dist)
#   CI_HTTP_PORT: HTTP port on 127.0.0.1 (default: 59180 or 59181)
#   CI_WORK_DIR: working directory
#     (default: test/ci/work or test/ci/work/docker-dist)
#   KEEP=1: do not remove the containers after "all"
#   CI_COMPOSE_EXTRA: additional docker compose files (space separated,
#     e.g. test/ci/docker-compose.gha.yml on GitHub Actions)
#   DOCKER_DIST_DIR: docker/dist directory (default: ../docker/dist, for
#     this directory placed in the top directory of the Gfarm source tree)
#   DOCKER_DIST_NETWORK, DOCKER_DIST_CLIENT, DOCKER_DIST_USER,
#   JWT_SERVER_URL: see below

set -eu -o pipefail

SELF=$(cd "$(dirname "$0")" && pwd)/$(basename "$0")
cd "$(dirname "$SELF")/../.."
TOP=$PWD

CI_GFARM=${CI_GFARM:-minimal}
CI_IMAGE=${CI_IMAGE:-nextcloud-gfarm:ci}
CI_BUILD=${CI_BUILD:-1}
CI_IMAGE_DIR=${CI_IMAGE_DIR:-$TOP/test/ci/work/image}
KEEP=${KEEP:-0}

# Settings for each Gfarm file system.
#   ALLOW_SKIP: whether skipped tests are allowed.  The tests skipped with
#     minimal (only for XOAUTH2+jwt-agent) must run with docker-dist.
case "$CI_GFARM" in
minimal)
	DEFAULT_PROJECT=nc-ci
	DEFAULT_PORT=59180
	DEFAULT_WORK_DIR=$TOP/test/ci/work
	GFARM_USER=alice
	GFARM_DIR=/home/alice
	AUTH=gfarm_shared_key
	ALLOW_SKIP=1
	;;
docker-dist)
	DEFAULT_PROJECT=nc-ci-dist
	DEFAULT_PORT=59181
	DEFAULT_WORK_DIR=$TOP/test/ci/work/docker-dist
	GFARM_USER=ncgfarmtest
	GFARM_DIR=/nextcloud-gfarm-test
	AUTH=gfarm_xoauth2_jwtagent
	ALLOW_SKIP=0
	;;
*) echo "unknown CI_GFARM: $CI_GFARM"; exit 2 ;;
esac

CI_PROJECT=${CI_PROJECT:-$DEFAULT_PROJECT}
CI_HTTP_PORT=${CI_HTTP_PORT:-$DEFAULT_PORT}
CI_WORK_DIR=${CI_WORK_DIR:-$DEFAULT_WORK_DIR}

# for docker-dist
DOCKER_DIST_DIR=${DOCKER_DIST_DIR:-$TOP/../docker/dist}
DOCKER_DIST_NETWORK=${DOCKER_DIST_NETWORK:-gfarm_net}
DOCKER_DIST_CLIENT=${DOCKER_DIST_CLIENT:-gfarm-c1}
DOCKER_DIST_USER=${DOCKER_DIST_USER:-$(id -un)}
JWT_SERVER_URL=${JWT_SERVER_URL:-https://jwt-server}

NC_USER=alice
NC_MOUNT=/gfarm
CONTAINER=${CI_PROJECT}-nextcloud-1
GFARM_CONTAINER=${CI_PROJECT}-gfarm-1
ENV_FILE=$CI_WORK_DIR/ci.env
PASS_FILE=$CI_WORK_DIR/nc_password
OUT_DIR=$CI_WORK_DIR/out
SECRETS_DIR=$CI_WORK_DIR/secrets
RESULT_FILE=$CI_WORK_DIR/result.txt
IMAGE_ARCHIVE=$CI_IMAGE_DIR/image.tar.zst
IMAGE_INFO=$CI_IMAGE_DIR/image-info.json
REVISION_LABEL=org.opencontainers.image.revision

compose() {  # compose "<file>..." <arguments of docker compose>
	local files=() f
	for f in $1 ${CI_COMPOSE_EXTRA:-}; do
		files+=(-f "$TOP/$f")
	done
	shift
	docker compose -p "$CI_PROJECT" --env-file "$ENV_FILE" "${files[@]}" "$@"
}
# to build the image, with the settings for users
dc_build() { compose "docker-compose.yml test/ci/docker-compose.build.yml" "$@"; }
# to run the containers
dc() { compose "test/ci/docker-compose.yml test/ci/docker-compose.$CI_GFARM.yml" "$@"; }
occ() { docker exec -u www-data "$CONTAINER" php /var/www/html/occ "$@"; }
log() { echo "### $*"; }

random() { head -c 24 /dev/urandom | base64 | tr -dc 'A-Za-z0-9'; }

# "-dirty" is added when tracked files are modified
revision() {
	local rev
	rev=$(git -C "$TOP" rev-parse HEAD 2> /dev/null) || { echo unknown; return; }
	[ -z "$(git -C "$TOP" status --porcelain --untracked-files=no)" ] || rev+=-dirty
	echo "$rev"
}
image_id() { docker image inspect -f '{{.Id}}' "$CI_IMAGE"; }
image_arch() { docker image inspect -f '{{.Architecture}}' "$CI_IMAGE"; }
image_revision() {
	docker image inspect -f "{{index .Config.Labels \"$REVISION_LABEL\"}}" "$CI_IMAGE"
}

docker_dist_setup() {
	OUT_DIR=$OUT_DIR TEST_USER=$GFARM_USER GFARM_DIR=$GFARM_DIR \
	DOCKER_DIST_DIR=$(cd "$DOCKER_DIST_DIR" && pwd) \
	DOCKER_DIST_NETWORK=$DOCKER_DIST_NETWORK \
	DOCKER_DIST_CLIENT=$DOCKER_DIST_CLIENT \
	DOCKER_DIST_USER=$DOCKER_DIST_USER JWT_SERVER_URL=$JWT_SERVER_URL \
		"$TOP/test/ci/docker-dist/setup.sh" "$1"
}

prepare() {
	mkdir -p "$OUT_DIR" "$SECRETS_DIR"
	local f
	for f in "$SECRETS_DIR/db_password" "$SECRETS_DIR/nextcloud_admin_password" "$PASS_FILE"; do
		[ -s "$f" ] || { random > "$f"; chmod 600 "$f"; }
	done
	# shellcheck disable=SC1091
	NEXTCLOUD_VERSION=$(. "$TOP/template-common.env" && echo "$NEXTCLOUD_VERSION")
	# shellcheck disable=SC1091
	NEXTCLOUD_GFARM_VERSION=$(. "$TOP/version.sh" && echo "$NEXTCLOUD_GFARM_VERSION")
	cat > "$ENV_FILE" <<-EOT
	NEXTCLOUD_VERSION=$NEXTCLOUD_VERSION
	CI_IMAGE=$CI_IMAGE
	CI_IMAGE_REVISION=$(revision)
	CI_IMAGE_VERSION=$NEXTCLOUD_GFARM_VERSION
	HTTP_PORT=$CI_HTTP_PORT
	CI_OUT_DIR=$OUT_DIR
	CI_SECRETS_DIR=$SECRETS_DIR
	DOCKER_DIST_NETWORK=$DOCKER_DIST_NETWORK
	JWT_SERVER_URL=$JWT_SERVER_URL
	# required by docker-compose.yml, not used to build the image
	SERVER_NAME=localhost
	PROTOCOL=http
	GFARM_CONF_DIR=$OUT_DIR/gfarm_conf
	EOT
}

build() {
	prepare
	log "build"
	# same as "make commit_hash"
	echo "NEXTCLOUD_GFARM_COMMIT_HASH=$(git -C "$TOP" rev-parse HEAD 2> /dev/null || :)" \
		> "$TOP/nextcloud/commit_hash.sh"
	dc_build build nextcloud
	echo "image: $CI_IMAGE $(image_id)"
	echo "revision: $(image_revision)"
}

# The image of another revision must not be tested by mistake.
verify_image() {
	local rev
	rev=$(revision)
	if [ "$(image_revision)" != "$rev" ]; then
		echo "$CI_IMAGE was built from $(image_revision), not from $rev"
		return 1
	fi
}

save() {
	prepare
	verify_image
	log "save"
	mkdir -p "$CI_IMAGE_DIR"
	docker save "$CI_IMAGE" | zstd -q -T0 -f -o "$IMAGE_ARCHIVE"
	# the values of the proxies are not recorded
	dc_build config --format json | python3 -c '
import json, sys
args = json.load(sys.stdin)["services"]["nextcloud"]["build"]["args"]
image, image_id, arch, revision, sha256 = sys.argv[1:]
json.dump({
    "image": image,
    "image_id": image_id,
    "architecture": arch,
    "revision": revision,
    "archive_sha256": sha256,
    "build_args": {k: v for k, v in sorted(args.items())
                   if not k.endswith("_proxy")},
}, sys.stdout, indent=2)
print()' "$CI_IMAGE" "$(image_id)" "$(image_arch)" "$(image_revision)" \
		"$(sha256sum < "$IMAGE_ARCHIVE" | cut -d ' ' -f 1)" > "$IMAGE_INFO"
	cat "$IMAGE_INFO"
	ls -lh "$IMAGE_ARCHIVE"
}

info() { python3 -c 'import json, sys; print(json.load(open(sys.argv[1]))[sys.argv[2]])' "$IMAGE_INFO" "$1"; }

load() {
	log "load"
	echo "$(info archive_sha256)  $IMAGE_ARCHIVE" | sha256sum -c -
	zstd -q -d -c "$IMAGE_ARCHIVE" | docker load
	if [ "$(image_id)" != "$(info image_id)" ]; then
		echo "image ID mismatch: $(image_id) != $(info image_id)"
		return 1
	fi
	verify_image
}

wait_nextcloud() {
	local i
	for ((i = 0; i < 180; i++)); do
		if [ "$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$CI_HTTP_PORT/status.php")" = 200 ] &&
		   occ status --output=json 2> /dev/null | grep '"needsDbUpgrade":false' > /dev/null &&
		   occ app:list --output=json 2> /dev/null | grep '"files_external_gfarm"' > /dev/null; then
			return 0
		fi
		if [ "$(docker inspect -f '{{.State.Running}}' "$CONTAINER")" != true ]; then
			echo "the container of Nextcloud has exited"
			return 1
		fi
		sleep 5
	done
	echo "Nextcloud did not start"
	return 1
}

storage_password() {
	case "$CI_GFARM" in
	minimal) docker exec "$GFARM_CONTAINER" cat /home/alice/.gfarm_shared_key ;;
	docker-dist) cat "$OUT_DIR/passphrase" ;;
	esac
}

up() {
	local key
	if [ "$CI_BUILD" = 1 ]; then
		build
	else
		prepare
		verify_image
	fi
	log "start"
	case "$CI_GFARM" in
	minimal)
		dc build gfarm
		rm -f "$OUT_DIR/ready"
		;;
	docker-dist) docker_dist_setup create ;;
	esac
	dc up -d --no-build
	wait_nextcloud
	occ status

	log "test user and Gfarm storage"
	occ user:info "$NC_USER" > /dev/null 2>&1 ||
		docker exec -u www-data -e OC_PASS="$(cat "$PASS_FILE")" "$CONTAINER" \
			php /var/www/html/occ user:add --password-from-env "$NC_USER"
	occ config:app:set files_external allow_user_mounting --value yes
	occ config:app:set files_external user_mounting_backends --value gfarm
	# recreate the storage: the password may have been changed by "up"
	occ files_external:list "$NC_USER" --output=json |
		python3 -c 'import json, sys; [print(m["mount_id"]) for m in json.load(sys.stdin) if m["mount_point"] == sys.argv[1]]' "$NC_MOUNT" |
		while read -r id; do occ files_external:delete -y "$id" < /dev/null; done
	key=$(storage_password)
	occ files_external:create --user "$NC_USER" \
		-c gfarm_dir="$GFARM_DIR" -c insecureconn=false \
		-c user="$GFARM_USER" -c password="$key" \
		"$NC_MOUNT" gfarm "$AUTH" > /dev/null
	occ files_external:list "$NC_USER"
}

run_test() {
	local status=0 sh_cmd
	prepare
	log "regression test ($CI_GFARM)"
	case "$CI_GFARM" in
	minimal) sh_cmd="docker exec -i -u $GFARM_USER -e HOME=/home/$GFARM_USER $GFARM_CONTAINER bash -s" ;;
	docker-dist) sh_cmd="docker exec -i -u $DOCKER_DIST_USER $DOCKER_DIST_CLIENT gfsudo bash -s" ;;
	esac
	{
		echo "gfarm: $CI_GFARM"
		echo "revision: $(image_revision)"
		echo "architecture: $(image_arch)"
		echo "image: $CI_IMAGE $(docker inspect -f '{{.Image}}' "$CONTAINER")"
	} > "$RESULT_FILE"
	NC_CONTAINER=$CONTAINER NC_URL=http://127.0.0.1:$CI_HTTP_PORT \
	NC_USER=$NC_USER NC_PASS_FILE=$PASS_FILE NC_MOUNT=$NC_MOUNT \
	GFARM_DIR=$GFARM_DIR GFARM_USER=$GFARM_USER GFARM_SH=$sh_cmd \
	ALLOW_SKIP=$ALLOW_SKIP RESULT_FILE=$RESULT_FILE \
		"$TOP/test/regression.sh" || status=$?
	echo "exit status: $status" >> "$RESULT_FILE"
	return $status
}

show_logs() {
	log "logs (nextcloud)"
	dc logs --no-color --tail 100 nextcloud || :
	if [ "$CI_GFARM" = minimal ]; then
		log "logs (gfarm)"
		dc logs --no-color --tail 50 gfarm || :
	fi
	log "nextcloud.log"
	docker exec "$CONTAINER" tail -n 20 /var/log/nextcloud/nextcloud.log 2> /dev/null || :
}

down() {
	local status=0
	prepare
	log "down"
	dc down -v --remove-orphans || status=$?
	if [ "$CI_GFARM" = docker-dist ]; then
		docker_dist_setup delete || status=$?
		rm -f "$OUT_DIR/passphrase"
	fi
	return $status
}

case "${1:-all}" in
build) build ;;
save) save ;;
load) load ;;
up) up ;;
test) run_test ;;
logs) show_logs ;;
down) down ;;
all)
	# run them in other processes: "set -e" is ignored in a function
	# called with "||"
	status=0
	"$SELF" up || status=$?
	[ $status -ne 0 ] || "$SELF" test || status=$?
	[ $status -eq 0 ] || show_logs
	if [ "$KEEP" != 1 ]; then
		"$SELF" down || [ $status -ne 0 ] || status=1
	fi
	exit $status
	;;
*) echo "usage: $0 [build|save|load|up|test|logs|down|all]"; exit 2 ;;
esac
