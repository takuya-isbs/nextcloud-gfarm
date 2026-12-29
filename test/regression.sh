#!/bin/bash
#
# Regression test of Nextcloud-Gfarm (files_external_gfarm and gfarm-mount)
#
# Requirements:
# - a running Nextcloud-Gfarm container (a test environment)
# - a Nextcloud test user who has a Gfarm external storage that can be
#   mounted (configured in advance, e.g. in the web UI)
# - curl and python3 on the host
#
# Usage:
#   NC_URL=http://localhost:59080 NC_USER=alice NC_PASS_FILE=./pass \
#   NC_MOUNT=/HPCI [NC_CONTAINER=nextcloud-gfarm-nextcloud-1] \
#   [INTRUSIVE=1] test/regression.sh
#
# Optional environment variables:
#   GFARM_DIR, GFARM_USER, GFARM_SH: Gfarm directory and Gfarm user of the
#     storage, and a command to run a shell script from stdin where Gfarm
#     commands are available, as a Gfarm user who can read and write the
#     files of the storage (e.g. "docker exec -i gfarm-c1 gfsudo bash -s").
#     The files are checked without Nextcloud and gfarm2fs of the container
#   ALLOW_SKIP=0: the test fails if any test is skipped
#   RESULT_FILE: append the result of each test to the file
#
# INTRUSIVE=1 (default) runs the tests that temporarily replace commands in
# the container (gfsched, jwt-agent-core), which are restored on exit, and those
# that kill gfarm2fs and restart the container.
# The test storage is unmounted and mounted again several times.
# Do not run this on a production environment.
# Avoid accessing the test environment (e.g. with a web browser) while the
# test runs: other requests may mount the storage again or hold the lock
# of gfarm-mount, and may interfere with some tests.

set -u -o pipefail

: "${NC_CONTAINER:=nextcloud-gfarm-nextcloud-1}"
: "${NC_URL:?NC_URL is required (e.g. http://localhost:59080)}"
: "${NC_USER:?NC_USER is required}"
: "${NC_PASS_FILE:?NC_PASS_FILE is required (file containing the password of NC_USER)}"
: "${NC_MOUNT:?NC_MOUNT is required (mount point of the Gfarm storage, e.g. /HPCI)}"
: "${INTRUSIVE:=1}"
: "${GFARM_DIR:=}"
: "${GFARM_SH:=}"
: "${GFARM_USER:=}"
: "${ALLOW_SKIP:=1}"
: "${RESULT_FILE:=/dev/null}"

NC_PASS=$(head -1 "$NC_PASS_FILE")
HELPER_DIR=/tmp/nc-gfarm-regression
HELPER="$HELPER_DIR/storage-helper.php"
TEST_DIR=$(cd "$(dirname "$0")" && pwd)
WORK=$(mktemp -d)
MASK='s/_\([A-Za-z0-9+-]\{6\}\)[A-Za-z0-9+-]\{21\}/_\1.../g'

PASS=0
FAIL=0
SKIP=0
FAILED_TESTS=()
RESULT_IDS=
CREATED_STORAGES=()
DUMMY_PATHS=()
RESTORE_CMDS=()

c_root() { docker exec "$NC_CONTAINER" sh -c "$1"; }
c_www() { docker exec -u www-data "$NC_CONTAINER" sh -c "$1"; }
occ() { docker exec -u www-data "$NC_CONTAINER" php /var/www/html/occ "$@"; }
helper() { docker exec -u www-data "$@"; }

# Each test has an ID: E2E-<CATEGORY>-<NNN>.  The IDs are listed in
# doc/development.md, and test/lint.sh checks the consistency.
result() {  # result <PASS|FAIL|SKIP> <ID...> <description>
	RESULT_IDS+=" $2"
	echo "  $1: $2 $3"
	echo "$1: $2 $3" >> "$RESULT_FILE"
}
pass() { PASS=$((PASS + 1)); result PASS "$1" "$2"; }
fail() { FAIL=$((FAIL + 1)); FAILED_TESTS+=("$1 $2"); result FAIL "$1" "$2"; }
skip() { SKIP=$((SKIP + 1)); result SKIP "$1" "$2"; }  # one or more IDs
check() {  # check <ID> <description> <command...>
	local id="$1" desc="$2"; shift 2
	if "$@"; then pass "$id" "$desc"; else fail "$id" "$desc"; fi
}
section() { echo; echo "### $1"; }

api() {  # api <method> <path> [json] -> body in $WORK/api.out, prints HTTP code
	local method="$1" path="$2" data="${3:-}"
	local args=(-s -u "$NC_USER:$NC_PASS" -H 'OCS-APIRequest: true' -o "$WORK/api.out" -w '%{http_code}' -X "$method")
	[ -n "$data" ] && args+=(-H 'Content-Type: application/json' -d "$data")
	curl "${args[@]}" "$NC_URL/index.php/apps/files_external$path"
}

propfind() {  # propfind [out] [path] -> prints "<code> <entries> <seconds>"
	local out="${1:-$WORK/propfind.xml}" path="${2:-$NC_MOUNT}"
	local res
	res=$(curl -s -m 300 -u "$NC_USER:$NC_PASS" -X PROPFIND -H 'Depth: 1' \
		"$(dav_url "$path/")" -o "$out" \
		-w '%{http_code} %{time_total}')
	echo "${res% *} $(grep -o '<d:response>' "$out" 2>/dev/null | wc -l) ${res#* }"
}

dav_url() {  # dav_url <path>
	echo "$NC_URL/remote.php/dav/files/$NC_USER$(python3 -c 'import sys, urllib.parse; print(urllib.parse.quote(sys.argv[1]))' "$1")"
}

dav() {  # dav <method> <path> [curl options...] -> prints HTTP code
	local method="$1" path="$2"; shift 2
	curl -s -m 300 -o "$WORK/dav.out" -w '%{http_code}' -u "$NC_USER:$NC_PASS" \
		-X "$method" "$@" "$(dav_url "$path")"
}

gfarm_sh() {  # gfarm_sh <command> [args...]: run a command on Gfarm
	# GFARM_SH is a command with arguments
	# shellcheck disable=SC2086
	printf '%q ' "$@" | $GFARM_SH
}

json() {  # json <file> <python expression using j>
	python3 -c "import json,sys; j=json.load(open('$1')); print($2)"
}

unmount_storage() {
	c_www "fusermount -u '$MP' 2>/dev/null; true"
}

is_mounted() {
	[ "$(c_root "awk -v mp='$MP' '\$2 == mp && \$3 == \"fuse.gfarm2fs\"' /proc/mounts | wc -l")" -eq 1 ]
}
not_mounted() { ! is_mounted; }

cleanup() {
	echo
	echo "### cleanup"
	local i
	for ((i = ${#RESTORE_CMDS[@]} - 1; i >= 0; i--)); do
		c_root "${RESTORE_CMDS[$i]}" || echo "  WARNING: restore failed: ${RESTORE_CMDS[$i]}"
	done
	for p in "${DUMMY_PATHS[@]}"; do
		c_root "rm -rf '$p'"
	done
	[ -n "${MP:-}" ] && c_root "rmdir '$MP.lock' 2>/dev/null; true"
	[ -n "${FILES_DIR:-}" ] && dav DELETE "$NC_MOUNT/$FILES_DIR" > /dev/null
	for id in "${CREATED_STORAGES[@]}"; do
		occ files_external:delete -y "$id" > /dev/null 2>&1
	done
	c_root "rm -rf $HELPER_DIR"
	rm -rf "$WORK"
	echo "  done"
}
trap cleanup EXIT
trap 'exit 130' INT TERM

START_TS=$(date +%s)

########################################################################
section "prerequisites"

if ! docker exec "$NC_CONTAINER" true 2> /dev/null; then
	echo "  container $NC_CONTAINER is not running"; exit 1
fi
c_root "mkdir -p $HELPER_DIR"
docker cp "$TEST_DIR/storage-helper.php" "$NC_CONTAINER:$HELPER" > /dev/null
c_root "chmod 755 $HELPER_DIR; chmod 644 $HELPER"

occ app:list --output=json > "$WORK/apps.json" 2> /dev/null
check E2E-ENV-001 "files_external_gfarm is enabled" \
	test "$(json "$WORK/apps.json" "'files_external_gfarm' in j['enabled']")" = True

occ files_external:list "$NC_USER" --output=json > "$WORK/storages.json" 2> /dev/null
MOUNT_ID=$(json "$WORK/storages.json" "next((m['mount_id'] for m in j if m['mount_point'] == '$NC_MOUNT'), '')")
AUTH=$(json "$WORK/storages.json" "next((m['authentication_type'] for m in j if m['mount_point'] == '$NC_MOUNT'), '')")
if [ -z "$MOUNT_ID" ]; then
	echo "  storage $NC_MOUNT of $NC_USER not found"; exit 1
fi
echo "  storage: id=$MOUNT_ID auth=$AUTH"
NUM_STORAGES=$(json "$WORK/storages.json" "len(j)")

SYSLOG_START=$(c_root "wc -l < /var/log/syslog")
NCLOG_START=$(c_root "wc -l < /var/log/nextcloud/nextcloud.log")

########################################################################
section "local storage of Nextcloud"

# Only to tell a problem of Nextcloud itself from that of the Gfarm storage.
LOCAL_FILE="/regression-local-$$.txt"
echo local > "$WORK/src"
code=$(dav PUT "$LOCAL_FILE" -T "$WORK/src")
check E2E-BASE-001 "create a file (HTTP $code)" test "$code" = 201
code=$(dav DELETE "$LOCAL_FILE")
check E2E-BASE-002 "delete a file (HTTP $code)" test "$code" = 204

########################################################################
section "mount"

read -r code entries secs <<< "$(propfind)"
ENTRIES=$entries
check E2E-MOUNT-001 "PROPFIND $NC_MOUNT returns 207 (code=$code entries=$entries ${secs}s)" test "$code" = 207 -a "$entries" -gt 0
MP=$(helper "$NC_CONTAINER" php "$HELPER" mountpoint "$MOUNT_ID" 2> /dev/null | tail -1)
echo "  mountpoint: $(echo "$MP" | sed "$MASK")"
check E2E-MOUNT-002 "gfarm2fs is mounted" is_mounted
check E2E-MOUNT-003 "gfarm2fs runs multithreaded (no -s)" \
	test "$(c_root "ps -eo args | grep '^gfarm2fs ' | grep -- ' $MP\$' | grep -c ' -s '")" -eq 0

if [ "$AUTH" = gfarm_xoauth2_jwtagent ]; then
	check E2E-MOUNT-004 "owner file is 600 and contains $NC_USER" \
		test "$(c_root "stat -c %a '$MP.jwt/owner'") $(c_root "cat '$MP.jwt/owner'")" = "600 $NC_USER"
	check E2E-MOUNT-005 ".jwt directory is 700" test "$(c_root "stat -c %a '$MP.jwt'")" = 700
else
	skip "E2E-MOUNT-004 E2E-MOUNT-005" "files of jwt-agent (not XOAUTH2+jwt-agent)"
fi

########################################################################
section "file operations through Nextcloud"

FILES_DIR="regression files $$"
D="$NC_MOUNT/$FILES_DIR"
# "<name>|<size>"
FILE_CASES=(
	"empty.txt|0"
	"small.txt|1000"
	"large.bin|20000000"
	"日本語 #1 100%.txt|1000"
)
# the last HTTP request succeeded, and its response is the same as $1
same_response() { [ "$code" = 200 ] && cmp "$1" "$WORK/dav.out"; }

code=$(dav MKCOL "$D")
check E2E-FILE-001 "create a directory (HTTP $code)" test "$code" = 201
for c in "${FILE_CASES[@]}"; do
	name=${c%|*}
	size=${c##*|}
	head -c "$size" /dev/urandom > "$WORK/src"
	code=$(dav PUT "$D/$name" -T "$WORK/src")
	check E2E-FILE-002 "$name: create ($size bytes, HTTP $code)" test "$code" = 201
	code=$(dav GET "$D/$name")
	check E2E-FILE-003 "$name: read the same content (HTTP $code)" same_response "$WORK/src"
	if [ -n "$GFARM_SH" ]; then
		gfarm_sh gfexport "$GFARM_DIR/$FILES_DIR/$name" > "$WORK/gfarm"
		check E2E-FILE-004 "$name: same content on Gfarm" cmp "$WORK/src" "$WORK/gfarm"
	else
		skip "E2E-FILE-004" "$name: same content on Gfarm (GFARM_SH is not set)"
	fi
done
head -c 500 /dev/urandom > "$WORK/src"
code=$(dav PUT "$D/small.txt" -T "$WORK/src")
check E2E-FILE-005 "overwrite a file with a smaller one (HTTP $code)" test "$code" = 204
code=$(dav GET "$D/small.txt")
check E2E-FILE-006 "read the overwritten file (HTTP $code)" same_response "$WORK/src"
code=$(dav MOVE "$D/small.txt" -H "Destination: $(dav_url "$D/renamed.txt")")
check E2E-FILE-007 "rename a file (HTTP $code)" test "$code" = 201
code=$(dav DELETE "$D/empty.txt")
check E2E-FILE-008 "delete a file (HTTP $code)" test "$code" = 204
read -r code entries secs <<< "$(propfind "$WORK/files.xml" "$D")"
python3 - "$WORK/files.xml" > "$WORK/names" <<'EOF'
import sys, urllib.parse
import xml.etree.ElementTree as ET
hrefs = [e.text for e in ET.parse(sys.argv[1]).iter('{DAV:}href')]
print('\n'.join(sorted(urllib.parse.unquote(h).split('/')[-1] for h in hrefs[1:])))
EOF
check E2E-FILE-009 "list the files after the operations (HTTP $code)" \
	test "$(cat "$WORK/names")" = "$(printf '%s\n' large.bin renamed.txt "日本語 #1 100%.txt")"
if [ -n "$GFARM_SH" ]; then
	# files on Gfarm which are not created through Nextcloud.  This is after
	# the test of the list, because Nextcloud may not notice changes on Gfarm
	# (attribute cache, and comparison of mtime in seconds)
	F="$GFARM_DIR/$FILES_DIR"
	check E2E-FILE-010 "the owner on Gfarm is the user of the storage" \
		test "$(gfarm_sh gfls -l "$F/renamed.txt" | awk '{print $3}')" = "$GFARM_USER"
	gfarm_sh gfreg /etc/passwd "$F/external.txt"
	gfarm_sh gfexport "$F/external.txt" > "$WORK/src"
	code=$(dav GET "$D/external.txt")
	check E2E-FILE-011 "read a file created on Gfarm (HTTP $code)" \
		eval 'test -s "$WORK/src" && same_response "$WORK/src"'
	gfarm_sh gfreg /etc/passwd "$F/denied.txt"
	gfarm_sh gfchmod 000 "$F/denied.txt"
	code=$(dav GET "$D/denied.txt")
	check E2E-FILE-012 "a file without permission cannot be read (HTTP $code)" \
		eval 'test "$code" -ge 400 && ! grep -q root: "$WORK/dav.out"'
	gfarm_sh gfrm "$F/external.txt" "$F/denied.txt"
else
	skip "E2E-FILE-010 E2E-FILE-011 E2E-FILE-012" "files on Gfarm (GFARM_SH is not set)"
fi
code=$(dav DELETE "$D")
check E2E-FILE-013 "delete the directory (HTTP $code)" test "$code" = 204
if [ -n "$GFARM_SH" ]; then
	gfarm_sh gfls "$GFARM_DIR" > "$WORK/gfls"
	check E2E-FILE-014 "the directory is deleted on Gfarm" \
		test $? -eq 0 -a "$(grep -cxF "$FILES_DIR" "$WORK/gfls")" -eq 0
else
	skip "E2E-FILE-014" "the directory is deleted on Gfarm (GFARM_SH is not set)"
fi
FILES_DIR=
read -r code entries secs <<< "$(propfind)"
check E2E-FILE-015 "the other files are not changed (entries=$entries)" test "$code" = 207 -a "$entries" = "$ENTRIES"

########################################################################
section "validation on save"

# One case for each class which has validateStorage().  The other invalid
# parameters are tested by the unit test.

BASE='"user":"dummy","password":"dummy"'
declare -A CASES=(
	["E2E-VALID-001|$AUTH|relative Gfarm directory (Backend)"]='"gfarm_dir":"x","insecureconn":false,'"$BASE"
	["E2E-VALID-002|$AUTH|username with a newline (AuthMechanism)"]='"gfarm_dir":"/x","insecureconn":false,"user":"alice\nbob www-data","password":"dummy"'
)
if [ "$AUTH" = gfarm_xoauth2_jwtagent ]; then
	CASES["E2E-VALID-003|gfarm_xoauth2_jwtagent|jwt-server URL not allowed (XOAuth2JWTAgent)"]='"gfarm_dir":"/x","insecureconn":false,'"$BASE"',"url":"http://127.0.0.1:9"'
else
	skip E2E-VALID-003 "jwt-server URL validation (JWT authentication is not enabled)"
fi
for name in "${!CASES[@]}"; do
	IFS='|' read -r id auth desc <<< "$name"
	code=$(api POST /userstorages "{\"mountPoint\":\"/regression-test\",\"backend\":\"gfarm\",\"authMechanism\":\"$auth\",\"backendOptions\":{${CASES[$name]}}}")
	if [ "$code" != 422 ]; then
		cid=$(json "$WORK/api.out" "j.get('id', '')" 2> /dev/null)
		[ -n "$cid" ] && CREATED_STORAGES+=("$cid")
	fi
	check "$id" "$desc is rejected on save (HTTP $code)" test "$code" = 422
done
occ files_external:list "$NC_USER" --output=json > "$WORK/storages2.json" 2> /dev/null
check E2E-VALID-004 "no storage was created by rejected requests" test "$(json "$WORK/storages2.json" "len(j)")" = "$NUM_STORAGES"

########################################################################
section "editing a storage (mount_type / storage_owner fix)"

api GET "/userstorages/$MOUNT_ID" > /dev/null
python3 -c "import json; j=json.load(open('$WORK/api.out')); print(json.dumps({k: j[k] for k in ['mountPoint', 'backend', 'authMechanism', 'backendOptions', 'mountOptions']}))" > "$WORK/put.json"
code=$(api PUT "/userstorages/$MOUNT_ID" "$(cat "$WORK/put.json")")
check E2E-EDIT-001 "saving unchanged settings returns 200 (HTTP $code)" test "$code" = 200
check E2E-EDIT-002 "mount_type=2 and storage_owner=$NC_USER in the response" \
	test "$(json "$WORK/api.out" "'%s %s' % (j['backendOptions'].get('mount_type'), j['backendOptions'].get('storage_owner'))")" = "2 $NC_USER"

########################################################################
section "mount guard"

out=$(helper "$NC_CONTAINER" php "$HELPER" guard "$MOUNT_ID" 2> /dev/null)
if [ "$(grep -c ':GUARDED$' <<< "$out")" -eq 4 ]; then
	pass E2E-GUARD-001 "file_exists/is_dir/opendir/stat throw StorageNotAvailableException when unmounted"
else
	fail E2E-GUARD-001 "file_exists/is_dir/opendir/stat throw StorageNotAvailableException when unmounted"
	sed 's/^/    /' <<< "$out"
	is_mounted && echo "    (the storage was mounted again by another request; do not access the test environment during the test)"
fi
read -r code entries secs <<< "$(propfind)"
check E2E-GUARD-002 "next access mounts again (code=$code entries=$entries)" test "$code" = 207 -a "$entries" = "$ENTRIES"

########################################################################
section "concurrent requests"

unmount_storage
for i in 1 2 3; do (propfind "$WORK/concurrent$i.xml" > "$WORK/concurrent$i.res") & done
wait
ok=1
for i in 1 2 3; do
	read -r code entries secs < "$WORK/concurrent$i.res"
	echo "  request $i: $code ${secs}s"
	[ "$code" = 207 ] && [ "$entries" = "$ENTRIES" ] || ok=0
done
check E2E-MOUNT-006 "concurrent requests to the unmounted storage succeed" test $ok -eq 1
check E2E-MOUNT-007 "only one gfarm2fs process for the mountpoint" \
	test "$(c_root "ps -eo args | grep '^gfarm2fs ' | grep -c -- ' $MP\$'")" -eq 1

########################################################################
section "background job MountpointsCleanup"

# Which files are removed is tested by the unit test.  Check that the job is
# registered and runs through the job runner of Nextcloud (info.xml,
# dependency injection and TimedJob).
JOB_CLASS='OCA\Files_external_gfarm\Cron\MountpointsCleanup'
occ background-job:list --class="$JOB_CLASS" --output=json > "$WORK/jobs.json" 2> /dev/null
JOB_ID=$(json "$WORK/jobs.json" "j[0]['id'] if len(j) == 1 else ''" 2> /dev/null)
check E2E-CLEAN-001 "background job MountpointsCleanup is registered (id=$JOB_ID)" test -n "$JOB_ID"
if [ -n "$JOB_ID" ]; then
	OLD2=/gf/A_regression_job_$(printf 'J%.0s' {1..27})
	DUMMY_PATHS+=("$OLD2" "$OLD2.gfarm2.conf")
	c_www "mkdir -m 700 '$OLD2' && echo x > '$OLD2.gfarm2.conf' && touch -d '-20 min' '$OLD2.gfarm2.conf' && touch -h -d '-20 min' '$OLD2'"
	occ background-job:execute --force-execute "$JOB_ID" > "$WORK/job.out" 2>&1
	check E2E-CLEAN-002 "background job runs through the job runner (occ background-job:execute)" \
		test "$(c_root "ls -d '$OLD2' '$OLD2.gfarm2.conf' 2>/dev/null | wc -l")" -eq 0
	check E2E-CLEAN-003 "the configured storage is still mounted after the background job" is_mounted
fi

########################################################################
section "umount_static stops jwt-agent"

if [ "$AUTH" = gfarm_xoauth2_jwtagent ]; then
	before=$(c_root "pgrep -c jwt-agent-core || true")
	helper "$NC_CONTAINER" php "$HELPER" umount_static 0 "$MP" > /dev/null 2>&1
	after=$(c_root "pgrep -c jwt-agent-core || true")
	check E2E-AGENT-001 "jwt-agent is stopped ($before -> $after)" test "$after" -lt "$before"
	check E2E-AGENT-002 "storage is unmounted" not_mounted
	read -r code entries secs <<< "$(propfind)"
	check E2E-AGENT-003 "next access logs on and mounts again (code=$code)" test "$code" = 207 -a "$entries" = "$ENTRIES"
else
	skip "E2E-AGENT-001 E2E-AGENT-002 E2E-AGENT-003" "stop of jwt-agent (not XOAUTH2+jwt-agent)"
fi

########################################################################
section "gfarm-mount timeout (INTRUSIVE)"

if [ "$INTRUSIVE" = 1 ]; then
	S=$(c_root "command -v gfsched")
	c_root "mv '$S' '$S.regression' && printf '#!/bin/sh\nexec sleep 300\n' > '$S' && chmod 755 '$S'"
	RESTORE_CMDS+=("[ -f '$S.regression' ] && mv -f '$S.regression' '$S'; pkill -f '^sleep 300\$'; true")
	unmount_storage
	out=$(helper -e GFARM_MOUNT_TIMEOUT=10 "$NC_CONTAINER" php "$HELPER" mount "$MOUNT_ID" 2> /dev/null | tail -1)
	echo "  $out"
	check E2E-TIMEOUT-001 "mount fails with StorageNotAvailableException after GFARM_MOUNT_TIMEOUT=10" \
		grep -q 'StorageNotAvailableException: gfarm-mount .* timed out after 10 seconds' <<< "$out"
	c_root "mv -f '$S.regression' '$S'"
	read -r code entries secs <<< "$(propfind)"
	check E2E-TIMEOUT-002 "storage is available again when gfsched responds (code=$code)" test "$code" = 207 -a "$entries" = "$ENTRIES"
else
	skip "E2E-TIMEOUT-001 E2E-TIMEOUT-002" "timeout (INTRUSIVE=0)"
fi

########################################################################
section "jwt-agent timeout (INTRUSIVE)"

if [ "$INTRUSIVE" = 1 ] && [ "$AUTH" = gfarm_xoauth2_jwtagent ]; then
	C=$(c_root "command -v jwt-agent-core")
	# stop jwt-agent and unmount, so that the next mount logs on
	helper "$NC_CONTAINER" php "$HELPER" umount_static 0 "$MP" > /dev/null 2>&1
	c_root "mv '$C' '$C.regression' && printf '#!/bin/sh\nexec sleep 300\n' > '$C' && chmod 755 '$C'"
	RESTORE_CMDS+=("[ -f '$C.regression' ] && mv -f '$C.regression' '$C'; pkill -f '^sleep 300\$'; true")
	out=$(helper -e GFARM_MOUNT_TIMEOUT=10 "$NC_CONTAINER" php "$HELPER" mount "$MOUNT_ID" 2> /dev/null | tail -1)
	echo "  $out"
	check E2E-AGENT-004 "logon fails with StorageNotAvailableException after GFARM_MOUNT_TIMEOUT=10" \
		grep -q 'StorageNotAvailableException: jwt-agent timed out after 10 seconds' <<< "$out"
	# timeout(1) kills the process group (jwt-agent-core started in the
	# background by jwt-agent)
	sleep 1
	check E2E-AGENT-005 "no jwt-agent-core is left after the timeout" \
		test "$(c_root "pgrep -fc '^sleep 300\$' || true")" -eq 0
	c_root "mv -f '$C.regression' '$C'; pkill -f '^sleep 300\$'; true"
	read -r code entries secs <<< "$(propfind)"
	check E2E-AGENT-006 "next access logs on and mounts again (code=$code)" test "$code" = 207 -a "$entries" = "$ENTRIES"
else
	skip "E2E-AGENT-004 E2E-AGENT-005 E2E-AGENT-006" "jwt-agent timeout (INTRUSIVE=0 or not XOAUTH2+jwt-agent)"
fi

########################################################################
section "recovery (INTRUSIVE)"

if [ "$INTRUSIVE" = 1 ]; then
	c_root "pkill -9 -f '^gfarm2fs .* $MP\$'"
	read -r code entries secs <<< "$(propfind)"
	check E2E-RECOVER-001 "the storage is available after gfarm2fs is killed (code=$code entries=$entries)" \
		test "$code" = 207 -a "$entries" = "$ENTRIES"
	docker restart "$NC_CONTAINER" > /dev/null
	for ((i = 0; i < 120; i++)); do
		[ "$(curl -s -o /dev/null -w '%{http_code}' "$NC_URL/status.php")" = 200 ] && break
		sleep 1
	done
	read -r code entries secs <<< "$(propfind)"
	check E2E-RECOVER-002 "the storage is available after the container is restarted (code=$code entries=$entries)" \
		test "$code" = 207 -a "$entries" = "$ENTRIES"
	check E2E-RECOVER-003 "gfarm2fs is mounted after the container is restarted" is_mounted
else
	skip "E2E-RECOVER-001 E2E-RECOVER-002 E2E-RECOVER-003" "recovery (INTRUSIVE=0)"
fi

########################################################################
section "logs"

HASH=${MP##*_}
n=$(c_root "tail -n +$((SYSLOG_START + 1)) /var/log/syslog | grep ' php: ' | grep -c -- '$HASH' || true")
check E2E-LOG-001 "syslog of the app has no unmasked mountpoint hash ($n)" test "$n" -eq 0
n=$(docker logs --since "$START_TS" "$NC_CONTAINER" 2>&1 | grep -E '^(WARN|ERR|INFO): ' | grep -c -- "$HASH" || true)
check E2E-LOG-002 "messages of gfarm-mount have no unmasked mountpoint hash ($n)" test "$n" -eq 0
c_root "tail -n +$((NCLOG_START + 1)) /var/log/nextcloud/nextcloud.log" > "$WORK/nextcloud.log"
python3 - "$WORK/nextcloud.log" > "$WORK/nclog.txt" <<'EOF'
import json, sys
expected = ('too many XOAUTH2+jwt-agent storages', 'regression-test: ')
for line in open(sys.argv[1]):
    try:
        j = json.loads(line)
    except ValueError:
        continue
    if j.get('level', 0) >= 3 and not any(e in j.get('message', '') for e in expected):
        print(j.get('time', ''), j.get('message', '')[:200])
EOF
n=$(helper "$NC_CONTAINER" php "$HELPER" password_in_log "$MOUNT_ID" "$NCLOG_START" 2> /dev/null | tail -1)
check E2E-LOG-003 "nextcloud.log does not contain the password of the storage ($n)" test "$n" = 0
n=$(wc -l < "$WORK/nclog.txt")
[ "$n" -gt 0 ] && sed "$MASK; s/^/    /" "$WORK/nclog.txt" | head -5
check E2E-LOG-004 "no unexpected errors in nextcloud.log ($n)" test "$n" -eq 0

########################################################################
section "storage with a wrong password"

# This is after "logs", because an error of a storage writes the password of
# another Gfarm storage in the stack trace in nextcloud.log (known issue).

code=$(api POST /userstorages "{\"mountPoint\":\"/regression-invalid\",\"backend\":\"gfarm\",\"authMechanism\":\"$AUTH\",\"backendOptions\":{\"gfarm_dir\":\"${GFARM_DIR:-/}\",\"insecureconn\":false,\"user\":\"regression-invalid\",\"password\":\"7fffffff 0000000000000000000000000000000000000000000000000000000000000000\"}}")
id=$(json "$WORK/api.out" "j.get('id', '')" 2> /dev/null)
[ -n "$id" ] && CREATED_STORAGES+=("$id")
status=$(json "$WORK/api.out" "j.get('status', '')" 2> /dev/null)
# 0: StorageNotAvailableException::STATUS_SUCCESS
check E2E-DENY-001 "status of the storage is an error (HTTP $code, status=$status)" \
	test "$code" = 201 -a -n "$status" -a "$status" != 0
# the owner is set by AuthMechanismGfarm when the controller creates it
check E2E-EDIT-003 "owner of the new storage is $NC_USER" \
	test "$(json "$WORK/api.out" "j['backendOptions'].get('storage_owner')")" = "$NC_USER"
read -r code entries secs <<< "$(propfind "$WORK/invalid.xml" /regression-invalid)"
# Nextcloud returns 207 with only the entry of the mount point itself
check E2E-DENY-002 "no files are listed (HTTP $code, entries=$entries)" test "$code" = 207 -a "$entries" -le 1
code=$(dav GET /regression-invalid/file1.txt)
check E2E-DENY-003 "a file cannot be read (HTTP $code)" test "$code" -ge 400
code=$(dav PUT /regression-invalid/file.txt -T "$WORK/src")
check E2E-DENY-004 "a file cannot be created (HTTP $code)" test "$code" -ge 400
if [ -n "$id" ]; then
	occ files_external:delete -y "$id" > /dev/null 2>&1
	CREATED_STORAGES=()
fi

########################################################################
# Tests without a result (e.g. in a branch not executed) are failures.
for id in $(grep -oE 'E2E-[A-Z]+-[0-9]{3}' "$0" | sort -u); do
	[[ " $RESULT_IDS " == *" $id "* ]] || fail "$id" "no result"
done

echo
summary="PASS=$PASS FAIL=$FAIL SKIP=$SKIP"
echo "### result: $summary ($(( $(date +%s) - START_TS ))s)"
echo "result: $summary" >> "$RESULT_FILE"
for t in "${FAILED_TESTS[@]}"; do echo "  failed: $t"; done
if [ "$SKIP" -gt 0 ] && [ "$ALLOW_SKIP" = 0 ]; then
	echo "  failed: tests are skipped (ALLOW_SKIP=0)"
	exit 1
fi
[ "$FAIL" -eq 0 ]
