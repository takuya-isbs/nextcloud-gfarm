#!/bin/bash
#
# Run a command in a disposable container, with the source tree mounted
# read-only on /src.  Only Docker or Podman is required on the host.
#
# usage: test/container-run.sh <image> <command> [<argument>...]
#
# environment variables:
#   CONTAINER_ENGINE: docker or podman (default: the one installed,
#     docker is preferred)
#   CONTAINER_OPTS: additional options of "run" (space separated)

set -eu
cd "$(dirname "$0")/.."

if [ -z "${CONTAINER_ENGINE:-}" ]; then
    for CONTAINER_ENGINE in docker podman none; do
        command -v "$CONTAINER_ENGINE" > /dev/null && break
    done
fi
if [ "$CONTAINER_ENGINE" = none ]; then
    echo >&2 "ERROR: docker or podman is required"
    exit 1
fi

image=$1
shift
# --entrypoint: some images have the command as the entrypoint
# label=disable: read the source tree on a host OS with SELinux
# shellcheck disable=SC2086
exec "$CONTAINER_ENGINE" run --rm --network none --security-opt label=disable \
    -v "$PWD:/src:ro" -w /src ${CONTAINER_OPTS:-} --entrypoint "$1" "$image" "${@:2}"
