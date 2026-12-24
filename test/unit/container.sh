#!/bin/bash
#
# Run the unit tests in a disposable container (see "make unit").
# This replaces commands of the system: do not run it on a host.

set -eu
if [ "${UNIT_TEST_CONTAINER:-}" != 1 ]; then
    echo >&2 "ERROR: run this with \"make unit\""
    exit 1
fi
cd /src/test/unit

mkdir -p /gf /tmp/fake /nc-gfarm
for c in gfstatus gfkey gfsched gfarm2fs fusermount jwt-agent grid-proxy-info mount; do
    install -m 755 fake-command.sh "/usr/local/bin/$c"
done
install -m 755 fake-command.sh /nc-gfarm/myproxy-logon
install -m 755 fake-command.sh /nc-gfarm/gfarm-mount

status=0
echo "### php -l"
while IFS= read -r f; do
    php -l "$f" > /dev/null || { echo "FAIL: $f"; status=1; }
done < <(find /src/nextcloud/app-gfarm /src/test -name '*.php')

echo "### unit test of the app (PHP $(php -r 'echo PHP_VERSION;'))"
php app-test.php || status=1

echo "### unit test of gfarm-mount"
install -m 755 /src/nextcloud/gfarm-mount /nc-gfarm/gfarm-mount
bash gfarm-mount-test.sh || status=1

[ $status -eq 0 ] && echo "### result: OK" || echo "### result: FAIL"
exit $status
