#!/bin/bash
#
# Static checks for shell scripts (syntax check and shellcheck), and
# consistency of the test IDs and the minimum PHP version.
# The tools run in containers.  PHP syntax is checked by "make unit".
#
# usage: test/lint.sh
#
# environment variables:
#   SHELLCHECK_SEVERITY: minimum severity to report (default: warning)
#   CONTAINER_ENGINE: see test/container-run.sh

set -eu

cd "$(dirname "$0")/.."

SHELL_IMAGE=docker.io/library/debian:trixie-slim
SHELLCHECK_IMAGE=docker.io/koalaman/shellcheck:v0.12.0
SHELLCHECK_SEVERITY=${SHELLCHECK_SEVERITY:-warning}

# shell scripts: *.sh and files with a sh/bash shebang (no symlinks)
list_shell_scripts()
{
    git ls-files -z | while IFS= read -r -d '' f; do
        [ -f "$f" ] && [ ! -L "$f" ] || continue
        case "$f" in
        *.sh) echo "$f" ;;
        *) head -n 1 "$f" | grep -qE '^#! ?/bin/(ba)?sh' && echo "$f" ;;
        esac
    done || :
}

mapfile -t FILES < <(list_shell_scripts)
echo "shell scripts: ${#FILES[@]}"

status=0

echo "### syntax check (bash -n / sh -n)"
# shellcheck disable=SC2016  # expanded in the container
test/container-run.sh "$SHELL_IMAGE" bash -c '
    status=0
    for f; do
        sh=bash
        head -n 1 "$f" | grep -qE "^#! ?/bin/sh" && sh=sh
        $sh -n "$f" || { echo "FAIL: $f"; status=1; }
    done
    exit $status' bash "${FILES[@]}" || status=1

echo "### shellcheck (severity: ${SHELLCHECK_SEVERITY})"
test/container-run.sh "$SHELLCHECK_IMAGE" shellcheck \
    -S "$SHELLCHECK_SEVERITY" -f gcc "${FILES[@]}" || status=1

echo "### test IDs (the tests and doc/development.md)"
TEST_ID='(E2E|UNIT)-[A-Z0-9]+-[0-9]{3}'
if diff <(grep -ohE "$TEST_ID" test/regression.sh test/unit/*-test.* | sort -u) \
        <(grep -E '^- `' doc/development.md | grep -oE "$TEST_ID" | sort); then
    echo "OK"
else
    echo "FAIL: only in the tests (<) or doc/development.md (>)"
    status=1
fi

echo "### minimum PHP version (info.xml and test/unit/php-versions.env)"
INFO_XML=nextcloud/app-gfarm/html/custom_apps/files_external_gfarm/appinfo/info.xml
if diff <(sed -n 's/.*<php min-version="\([^"]*\)".*/\1/p' "$INFO_XML") \
        <(sed -n 's/^PHP_VERSION_MIN=//p' test/unit/php-versions.env); then
    echo "OK"
else
    echo "FAIL: only in info.xml (<) or php-versions.env (>)"
    status=1
fi

if [ $status -eq 0 ]; then
    echo "### result: OK"
else
    echo "### result: FAIL"
fi
exit $status
