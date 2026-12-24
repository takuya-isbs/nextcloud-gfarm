#!/bin/bash
#
# Unit test of nextcloud/gfarm-mount.  Run by test/unit/container.sh.
# gfarm2fs, ps, df and /proc/mounts are replaced with fakes.

set -u

FAKE=/tmp/fake
MP=/gf/A_alice_dir_abcdefghijklmnopqrstuvwxyz0
LOCK=$MP.lock
FAILED=0
COUNT=0

# State of the fake mount: $FAKE/process (gfarm2fs process exists) and
# $FAKE/mounted (it is in /proc/mounts)
cat > /nc-gfarm/config.sh <<'EOS'
CONFIG_LIB=/nc-gfarm/fake-lib.sh
EOS
cat > /nc-gfarm/fake-lib.sh <<'EOS'
FAKE=/tmp/fake
DEBUG() { :; }
WARN() { echo "WARN: $*" >> $FAKE/messages; }
ERR() { echo "ERR: $*" >> $FAKE/messages; }
ps() { [ ! -e $FAKE/process ] || echo "www-data 1 gfarm2fs -o x $(cat $FAKE/process)"; }
df() {
    if [ -e $FAKE/mounted ]; then echo "gfarm2fs 1 1 1 1% $(cat $FAKE/mounted)"
    else echo "tmpfs 1 1 1 1% /gf"; fi
}
awk() {
    if [ "${*: -1}" = /proc/mounts ]; then
        { [ ! -e $FAKE/mounted ] || echo "gfarm2fs $(cat $FAKE/mounted) fuse.gfarm2fs rw 0 0"; } \
            | command awk "${@:1:$#-1}"
    else
        command awk "$@"
    fi
}
mount_gfarm2fs() {
    echo "mount $1 $2" >> $FAKE/log
    if [ -e $FAKE/mount.sleep ]; then sleep "$(cat $FAKE/mount.sleep)"; fi
    [ ! -e $FAKE/mount.fail ] || return 3
    echo "$1" > $FAKE/process
    echo "$1" > $FAKE/mounted
}
umount_gfarm2fs() {
    echo "umount $1" >> $FAKE/log
    [ -e $FAKE/mounted ] || return 1
    rm -f $FAKE/process $FAKE/mounted
}
EOS

gfarm_mount() {  # gfarm_mount <mode> [<auth_type>] [<gfarm_conf>]
    /nc-gfarm/gfarm-mount "$1" /home/alice "$MP" "${2-sharedsecret}" "${3-/gf/conf}" \
        /dev/null /dev/null trace > "$FAKE/stdout" 2> /dev/null
}
same() {  # same <expected> <actual> <label>
    [ "$1" = "$2" ] || ERRORS+=("$3: expected '$1', actual '$2'")
}
mounts() { grep -c '^mount ' "$FAKE/log" || :; }
umounts() { grep -c '^umount ' "$FAKE/log" || :; }
reset() {
    find /gf "$FAKE" -mindepth 1 -delete
    mkdir "$MP"
    echo gfsd1 > "$FAKE/gfsched.out"
    : > "$FAKE/log"
}
# definition of a function in gfarm-mount
function_of() { sed -n "/^$1()/,/^}/p" /nc-gfarm/gfarm-mount; }
old_dir() { mkdir "$1"; touch -d '5 minutes ago' "$1"; }
run_test() {  # run_test <ID> <description> <function>
    ERRORS=()
    COUNT=$((COUNT + 1))
    reset
    "$3"
    if [ ${#ERRORS[@]} -eq 0 ]; then
        echo "  PASS: $1 $2"
    else
        echo "  FAIL: $1 $2"
        printf '        %s\n' "${ERRORS[@]}"
        FAILED=1
    fi
}

t_status() {
    local mode auth authrc process mounted expected
    while read -r mode auth authrc process mounted expected; do
        reset
        for c in gfkey grid-proxy-info jwt-agent; do echo "$authrc" > "$FAKE/$c.status"; done
        [ "$process" = - ] || echo "$process" > "$FAKE/process"
        [ "$mounted" = - ] || echo "$mounted" > "$FAKE/mounted"
        gfarm_mount "$mode" "$auth"
        same "$expected" $? "$mode $auth auth=$authrc process=$process mounted=$mounted"
        same 0 "$(mounts)" "$mode: not mounted by a check"
    done <<EOS
CHECK_MOUNT sharedsecret 0 $MP $MP 0
CHECK_MOUNT sharedsecret 0 - - 1
CHECK_MOUNT sharedsecret 0 $MP - 1
CHECK_MOUNT sharedsecret 0 - $MP 1
CHECK_MOUNT sharedsecret 0 ${MP}x ${MP}x 1
CHECK_AUTH sharedsecret 0 - - 0
CHECK_AUTH sharedsecret 1 - - 1
CHECK_AUTH myproxy 0 - - 0
CHECK_AUTH myproxy 1 - - 1
CHECK_AUTH gsi 1 - - 1
CHECK_AUTH jwt-agent 0 - - 0
CHECK_AUTH jwt-agent 1 - - 1
CHECK_AUTH unknown 0 - - 1
CHECK_AUTH_MOUNT jwt-agent 0 $MP $MP 0
CHECK_AUTH_MOUNT jwt-agent 0 - - 1
CHECK_AUTH_MOUNT jwt-agent 1 $MP $MP 2
CHECK_AUTH_MOUNT jwt-agent 1 - - 2
UNKNOWN sharedsecret 0 - - 1
EOS
    gfarm_mount CHECK_AUTH sharedsecret ""
    same 1 $? "without gfarm2.conf"
}

t_mount() {
    gfarm_mount MOUNT; same 0 $? "MOUNT"
    same "mount $MP /home/alice" "$(grep '^mount' "$FAKE/log")" "arguments"
    gfarm_mount MOUNT; same 0 $? "MOUNT again"
    same 1 "$(mounts)" "MOUNT does nothing when mounted"
    gfarm_mount REMOUNT; same 0 $? "REMOUNT"
    same "2 1" "$(mounts) $(umounts)" "REMOUNT unmounts and mounts"
    same no "$([ -e "$LOCK" ] && echo yes || echo no)" "lock is left"
}

t_mount_error() {
    : > "$FAKE/gfsched.out"
    gfarm_mount REMOUNT; same 1 $? "no gfsd"
    same 0 "$(mounts)" "not mounted without gfsd"
    same "No available gfsd (UDP connection may not be available)" "$(cat "$FAKE/stdout")" "message"
    echo gfsd1 > "$FAKE/gfsched.out"
    touch "$FAKE/mount.fail"
    gfarm_mount REMOUNT; same 3 $? "status of the failed mount"
    same "gfarm2fs mount failed: mountpoint=/gf/A_alice_dir_abcdef..." "$(cat "$FAKE/stdout")" "message"
    same no "$([ -e "$LOCK" ] && echo yes || echo no)" "lock is left"
}

t_stale_lock() {
    old_dir "$LOCK"
    gfarm_mount REMOUNT; same 0 $? "stale lock"
    same 1 "$(mounts)" "mounted"
    # a leftover of a process killed while taking over the lock
    reset; old_dir "$LOCK"; old_dir "$LOCK.takeover"
    gfarm_mount REMOUNT; same 0 $? "stale lock and takeover lock"
    same "" "$(ls -d "$LOCK"* 2> /dev/null)" "locks are left"
    # another process has taken over the lock, and locked it again, after
    # this process found the stale lock
    reset; mkdir "$LOCK"
    (
        # shellcheck disable=SC2034  # used by the functions
        lockfile=$LOCK takeover_lock=$LOCK.takeover
        LOG_WARN() { :; }
        eval "$(function_of lock_expired; function_of takeover_stale_lock)"
        takeover_stale_lock
    )
    same 1 $? "new lock is not taken over"
    same "$LOCK" "$(ls -d "$LOCK"*)" "new lock is kept"
}

t_lock_wait() {
    mkdir "$LOCK"
    gfarm_mount REMOUNT & local pid=$!
    sleep 1.5
    same 0 "$(mounts)" "waits for the lock"
    echo "$MP" > "$FAKE/process"; echo "$MP" > "$FAKE/mounted"  # by another process
    rmdir "$LOCK"
    wait $pid; same 0 $? "status"
    same "0 0" "$(mounts) $(umounts)" "the mount by another process is kept"
}

t_concurrent() {
    local stale pids p
    for stale in 0 1; do
        reset
        [ $stale -eq 0 ] || old_dir "$LOCK"
        echo 1 > "$FAKE/mount.sleep"
        pids=()
        for _ in 1 2 3 4 5; do gfarm_mount REMOUNT & pids+=($!); done
        for p in "${pids[@]}"; do wait "$p"; same 0 $? "status (stale=$stale)"; done
        same 1 "$(mounts)" "mounted once (stale=$stale)"
        same "" "$(ls -d "$LOCK"* 2> /dev/null)" "locks are left (stale=$stale)"
    done
}

t_killed() {
    # while waiting for the lock of another process
    mkdir "$LOCK"
    timeout 1 /nc-gfarm/gfarm-mount REMOUNT /d "$MP" sharedsecret /gf/conf /dev/null /dev/null t > /dev/null 2>&1
    same 124 $? "timeout while waiting"
    same yes "$([ -e "$LOCK" ] && echo yes || echo no)" "lock of another process is kept"
    # while mounting, and while gfsched hangs
    local name
    for name in mount gfsched; do
        reset
        echo 32 > "$FAKE/$name.sleep"
        timeout 1 /nc-gfarm/gfarm-mount REMOUNT /d "$MP" sharedsecret /gf/conf /dev/null /dev/null t > /dev/null 2>&1
        same 124 $? "timeout in $name"
        same no "$([ -e "$LOCK" ] && echo yes || echo no)" "lock is left in $name"
    done
}

t_mask() {
    local in out n=0
    eval "$(function_of mask_hash)"
    while IFS=$'\t' read -r in out; do
        [[ $in == \#* ]] && continue
        same "$out" "$(mask_hash "$in")" "$in"
        n=$((n + 1))
    done < mask-hash-cases.txt
    [ $n -gt 0 ] || ERRORS+=("no cases")
}

run_test UNIT-GFMOUNT-001 "exit status of each mode" t_status
run_test UNIT-GFMOUNT-002 "MOUNT and REMOUNT" t_mount
run_test UNIT-GFMOUNT-003 "errors of mounting" t_mount_error
run_test UNIT-GFMOUNT-004 "hash of the mountpoint is masked" t_mask
run_test UNIT-LOCK-001 "stale locks are removed" t_stale_lock
run_test UNIT-LOCK-002 "the mount by another process is used after waiting" t_lock_wait
run_test UNIT-LOCK-003 "concurrent processes mount once" t_concurrent
run_test UNIT-LOCK-004 "a killed process removes only its own lock" t_killed

echo "### gfarm-mount: $COUNT tests"
exit $FAILED
