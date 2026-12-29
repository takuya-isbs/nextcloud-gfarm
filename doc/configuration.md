# Configuration file (config.env)

This is a part of the documents of [Nextcloud-Gfarm](../README.md).

The values in `config.env` can be overridden by environment variables.  For
details, see [Ways to set environment variables in
Compose](https://docs.docker.com/compose/environment-variables/set-environment-variables/).

## Configuration format

```text
KEY=VALUE
```

For details of Nextcloud parameters, please refer to
[nextcloud/docker](https://hub.docker.com/_/nextcloud/).

## Mandatory parameters

- NEXTCLOUD_VERSION: Nextcloud version
- SERVER_NAME: server name for this Nextcloud
- PROTOCOL: https or http
- GFARM_CONF_DIR: directory on the host OS that contains the following file
  - gfarm2.conf: Gfarm configuration file
- NEXTCLOUD_GFARM_USE_GFARM_FOR_DATADIR: use a Gfarm directory as the system
  data directory of Nextcloud instead of a local volume (1: enable, 0: disable)

## Required parameters when using http

- PROTOCOL: must be `http`
- HTTP_PORT: http port

## Required parameters when using https

- PROTOCOL: must be `https`
- HTTP_PORT: http port (redirected to the https port)
- HTTPS_PORT: https port

## Gfarm parameters

The default values are specified in `docker-compose.yml`.

- MYPROXY_SERVER: myproxy server (hostname:port) (optional)
- GFARM_ALLOW_INSECURE_CONN: allow "Insecure connection" (only the
  authentication is protected; data is sent in plaintext) (0: deny (default), 1:
  allow; required for Gfarm 2.7 servers without TLS)
- GSI_CERTIFICATES_DIR: directory on the host OS that contains the CA files
  (certificates of the trusted certificate authorities) for GSI
- TLS_CERTIFICATES_DIR: directory on the host OS that contains the CA files for
  TLS (for Gfarm 2.8 or later)
- GSI_PROXY_HOURS: lifetime in hours of the proxy certificate created by
  grid-proxy-init or myproxy-logon
- XOAUTH2_USER_CLAIM: xoauth2_user_claim for sasl.xoauth2 authentication
- JWT_SERVER_URLS: comma-separated list of jwt-server URLs allowed for
  "XOAUTH2+jwt-agent" (the first one is the default). If empty,
  "XOAUTH2+jwt-agent" is disabled and not shown. Users cannot specify other
  URLs.
- JWT_AGENT_MAX_PER_USER: maximum number of "XOAUTH2+jwt-agent" personal
  storages (jwt-agent processes) per Nextcloud user (default: 5, 0: unlimited)
- GFARM_MOUNT_TIMEOUT: timeout in seconds of each command to mount a Gfarm
  storage: gfarm-mount, jwt-agent, myproxy-logon and `gfstatus -S` (default: 60,
  0: no timeout).  When a Gfarm server or a jwt-server does not respond, the
  request fails with "storage not available" instead of hanging.  The first
  access (logon and mount) may take up to about three times this value, so it
  should be shorter than one third of the timeout of the reverse proxy.

## Gfarm parameters only when NEXTCLOUD_GFARM_USE_GFARM_FOR_DATADIR=1

- GFARM_USER: Gfarm user name to access GFARM_DATA_PATH and GFARM_BACKUP_PATH
- GFARM_DATA_PATH: Gfarm directory for the data
  - NOTE: Do not share GFARM_DATA_PATH with other Nextcloud-Gfarm instances.
- GFARM_BACKUP_PATH: Gfarm directory for the backup
  - NOTE: Do not share GFARM_BACKUP_PATH with other Nextcloud-Gfarm instances.
- MYPROXY_USER: user name for the myproxy server (optional)
- GSI_USER_DIR: path to `~/.globus` on the host OS
- GFARM_CONF_USER_DIR: directory on the host OS that contains the following
  files (create a dedicated directory, and copy the files to it)
  - `gfarm2rc` (optional) (copy from `~/.gfarm2rc`)
  - `gfarm_shared_key` (optional) (copy from `~/.gfarm_shared_key`)
  - `user_proxy_cert` (optional) (copy from `/tmp/x509up_u<UID>`)

## Optional parameters

The default values are specified in `docker-compose.yml`.

- NEXTCLOUD_GFARM_UPLOAD_LIMIT: upload size limit in bytes (0: unlimited
  (default), e.g. 1073741824)
  - 0 is not recommended.
  - Determine the limit, and announce it to the users.
  - When the limit is exceeded, the error "An unknown error has occurred" is
    displayed (HTTP status code 413).
- NEXTCLOUD_GFARM_DEBUG: debug mode (0: disable (default), 1: enable)
  - Debug logs may include unmasked mountpoint names.  Do not enable it in
    production.
- http_proxy: http_proxy environment variable
- https_proxy: https_proxy environment variable
- no_proxy: comma-separated list of host names that should not go through the
  proxy
- HTTP_ACCESS_LOG: access log (1: enable)
- TZ: TZ environment variable
- NEXTCLOUD_UPDATE: run the install and update script of the official Nextcloud
  image when the container starts (1: enable (default), 0: disable).  Set 0 only
  temporarily, when the container cannot start because of a version mismatch
  after a restore.
- NEXTCLOUD_FILES_SCAN_TIME: file scan time (crontab format)
- NEXTCLOUD_BACKUP_TIME: backup time (crontab format)
- NEXTCLOUD_TRUSTED_DOMAINS: Nextcloud parameter
- NEXTCLOUD_DEFAULT_PHONE_REGION: Nextcloud parameter
- GFARM_CHECK_ONLINE_TIME: time to check whether Gfarm is accessible (crontab
  format)
- GFARM_CREDENTIAL_EXPIRATION_THRESHOLD: minimum remaining lifetime of the Gfarm
  credential in seconds
- GFARM_ATTR_CACHE_TIMEOUT: gfs_stat_timeout for gfarm2fs
- GFARM2FS_LOGLEVEL: loglevel for gfarm2fs
- FUSE_ENTRY_TIMEOUT: entry_timeout for gfarm2fs
- FUSE_NEGATIVE_TIMEOUT: negative_timeout for gfarm2fs
- FUSE_ATTR_TIMEOUT: attr_timeout for gfarm2fs
- TRUSTED_PROXIES: reverse proxy parameter for Nextcloud
  - default: revproxy container IP address
- OVERWRITEHOST: reverse proxy parameter for Nextcloud
- OVERWRITEPROTOCOL: reverse proxy parameter for Nextcloud
- OVERWRITEWEBROOT: reverse proxy parameter for Nextcloud
- OVERWRITECONDADDR: reverse proxy parameter for Nextcloud
- NETWORK1_NAME, NETWORK2_NAME: names of the Docker networks (default:
  nextcloud-gfarm_internal, nextcloud-gfarm_revproxy)
  - Set different names when running two or more Nextcloud-Gfarm instances on
    the same host.  Otherwise the instances share the networks, and the host
    names `mariadb` and `redis` may resolve to the containers of another
    instance.
- NETWORK1_SUBNET, NETWORK2_SUBNET: subnets of the Docker networks (default:
  10.123.101.0/24, 10.123.102.0/24)
  - Set different subnets when running two or more Nextcloud-Gfarm instances on
    the same host, or when they overlap with another Docker network.  Otherwise
    the networks cannot be created ("Pool overlaps with other one on this
    address space").

## Parameters for the login using Keycloak

See [Using Keycloak to login](keycloak.md) for OIDC_LOGIN_ENABLE,
OIDC_LOGIN_URL, OIDC_LOGIN_CLIENT_ID, OIDC_LOGIN_CLIENT_SECRET,
OIDC_LOGIN_LOGOUT_URL and OIDC_LOGIN_DEFAULT_QUOTA.

## Running two or more instances on the same host

Each instance needs its own copy of this directory (`config.env`, `secrets` and
`docker-compose.override.yml`), and the following settings must be different
from those of the other instances:

- the Docker Compose project name, which is the prefix of the container and
  volume names: run `make` with `COMPOSE_PROJECT_NAME=<name>` (default:
  nextcloud-gfarm)
- the image name of the nextcloud service (`nextcloud-gfarm:local` in
  `docker-compose.yml`): set `image:` of the nextcloud service in
  `docker-compose.override.yml`.  Otherwise `make build` (and `make reborn`) of
  an instance replaces the image of the other instances.
- SERVER_NAME: set the public hostname (and certificate filename
  `${SERVER_NAME}.crt` / `.key`) for each instance.
- HTTP_PORT, HTTPS_PORT
- NETWORK1_NAME, NETWORK2_NAME, NETWORK1_SUBNET, NETWORK2_SUBNET
