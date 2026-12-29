# Development

This is a part of the documents of [Nextcloud-Gfarm](../README.md).

## Development tests

Run these commands in the top directory of the source tree:

| Command | Contents | Gfarm (`CI_GFARM`) | Authentication |
|---|---|---|---|
| `make lint` | static checks of shell scripts, and test IDs | not used | - |
| `make unit` | syntax check of PHP files, and unit test | not used (fake commands) | - |
| `make ci` | `make lint`, `make unit`, build of the image, and E2E test | `minimal`: gfmd, gfsd and PostgreSQL in a container | Gfarm shared key |
| `make test-e2e` | build of the image, and E2E test | `docker-dist`: `docker/dist` of the Gfarm source tree | XOAUTH2+jwt-agent |

- Before pushing: run `make ci`.
- Changes of authentication, jwt-agent, mounting or the image: also run
  `make test-e2e`.
- Requirements:
  - `make lint` and `make unit`: Docker or Podman (`CONTAINER_ENGINE`), and
    git.  The checks run in containers.
  - `make ci` and `make test-e2e`: also Docker with Compose and Buildx,
    `/dev/fuse`, `curl` and `python3`.  `zstd` is required to save the
    image.
- On a host OS that has the AppArmor profile of fusermount3, see
  [AppArmor on the host OS](apparmor.md).

### Static checks and unit test

- `make lint` runs `test/lint.sh`: `bash -n`/`sh -n`, shellcheck (severity:
  warning, see `.shellcheckrc`), and consistency of the test IDs and the
  minimum PHP version.
  `SHELLCHECK_SEVERITY=style make lint` shows more suggestions.
- `make unit` runs `php -l` and `test/unit/` in the official PHP images of
  the oldest and newest versions in `test/unit/php-versions.env`.
  `make unit PHP_VERSION=8.3` uses only the specified version.  The image
  of Nextcloud-Gfarm is not required.

### Regression test with Gfarm in Docker

`make ci` and `make test-e2e` call `test/ci/run.sh`.  It builds the image,
starts Nextcloud-Gfarm, creates a test user and a Gfarm storage, runs
`test/regression.sh`, and removes the containers.

- To keep the containers, set `KEEP=1`.  They can be used to repeat the
  test and to investigate a problem:

  ```bash
  KEEP=1 make test-e2e
  CI_GFARM=docker-dist test/ci/run.sh test   # repeat the test
  CI_GFARM=docker-dist test/ci/run.sh logs
  CI_GFARM=docker-dist test/ci/run.sh down   # remove the containers
  ```

- Result: `test/ci/work/result.txt` (`minimal`) or
  `test/ci/work/docker-dist/result.txt` (`docker-dist`).  It contains the
  source revision, the architecture, the image ID and the result of each
  test.
- Skipped tests: the tests only for XOAUTH2+jwt-agent are skipped with
  `minimal`.  With `docker-dist`, the test fails if any test is skipped.
- Isolation: the docker compose projects are `nc-ci` and `nc-ci-dist`, and
  the ports on 127.0.0.1 are 59180 and 59181.  Both tests can run at the
  same time.
- The image is built with `docker-compose.yml` for users, and the
  containers are started with `test/ci/docker-compose.yml` only for the
  test.  Only `nextcloud/commit_hash.sh` is shared with Nextcloud-Gfarm
  started by `make` in the same directory (overwritten).
- See the comments in `test/ci/run.sh` for the other subcommands and the
  environment variables.

### Prepare docker/dist for `make test-e2e`

- Place this directory in the top directory of the Gfarm source tree
  (`<gfarm>/nextcloud-gfarm`), or set `DOCKER_DIST_DIR`.
- Start Gfarm, jwt-server and Keycloak.  See "Explore on virtual clusters"
  and "For OAuth authentication" in `docker/dist/README.md` of Gfarm for
  details.  Run once with empty volumes:

  ```bash
  cd <gfarm>/docker/dist
  sh ./minica.sh
  docker compose build --build-arg UID=$(id -u) c1
  docker compose up -d
  docker exec -u "$USER" -w "/home/$USER/gfarm/docker/dist" gfarm-c1 \
    sh ./all.sh
  cd jwt-server
  make init-jwt-server1
  docker compose up -d jwt-server-front
  ```

- The test creates the user `ncgfarmtest` in Keycloak and Gfarm, and the
  Gfarm directory `/nextcloud-gfarm-test`, and removes them at the end.
  The other users and the settings in `docker/dist` are not modified.

### Regression test with your own environment

`test/regression.sh` can also be run with a running Nextcloud-Gfarm.

- Use a test environment (not a production environment): the test
  unmounts and mounts the storage several times, creates and deletes
  test storages and files, temporarily replaces gfsched and jwt-agent-core in
  the container, kills gfarm2fs, and restarts the container
  (`INTRUSIVE=0` to skip the last three).
- Prepare a Nextcloud test user who has a Gfarm external storage that
  can be mounted (e.g. XOAUTH2+jwt-agent with `JWT_SERVER_URLS`).
- Avoid accessing the test environment (e.g. with a web browser) while
  the test runs; other requests may interfere with some tests.
- Run:

  ```bash
  NC_URL=http://localhost:<port> NC_USER=<user> NC_PASS_FILE=<file> \
  NC_MOUNT=/<mount point> NC_CONTAINER=nextcloud-gfarm-nextcloud-1 \
  test/regression.sh
  ```

## Test inventory and IDs

- Each test has an ID in the `<LAYER>-<CATEGORY>-<NNN>` format.  It is
  written in the result.
  - `UNIT`: `test/unit/`.  Nextcloud classes and external commands are
    replaced with fakes.
  - `E2E`: `test/regression.sh`.  Nextcloud and a real Gfarm file system.
- Which layer to add a test to:
  - Branches, invalid values, boundaries, errors and races: `UNIT`.
    Add a row to the table of an existing test if possible.
  - Only what cannot be confirmed without real Nextcloud, gfarm2fs, Gfarm
    or jwt-agent: `E2E`.  Do not repeat the cases of `UNIT`.
  - Functions of Nextcloud itself: not tested.
- When adding, removing or renaming a test, update the list below.
  `make lint` checks that the IDs in the tests and the list are the same.
- An E2E test without a result (`PASS`, `FAIL` or `SKIP`) is a failure.

### Unit test

`UNIT-PARAM-*`: validation of the parameters, on save and on use

- `UNIT-PARAM-001`: insecure connection is allowed only by the administrator
- `UNIT-PARAM-002`: invalid parameters are rejected on save
- `UNIT-PARAM-003`: invalid parameters are rejected on use

`UNIT-SCHEME-*`: authentication schemes

- `UNIT-SCHEME-001`: type and method for each authentication scheme
- `UNIT-SCHEME-002`: unknown or unimplemented schemes are rejected
- `UNIT-SCHEME-003`: schemes not supported by Gfarm are rejected
- `UNIT-SCHEME-004`: schemes of the backend are supported by the storage and gfarm-mount

`UNIT-OPTION-*`: mount type and owner set for a storage

- `UNIT-OPTION-001`: mount type and owner of the storage
- `UNIT-OPTION-002`: personal storage without a valid owner is rejected

`UNIT-JWTURL-*`: `JWT_SERVER_URLS`

- `UNIT-JWTURL-001`: list of the allowed URLs, and visibility
- `UNIT-JWTURL-002`: only the allowed URLs are used
- `UNIT-JWTURL-003`: logon does not run jwt-agent for a URL not allowed

`UNIT-ID-*`: storage ID and mountpoint name

- `UNIT-ID-001`: storage ID is not changed (compatibility)
- `UNIT-ID-002`: name of the mountpoint
- `UNIT-ID-003`: mountpoint depends on the password, the URL and the secret

`UNIT-MASK-*`: secrets in messages

- `UNIT-MASK-001`: hash of the mountpoint is masked
- `UNIT-MASK-002`: logs and exceptions have neither the hash nor the password

`UNIT-CONF-*`: files for authentication

- `UNIT-CONF-001`: files for each authentication scheme
- `UNIT-CONF-002`: whether the files are ready

`UNIT-DETECT-*`: detection of authentication methods (`gfstatus -S`)

- `UNIT-DETECT-001`: result of gfstatus is saved and reused
- `UNIT-DETECT-002`: failed result is not saved
- `UNIT-DETECT-003`: timeout is a temporary error, and is not saved

`UNIT-TIMEOUT-*`: `GFARM_MOUNT_TIMEOUT`

- `UNIT-TIMEOUT-001`: GFARM_MOUNT_TIMEOUT
- `UNIT-TIMEOUT-002`: hung commands are stopped with their child processes

`UNIT-MOUNT-*`: sequence of mounting, and guard of an unmounted directory

- `UNIT-MOUNT-001`: commands for each state of the storage
- `UNIT-MOUNT-002`: arguments of gfarm-mount are escaped
- `UNIT-MOUNT-003`: unmounted directory is not served

`UNIT-AGENT-*`: jwt-agent

- `UNIT-AGENT-001`: arguments and passphrase of jwt-agent
- `UNIT-AGENT-002`: JWT_AGENT_MAX_PER_USER

`UNIT-CLEAN-*`: unmounting, and the job `MountpointsCleanup`

- `UNIT-CLEAN-001`: unmounting removes the files, and stops jwt-agent
- `UNIT-CLEAN-002`: leftover files are removed only when old and not configured
- `UNIT-CLEAN-003`: only the mounts not configured are unmounted

`UNIT-GFMOUNT-*`: `gfarm-mount`

- `UNIT-GFMOUNT-001`: exit status of each mode
- `UNIT-GFMOUNT-002`: MOUNT and REMOUNT
- `UNIT-GFMOUNT-003`: errors of mounting
- `UNIT-GFMOUNT-004`: hash of the mountpoint is masked

`UNIT-LOCK-*`: locks of `gfarm-mount`

- `UNIT-LOCK-001`: stale locks are removed
- `UNIT-LOCK-002`: the mount by another process is used after waiting
- `UNIT-LOCK-003`: concurrent processes mount once
- `UNIT-LOCK-004`: a killed process removes only its own lock

### E2E test

(J): only for XOAUTH2+jwt-agent.  It is skipped with `minimal`.

`E2E-ENV-*`: the app in the image

- `E2E-ENV-001`: `files_external_gfarm` is enabled

`E2E-BASE-*`: local storage of Nextcloud, only to tell a problem of Nextcloud itself

- `E2E-BASE-001`: create a file
- `E2E-BASE-002`: delete a file

`E2E-MOUNT-*`: mounting with gfarm2fs

- `E2E-MOUNT-001`: the storage is listed
- `E2E-MOUNT-002`: gfarm2fs is mounted
- `E2E-MOUNT-003`: gfarm2fs is multithreaded
- `E2E-MOUNT-004`: owner file of jwt-agent (J)
- `E2E-MOUNT-005`: permission of the directory of jwt-agent (J)
- `E2E-MOUNT-006`: concurrent requests to the unmounted storage succeed
- `E2E-MOUNT-007`: only one gfarm2fs process runs

`E2E-FILE-*`: file operations over WebDAV

- `E2E-FILE-001`: create a directory
- `E2E-FILE-002`: create a file (empty, small, large, and special characters)
- `E2E-FILE-003`: read the files
- `E2E-FILE-004`: compare the files with those on Gfarm
- `E2E-FILE-005`: overwrite a file with a smaller one
- `E2E-FILE-006`: read the overwritten file
- `E2E-FILE-007`: rename a file
- `E2E-FILE-008`: delete a file
- `E2E-FILE-009`: list the files
- `E2E-FILE-010`: the owner on Gfarm is the user of the storage
- `E2E-FILE-011`: read a file created on Gfarm without Nextcloud
- `E2E-FILE-012`: a file without permission on Gfarm cannot be read
- `E2E-FILE-013`: delete a directory
- `E2E-FILE-014`: the directory is deleted on Gfarm
- `E2E-FILE-015`: the other files are not changed

`E2E-VALID-*`: Nextcloud calls the validation of each class

- `E2E-VALID-001`: `Backend\Gfarm`
- `E2E-VALID-002`: `AuthMechanismGfarm`
- `E2E-VALID-003`: `XOAuth2JWTAgent`
- `E2E-VALID-004`: no storage is created by the rejected requests

`E2E-EDIT-*`: options set through the controllers of Nextcloud

- `E2E-EDIT-001`: saving unchanged settings succeeds
- `E2E-EDIT-002`: the internal options are kept
- `E2E-EDIT-003`: owner of a new storage

`E2E-GUARD-*`: an unmounted directory is not served as a storage

- `E2E-GUARD-001`: access to the unmounted storage is an error
- `E2E-GUARD-002`: the next access mounts it again

`E2E-CLEAN-*`: background job

- `E2E-CLEAN-001`: the job is registered
- `E2E-CLEAN-002`: the job runs through the job runner
- `E2E-CLEAN-003`: the configured storage is still mounted

`E2E-AGENT-*`: processes of jwt-agent

- `E2E-AGENT-001`: jwt-agent is stopped (J)
- `E2E-AGENT-002`: the storage is unmounted (J)
- `E2E-AGENT-003`: the next access logs on and mounts it again (J)
- `E2E-AGENT-004`: jwt-agent times out (J)
- `E2E-AGENT-005`: no jwt-agent process is left (J)
- `E2E-AGENT-006`: the storage is available after recovery (J)

`E2E-TIMEOUT-*`: Gfarm does not respond

- `E2E-TIMEOUT-001`: mounting times out
- `E2E-TIMEOUT-002`: the storage is available after recovery

`E2E-RECOVER-*`: recovery from failures

- `E2E-RECOVER-001`: gfarm2fs is killed
- `E2E-RECOVER-002`: the container is restarted
- `E2E-RECOVER-003`: gfarm2fs is mounted after the restart

`E2E-LOG-*`: contents of the logs

- `E2E-LOG-001`: no mountpoint hash in syslog
- `E2E-LOG-002`: no mountpoint hash in the messages of `gfarm-mount`
- `E2E-LOG-003`: no password in nextcloud.log
- `E2E-LOG-004`: no unexpected errors in nextcloud.log

`E2E-DENY-*`: storage with a wrong password

- `E2E-DENY-001`: the status is an error
- `E2E-DENY-002`: no files are listed
- `E2E-DENY-003`: a file cannot be read
- `E2E-DENY-004`: a file cannot be created

## GitHub Actions

They run on push to any branch, on pull requests, and manually.

- Commands: the same as the procedures in this document.
  - Where a workflow uses another command for the cache or parallel jobs,
    write the comment `equivalent to <command>` in the workflow.
  - When changing a procedure, also change the workflow, and vice versa.
- `.github/workflows/lint.yml`: `make lint` and `make unit`.
- `.github/workflows/regression.yml` calls `regression-arch.yml` for each of
  amd64 and arm64, which do not wait for each other:
  1. Build the image once (`test/ci/run.sh build` and `save`).  The
     source revision, the image ID, the architecture and the build
     arguments are recorded in `image-info.json`.
  2. Verify and test the same image with `minimal` and `docker-dist`
     (`test/ci/run.sh load`, and `up` and `test` with `CI_BUILD=0`).  The
     results are saved as the artifacts `result-minimal-<arch>` and
     `result-docker-dist-<arch>`.

## Use the Gfarm docker/dev environment

- run `ln -s <path to gfarm/docker/dev/mnt/COPY_DIR> /work/gfarm-dev`
- and run `mkdir /work/nextcloud-gfarm-home/` (and change its owner to you)
- and run `make init-dev`
- and run `./copy_home_files.sh` to copy files into containers

Or create `template-override.env` for your environment, and run `make init`.

To use apt-cacher-ng, add
"jwt-server,www.nextcloud.com,www.startpage.com,www.eff.org,www.edri.org" to
no_proxy.

## Change the Nextcloud-Gfarm version

- update `version.sh`
- update `RELNOTES.md` (the version and the release date)
- update
  `nextcloud/app-gfarm/html/custom_apps/files_external_gfarm/appinfo/info.xml`:`version`
- `git tag -a <VERSION> -m 'v<VERSION>'`
- `git push origin <VERSION>`

## Upgrade the Nextcloud version

- update `template-common.env`:`NEXTCLOUD_VERSION`
- update
  `nextcloud/app-gfarm/html/custom_apps/files_external_gfarm/appinfo/info.xml`:`max-version`
- update `test/unit/php-versions.env`:`PHP_VERSION_MAX` to the PHP version of
  the new image (`docker run --rm nextcloud:<VERSION> php -v`)
- follow the [Upgrade to a newer
  Nextcloud](operation.md#upgrade-to-a-newer-nextcloud) section
- test Nextcloud-Gfarm
  - check `Administration settings` -> `Overview`
  - check `External storage` -> `Add storage` -> `Gfarm`
    - add new Gfarm folder
    - change the existing Gfarm folder (change Gfarm directory)
    - check if the old directory was automatically unmounted (use `df`
      command)
  - check logs (`Logging`)
  - run `make ci` and `make test-e2e`
- also set up a new environment from scratch with the new version, and test it
- If the source is modified for the new version, also set up new environments
  with the previous Nextcloud versions, and test them to check compatibility
