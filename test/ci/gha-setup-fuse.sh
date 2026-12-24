#!/bin/bash
#
# Allow mounting gfarm2fs in containers on the runner of GitHub Actions
# (used by .github/workflows/regression-arch.yml)

set -eu

cd "$(dirname "$0")/../.."

ls -l /dev/fuse
# AppArmor profile of fusermount3 on the host (Ubuntu 26.04) denies
# mounting gfarm2fs in the container.  Keep the profile, and allow it by
# local additions
if [ -f /etc/apparmor.d/fusermount3 ]; then
	sudo install -D -m 644 apparmor-fusermount3 /etc/apparmor.d/local/fusermount3
	sudo apparmor_parser -r /etc/apparmor.d/fusermount3
fi
sudo aa-status 2> /dev/null | grep -i fuse || echo "no AppArmor profile for FUSE"
