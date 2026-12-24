#!/bin/bash
#
# Fake of the external commands called by the app and gfarm-mount.
# Installed with the name of each command by test/unit/container.sh.
#
# $FAKE/log: called commands
# $FAKE/<command>.out, $FAKE/<command>.status, $FAKE/<command>.sleep:
#   output, exit status (default: 0) and time to sleep
# "<command>-<first argument>" is preferred to "<command>".

FAKE=/tmp/fake
name=$(basename "$0")
echo "$name $*" >> "$FAKE/log"
key=$name
[ -e "$FAKE/$name-${1:-}.status" ] && key="$name-$1"

if [ "$name" = jwt-agent ] && [ "${1:-}" = -s ]; then
    { echo "stdin=$(cat)"; echo "JWT_USER_PATH=$JWT_USER_PATH"; } > "$FAKE/jwt-agent.input"
fi
if [ -e "$FAKE/$key.sleep" ]; then
    # a child process, as jwt-agent-core of jwt-agent
    sleep "$(cat "$FAKE/$key.sleep")" &
    wait
fi
[ -e "$FAKE/$key.out" ] && cat "$FAKE/$key.out"
exit "$(cat "$FAKE/$key.status" 2> /dev/null || echo 0)"
