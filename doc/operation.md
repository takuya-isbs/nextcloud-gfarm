# Operation

This is a part of the documents of [Nextcloud-Gfarm](../README.md).

See also [Configuration file (config.env)](configuration.md).

## Stop and Start services (all containers)

stop:

```bash
make stop
```

start:

```bash
make restart-withlog
### press Ctrl-C to stop displaying the log messages
```

## After updating the configuration (config.env)

Recreate the containers to apply the changes:

```bash
make reborn
```

or

```bash
make reborn-withlog
```

WARNING: `make reborn` (and `make reborn-withlog` and `make down`) also runs
`docker system prune -f`, which removes all stopped containers, unused networks,
dangling images and the build cache on the host, including those of other
projects.

## Update containers

Run `make reborn` after any of the following:

- updating the source of Nextcloud-Gfarm (e.g. `git pull`)
- updating `config.env`
- updating docker-compose.yml
- running `make build-nocache`, which rebuilds the image without the cache to
  update the packages in it

### Migrating a custom `docker-compose.override.yml` from `nginx-proxy`

If you copied `docker-compose.override.yml.http` or `.https` instead of
keeping the symlink, update it for the official `nginx:stable` image:

- Remove `VIRTUAL_HOST`, `DEFAULT_HOST`, `HTTPS_METHOD`, and the
  `/var/run/docker.sock` mount.
- Set `REVPROXY_MODE` (`http` or `https`), `SERVER_NAME`, `HTTP_PORT`,
  `HTTPS_PORT` (for `https`), `UPSTREAM_URL=http://nextcloud:80`, and
  `NGINX_ENVSUBST_FILTER` from the current `docker-compose.override.yml.http`
  or `.https` template.

## Use a shell in the Nextcloud container

Nextcloud user (www-data):

```bash
make shell
```

root user:

```bash
make shell-root
```

## Logging

- Nextcloud log (nextcloud.log): it can be displayed in one of the following
  ways.
  - Nextcloud UI -> Logging
  - /var/log/nextcloud/nextcloud.log in the nextcloud container
  - run `make nextcloud.log` on the host OS
  - It is included in LOCAL-BACKUP.
- run `make logs` to show the logs of the nextcloud container.
- run `make logs@<container name>` to show the logs of the other containers.
- run `make logs-follow` or `make logs-follow@<container name>` to follow the
  logs.
- NOTE: The logs of the containers other than the nextcloud container are not
  included in the backup, and are removed by `make reborn` or `make down`.

The logging driver can be changed in docker-compose.override.yml
(not tested).

- <https://docs.docker.com/compose/compose-file/compose-file-v3/#logging>
- <https://docs.docker.com/config/containers/logging/configure/>

## Synchronize files from Gfarm

```bash
make files-scan
```

NOTE: This runs automatically at the time specified by NEXTCLOUD_FILES_SCAN_TIME
(disabled by default).

## Trash

When files are deleted, Nextcloud moves them to the trash bin in the local
storage.  This may take a long time, or may fill up the local storage when the
files are large.  You can disable this feature by disabling the 'Deleted files'
app in the Nextcloud UI, or by the following commands:

```bash
make shell
### in the shell of the container
html/occ app:disable files_trashbin
```

## Update Gfarm credential

This section is only for NEXTCLOUD_GFARM_USE_GFARM_FOR_DATADIR=1.
Use one of the following according to the authentication method of
the Gfarm system user.

To copy the Gfarm shared key into the container:

```bash
### (after updating .gfarm_shared_key)
cp ~/.gfarm_shared_key GFARM_CONF_USER_DIR/gfarm_shared_key
make copy-gfarm_shared_key
make occ-maintenancemode-off
```

To copy the GSI user proxy certificate into the container:

```bash
### (after executing grid-proxy-init or myproxy-logon on host OS)
cp /tmp/x509up_u${UID} GFARM_CONF_USER_DIR/user_proxy_cert
make copy-gsi_user_proxy
make occ-maintenancemode-off
```

To run grid-proxy-init in the container:

```bash
make grid-proxy-init-force
make occ-maintenancemode-off
```

To run myproxy-logon in the container:

```bash
make myproxy-logon-force
make occ-maintenancemode-off
```

## Backup and Restore

Two types of backup are available:

- LOCAL-BACKUP (backup to a local file)
  - It is a manual backup.
  - It backs up `config.env` and `secrets/*`.
  - It backs up the Docker volumes listed by `make volume-list`, which include
    the data, the database, the Nextcloud files, the certificates and the logs
    (/var/log of the nextcloud container).

- GFARM-BACKUP (backup to files on the Gfarm file system)
  - It is available only when NEXTCLOUD_GFARM_USE_GFARM_FOR_DATADIR=1.
  - It runs periodically and automatically.
  - It backs up the database, the Nextcloud system files and the version file.
  - It does not back up `data/` on Gfarm; protect the Gfarm data directory
    separately.
  - It does not back up the certificates, /var/log of the nextcloud container,
    or other logs.
  - It does not back up `config.env` or `secrets/*`.

While a backup is in progress, Nextcloud enters maintenance mode and becomes
unavailable to users.

### Backup by LOCAL-BACKUP

- run `mkdir <OUTPUT_DIRECTORY>`
- run `./volume-backup.sh <OUTPUT_DIRECTORY>`

`<OUTPUT_DIRECTORY>/nextcloud-gfarm-backup-YYYYmmdd-HHMM.tar` is created.

### Restore from LOCAL-BACKUP

- run `make down-REMOVE_VOLUMES_ALL` if needed.
  - WARNING: All local data including the database is removed.
- remove `./secrets/*` files and `config.env` if needed.
- run `./volume-restore.sh <INPUT_FILE>`
- If the nextcloud container cannot start because of a version mismatch after
  the restore:
  - set `NEXTCLOUD_UPDATE=0` in `config.env`, and run `make reborn`.  The
    install and update script of the official Nextcloud image, which checks the
    version, is skipped.
  - after that, set `NEXTCLOUD_UPDATE=1` (default) in `config.env` again.
    Otherwise Nextcloud is not updated when `NEXTCLOUD_VERSION` is increased.

### Backup by GFARM-BACKUP

The Nextcloud database is backed up to the Gfarm file system
automatically at the time specified by NEXTCLOUD_BACKUP_TIME.

To back up the Nextcloud database manually:

- run `make backup`

To back up the configuration files:

- copy `./secrets/*` files and `config.env` to a safe place.

NOTE: `./secrets/nextcloud_admin_password` is also used to encrypt the backup
data, so the same password is required to restore it.  GFARM-BACKUP does not
back up `./secrets/nextcloud_admin_password`; keep a copy of it by yourself.

### Restore from GFARM-BACKUP

Even if the Nextcloud database is broken or lost, you can restore it from the
backup:

- run `make down-REMOVE_VOLUMES_ALL` if needed.
  - WARNING: All local data including the database is removed.
- place the certificate files, `./secrets/*` files and `config.env` manually.
- run `make reborn`

## Upgrade to a newer Nextcloud

- create a backup (see the [Backup and Restore](#backup-and-restore) section)
- edit `config.env`
  - increase `NEXTCLOUD_VERSION` by exactly 1 from the current major version
    - to show the current version, run `make show-nextcloud-version`
- run `make reborn`

SEE ALSO:
<https://github.com/nextcloud/docker/blob/master/README.md#update-to-a-newer-version>

It is only possible to upgrade one major version at a time.
For example, to upgrade from version 22 to 24, you
need to upgrade to 23 first, and then to 24.

NOTE: Downgrade is not supported.  `NEXTCLOUD_VERSION` cannot be
lower than the version of the existing data.
For example, if the following error occurs, the version of the data
is 23, so set `NEXTCLOUD_VERSION=23` in `config.env`.

```text
nextcloud_1  | Can't start Nextcloud because the version of the data (23.0.1.2) is higher than the docker image version (22.2.5.1) and downgrading is not supported. Are you sure you have pulled the newest image version?
nextcloud-gfarm_nextcloud_1 exited with code 1
```

NOTE: If the upgrade fails, set NEXTCLOUD_VERSION back to the original
version, and restore from the backup (see the
[Backup and Restore](#backup-and-restore) section).

NOTE: During the upgrade, the log may show that the app "External Storage:
Gfarm" was disabled because it is incompatible.  This is because the app is
updated after the upgrade of Nextcloud; the app is enabled again automatically.

## Upgrade notes (from 2.2.1 or earlier)

Some existing external storages may stop working after the upgrade
because of the following security changes.  Check them before
upgrading.

- "XOAUTH2+jwt-agent" storages
  - The jwt-server URL is chosen by the administrator.  Set
    `JWT_SERVER_URLS` in `config.env`.  If it is empty (default),
    "XOAUTH2+jwt-agent" is disabled and is not shown, and existing
    storages using it can be neither mounted nor edited.
  - The URL specified in each storage must be one of `JWT_SERVER_URLS`
    (or empty for the first one).
  - The number of "XOAUTH2+jwt-agent" personal storages per user is
    limited by `JWT_AGENT_MAX_PER_USER` (default: 5).
- "Insecure connection" storages
  - Allowed only when `GFARM_ALLOW_INSECURE_CONN=1` is set in
    `config.env` (required for Gfarm 2.7 servers without TLS).
    Otherwise existing storages with "Insecure connection" cannot be
    mounted, and they are unmounted automatically.
- "Gfarm directory"
  - Must be an absolute path (starting with `/`) without `,` or `\`.
  - Storages with other directories cannot be mounted.  Changing the
    "Gfarm directory" of a storage changes its storage ID, so the file
    cache and the shares (including public links) of the storage are
    lost.  Create the shares again after changing it.
- Mountpoints
  - Mountpoint names in the container are changed (keyed hash), so all
    Gfarm storages are mounted again under the new names after the
    upgrade.  The file cache and the shares are not affected.
- gfarm2fs runs multithreaded (`-s` is not specified).
- Mounting a Gfarm storage times out after `GFARM_MOUNT_TIMEOUT` seconds
  (default: 60).  Set it shorter than the timeout of the reverse proxy.

## Warnings displayed on /settings/admin/overview

Follow the instructions in the warnings.
For example, when the following warning is displayed:

```text
The database is missing some indexes. Due to the fact that adding indexes on big tables could take some time they were not added automatically. By running "occ db:add-missing-indices" those missing indexes could be added manually while the instance keeps running. Once the indexes are added queries to those tables are usually much faster.
Missing index "preferences_app_key" in table "oc_preferences".
```

- run `make shell`
- run `html/occ db:add-missing-indices` in the shell

## Change DB password

This is available only when NEXTCLOUD_GFARM_USE_GFARM_FOR_DATADIR=1,
since the local database is removed and restored from GFARM-BACKUP.

- run `make backup`
- run `make down-REMOVE_VOLUMES`
  - The local database is removed together with the old password.
- edit `./secrets/db_password`
- run `make reborn`
  - The new password is set for the root user of MariaDB in the mariadb
    container, and for the nextcloud user of MariaDB in the nextcloud container.

NOTE: The root user and the nextcloud user of MariaDB have the same password.

NOTE: Nextcloud does not seem to have official instructions to change the
database password, so Nextcloud-Gfarm changes it in
`./nextcloud/entrypoint0.sh`.

## Reset Nextcloud admin password

- run `make resetpassword-admin`
- input a new password.
  - `./secrets/nextcloud_admin_password` will be updated.
  - The password in the DB will also be updated.
- run `make reborn` to pass the new password file to the container.
- run `make backup` to encrypt the backup data with the new password.
  - only when NEXTCLOUD_GFARM_USE_GFARM_FOR_DATADIR=1

SEE ALSO:

<https://docs.nextcloud.com/server/latest/admin_manual/configuration_user/reset_admin_password.html>
