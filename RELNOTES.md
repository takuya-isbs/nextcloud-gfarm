# Release notes for Nextcloud-Gfarm

## Nextcloud-Gfarm 2.3.2

Not released yet.

### Security fix

- the username of a Gfarm storage must not contain "/" to prevent
  `storage_id` collisions with `gfarm_dir` (since 1.0.0)
- the password of a Gfarm storage (e.g. the passphrase of jwt-agent or
  the shared key) was written in nextcloud.log in the stack trace of
  an exception (e.g. when logon failed); hide it with
  `#[\SensitiveParameter]` (PHP 8.2 or later)

### Bug fix

- GfarmAuthXOAuth2JWTAgent: serialize `JWT_AGENT_MAX_PER_USER` checks
  with `flock()` so concurrent logons cannot exceed the limit
  (since 2.3.0)
- Storage\Gfarm: also guard `rmdir`, `is_file`, `filetype`, `filesize`,
  `filemtime`, `file_get_contents`, `file_put_contents`, `unlink`,
  `rename`, `copy` and `writeStream` with `assertMounted()` so an
  unmounted directory is not accessed (since 2.3.0)
- MountpointsCleanup: detect `mount` command failures directly instead
  of masking them behind a pipeline, require a trailing `/` in
  `is_subdir()` so `/gf` does not match `/gfx`, guard `scandir()`
  against `false`, and log failed auto-unmounts (since 1.0.0)
- nextcloud/backup.sh: acquire the backup lock before registering
  cleanup traps so a second invocation cannot remove the running
  backup's lock or disable maintenance mode, and wait for background
  uploads before deleting `TMPDIR` (since 1.0.0)
- nextcloud/entrypoint0.sh: only back up the GSI proxy certificate
  when GSI authentication is enabled and the file exists, and avoid
  duplicating the XOAUTH2 block in `.gfarm2rc` on container restarts
  (since 1.0.0)
- Storage\Gfarm: fix `catch (Error)` namespace lookup so `\Error` is
  caught, avoid undefined array key warnings for missing `gfarm_dir`
  or `password`, join command output lines with newlines, write
  `SUPPORT_AUTH_TYPE_*` with `LOCK_EX`, and fix the "shared sey" typo
  (since 1.0.0)
- nextcloud/restore.sh: define `GF_SCHEME` when
  `NEXTCLOUD_BACKUP_USE_GFCP=1`; restore failed with an unbound
  variable error under `set -u` (since 1.0.0)
- volume-restore.sh: stop when a target directory already exists
  (except `./secrets` containing only `.gitkeep`) instead of
  overwriting it (since 2.2.1)
- Makefile: pass the destination file to `cp config.env` in
  `_REMOVE_ALL_FOR_DEVELOP`, and fix the typo `_REINSTAL_FOR_DEVELOP`
  -> `_REINSTALL_FOR_DEVELOP` (since 1.0.0)
- jwt-agent, myproxy-logon and gfstatus -S time out after
  GFARM_MOUNT_TIMEOUT seconds like gfarm-mount; the request (e.g.
  login) hung until the reverse proxy timed out when a jwt-server, a
  MyProxy server or a Gfarm server did not respond.  jwt-agent-core
  is also stopped when jwt-agent times out
- appinfo/info.xml: require Nextcloud 23 or later (as README.md says)
  and PHP 8.0 or later
- OIDC_LOGIN_URL, OIDC_LOGIN_CLIENT_ID, OIDC_LOGIN_CLIENT_SECRET,
  OIDC_LOGIN_LOGOUT_URL and OIDC_LOGIN_DEFAULT_QUOTA were not set
  correctly in oidc.config.php when they included "&", ";", "\\" or
  "'" (e.g. "&" in a logout URL)

### Updated feature

- revproxy: replace `nginxproxy/nginx-proxy:alpine` and
  `paulczar/omgwtfssl` with the official `nginx:stable` image and
  fixed templates (`revproxy/templates/`), removing the
  `/var/run/docker.sock` mount.  Standard `make` commands and the
  `certs` volume layout are kept; custom `docker-compose.override.yml`
  files using `VIRTUAL_HOST`, `DEFAULT_HOST` or `HTTPS_METHOD` should
  be migrated to the new templates
- static checks (test/lint.sh): bash -n / sh -n and shellcheck for
  shell scripts, and php -l on PHP 8.0 and 8.5, run by GitHub Actions
  on push and pull requests
- fix shellcheck errors and warnings in shell scripts
- unit test of the Gfarm external storage and gfarm-mount (`make unit`).
  `make lint` and `make unit` require only Docker or Podman
- regression test: test the timeout of jwt-agent, and check that
  nextcloud.log does not contain the password
- regression test on GitHub Actions with a minimal Gfarm file system,
  and with docker/dist of Gfarm for XOAUTH2+jwt-agent (test/ci/run.sh,
  `make ci` and `make test-e2e`), on amd64 and arm64
- regression test: test file operations through Nextcloud, recovery from
  failures, and a storage with a wrong password.  Cases which are tested by
  the unit test were removed
- apparmor-fusermount3: rules to add to the AppArmor profile of
  fusermount3 on the host OS (/etc/apparmor.d/fusermount3, e.g. Ubuntu
  26.04), which denies mounting gfarm2fs in the container
  ("fusermount3: mount failed: Permission denied"); see
  doc/apparmor.md
- README.md: proofread, and split into README.md and doc/*.md
  (configuration, operation, AppArmor, Keycloak and development);
  correct NEXTCLOUD_VERSION to set when downgrading is refused, and
  warn that "make reborn" and "make down" run "docker system prune -f"
- RELNOTE is converted to Markdown, and renamed to RELNOTES.md
- doc/keycloak.md: update for Keycloak 26.4 and Nextcloud 35; describe
  OIDC_LOGIN_URL and OIDC_LOGIN_LOGOUT_URL, which are required for
  Keycloak 17 or later

## Nextcloud-Gfarm 2.3.1

Released on 2026-12-07.

### Security fix

- the username of a Gfarm storage must not contain whitespace or
  control characters
- README.md: do not enable localstorage.allowsymlinks

### Bug fix

- when several requests found the same stale lock of gfarm-mount at
  the same time, they mounted the storage concurrently, and the storage
  could be unmounted and made unavailable for up to 10 minutes
  (introduced in 2.3.0)
- fix a performance regression in 2.3.0: gfarm-mount processed log
  messages even when debug was disabled

### Updated feature

- update default version to Gfarm 2.8.13
- check the authentication and the mount in one gfarm-mount process,
  and do not run id and whoami in config.sh; gfarm-mount takes about
  27% less time per request than in 2.2.1
- regression test: test concurrent requests with a stale lock, and
  tolerate other requests during the test
- jwt-agent 1.2.0 and jwt-logon 1.2.0 (pinned to the release tags);
  jwt-agent is built with Go 1.27.4, and the download is verified
- cyrus-sasl-xoauth2-idp 1.2.0 and scitokens-cpp v1.4.1 (pinned to
  the release tags)
- README.md: describe NETWORK1_SUBNET and NETWORK2_SUBNET, and how to
  run two or more instances on the same host

## Nextcloud-Gfarm 2.3.0

Released on 2026-12-03.

### Security fix

- the jwt-server URL for "XOAUTH2+jwt-agent" is restricted to the
  URLs specified by the administrator (JWT_SERVER_URLS); the
  authentication method is disabled if JWT_SERVER_URLS is empty
- limit the number of jwt-agent processes per user
  (JWT_AGENT_MAX_PER_USER)
- the Gfarm directory must be an absolute path without `,` or `\`
- use a keyed hash for mountpoint names, and mask it in logs
- remove leftover credential files of deleted storages
- "Insecure connection" is allowed only when the administrator sets
  GFARM_ALLOW_INSECURE_CONN=1

### Updated feature

- support Nextcloud 35
- update default version to Gfarm 2.8.12 and gfarm2fs 3.0.0 (FUSE 3)
- gfarm2fs runs multithreaded
- timeout of mounting a Gfarm storage (GFARM_MOUNT_TIMEOUT, default
  60 seconds); a request fails instead of hanging until the reverse
  proxy times out when a Gfarm server does not respond
- the Gfarm directory and "Insecure connection" are validated when the
  storage is saved
- add a regression test (test/regression.sh)

### Bug fix

- do not show an empty directory when gfarm2fs is not mounted, which
  could remove the file cache and the shares
- fix an infinite wait for a stale lock of gfarm-mount
- gfarm-mount left a stale lock when it was terminated by a signal,
  and removed the lock of another process when it was terminated while
  waiting for the lock
- do not remount when another process has just mounted the storage
- fix editing personal Gfarm storages on Nextcloud 34
- the cleanup job did not catch PHP errors
- do not save the detection result of authentication methods when
  gfstatus fails
- fix errors in README.md

See [Upgrade notes](doc/operation.md#upgrade-notes-from-221-or-earlier)
before upgrading.

## Nextcloud-Gfarm 2.2.1

Released on 2026-09-16.

### Updated feature

- support Nextcloud 34
- disable NEXTCLOUD_FILES_SCAN_TIME by default to speed up file scanning
- update default version to Gfarm 2.8.10

## Nextcloud-Gfarm 2.2.0

Released on 2026-06-08.

### Updated feature

- support Nextcloud 32 and 33
- update default version to Gfarm 2.8.9

## Nextcloud-Gfarm 2.1.1

Released on 2025-05-20.

### Updated feature

- update mariadb from 10.5 to 11.4

## Nextcloud-Gfarm 2.1.0

Released on 2025-05-18.

### Updated feature

- support Nextcloud 30 and 31
- update default version to Gfarm 2.8.7 and Gfarm2fs 1.2.22

## Nextcloud-Gfarm 2.0.0

Released on 2024-06-28.

### New feature

- support XOAUTH2 by jwt-agent
- support uploading big files

### New configuration parameter

- NEXTCLOUD_GFARM_UPLOAD_LIMIT - default is 0 (unlimited)

### Updated feature

- support Nextcloud 29
- update default version to Gfarm 2.8.4 and Gfarm2fs 1.2.21

## Nextcloud-Gfarm 1.0.4

Released on 2023-04-01.

### Updated feature

- support arm64
- more robust sanity check
- update default version to Gfarm 2.7.22 and Gfarm2fs 1.2.17

## Nextcloud-Gfarm 1.0.3

Released on 2023-03-25.

### Bug fix

- fix a problem such that file lists and settings cannot be accessed
  when a proxy certificate is expired, introduced in version 1.0.2.

## Nextcloud-Gfarm 1.0.2

Released on 2023-03-20.

### Updated feature

- update README.md
- make Gfarm access robust

## Nextcloud-Gfarm 1.0.1

Released on 2023-03-16.

### Updated feature

- support Gfarm 2.7.21 or later

## Nextcloud-Gfarm 1.0.0

Released on 2023-03-09.

This is a Nextcloud container with Gfarm backend storage, which
extends the official Nextcloud container image.  It includes an
external storage app for Gfarm that enables access to Gfarm file
system.
