# Nextcloud-Gfarm

## Overview

- Nextcloud-Gfarm is a Nextcloud container that uses the Gfarm file system as
  storage.
  - It extends the official Nextcloud container image.
  - The version of the base Nextcloud container can be upgraded.
- It includes an external storage app for Gfarm, with which Nextcloud users
  access the Gfarm file system.
- (Optional) The Gfarm file system can also be used as the system data directory
  of Nextcloud with NEXTCLOUD_GFARM_USE_GFARM_FOR_DATADIR=1.
  - A single Gfarm system user is used for all Nextcloud users.
  - The system files and the database are backed up to Gfarm automatically.
    - The database backup file is encrypted.
  - They are restored from Gfarm automatically when the local data (Docker
    volumes) is empty.
  - Some operations may be slow.
- A reverse proxy is required in front of Nextcloud when using HTTPS.
  - An example of the Docker Compose configuration file for HTTPS is included.

For other details, please refer to [nextcloud (DOCKER OFFICIAL
IMAGE)](https://github.com/docker-library/docs/blob/master/nextcloud/README.md).

## Security Considerations

- Gfarm users' credentials (shared keys or passwords) are stored in Nextcloud's
  database.
  - Shared keys or passwords are encrypted with a random secret key in the
    Nextcloud configuration file.
- Within the Nextcloud container, a local user (www-data) accesses Gfarm
  mountpoints on behalf of Gfarm users.
- Nextcloud-Gfarm administrators can access Gfarm users' credentials and mounted
  files within the Nextcloud container.
- Once a Gfarm file has been accessed, the filename is stored in Nextcloud's
  database.
  - The file contents are not stored in Nextcloud's database.
- Users who are allowed to mount external storages
  (`Allow people to mount external storage`, or
  `Allow users to mount external storage` in older versions of Nextcloud) can
  mount Gfarm directories with their own credentials.
- Do not enable `localstorage.allowsymlinks` in the Nextcloud configuration.
  - Gfarm storages are mounted in the container, and users can create symbolic
    links in Gfarm (e.g. with `gfln`).  With this option, such a link can make
    files outside the storage readable through Nextcloud, such as the Nextcloud
    configuration file (database password and secret) and the files of other
    users' Gfarm storages.
  - It is disabled by default.
- Users cannot specify the servers to connect to.  The Gfarm servers are
  specified by the administrator (gfarm2.conf), and the jwt-server URLs are
  limited to JWT_SERVER_URLS.
- For additional Nextcloud information, please refer to the official Nextcloud
  pages.

## Requirements

- [Docker Engine and Docker Compose v2](https://docs.docker.com/engine/install/)
  - Docker Desktop is not required.
- Gfarm configuration file (gfarm2.conf)
  - Gfarm does not need to be installed on the host OS.
- GNU make
- `/bin/bash`
- openssl command
- curl command
- FUSE (`/dev/fuse`) on the host OS
  - gfarm2fs runs in the Nextcloud container.
  - If the host OS has the AppArmor profile of fusermount3
    (e.g. Ubuntu 26.04), additional rules are required.  See
    [AppArmor on the host OS](doc/apparmor.md).

Optional requirements:

- CA certificate files (e.g. /etc/grid-security/certificates)

Optional requirements in case of NEXTCLOUD_GFARM_USE_GFARM_FOR_DATADIR=1:

- Gfarm user configuration (~/.gfarm2rc)
- Gfarm shared key (~/.gfarm_shared_key)
- GSI user key (~/.globus/usercert.pem + ~/.globus/userkey.pem + passphrase)
- GSI user proxy certificate (`/tmp/x509up_u<UID>`)
- GSI myproxy server (hostname + password)

## Target Versions

- Nextcloud 23 to 35
- Gfarm 2.7.21 or later
- Gfarm 2.8.x

## Supported architectures

- amd64 (x86_64)
- arm64 (aarch64)

## Supported Gfarm authentication methods

- For external storage
  - GSI + myproxy-logon
  - XOAUTH2 + jwt-agent (for Gfarm 2.8 or later, requires JWT_SERVER_URLS)
  - Gfarm shared key

- For system data directory (NEXTCLOUD_GFARM_USE_GFARM_FOR_DATADIR=1)
  - Gfarm shared key
    - TLS connection (for Gfarm 2.8 or later)
  - GSI, myproxy-logon
  - GSI, X.509 private key
  - GSI, X.509 proxy

## Quick start

1. Install [Docker Engine and Docker Compose
   v2](https://docs.docker.com/engine/install/).
2. Run `make init` to create `config.env`
   (or run `make init-hpci` for the HPCI shared storage).
   - Input a password for the Nextcloud administrator (`admin`).
     - It is the login password of `admin`, and is also used to encrypt and
       decrypt the backup.
     - It is stored in `./secrets/nextcloud_admin_password`.
   - The password file for MariaDB, `./secrets/db_password`, is generated
     automatically.
   - (Not recommended, slow) To use a Gfarm directory as the system data
     directory of Nextcloud, specify NEXTCLOUD_GFARM_USE_GFARM_FOR_DATADIR=1.
   - A symlink `docker-compose.override.yml` is created automatically.
     - It links to `docker-compose.override.yml.https` when PROTOCOL=https.
     - It links to `docker-compose.override.yml.http` when PROTOCOL=http.
3. Edit `config.env` if necessary (see [Configuration
   file](doc/configuration.md)).
4. Prepare the files for your environment.
   - Copy gfarm2.conf to GFARM_CONF_DIR.
   - Copy the CA files to GSI_CERTIFICATES_DIR.
5. Check `docker-compose.override.yml`, and edit it if necessary.
   - It is a symlink.  To edit it, remove the symlink and copy the template
     (`docker-compose.override.yml.https` or `.http`) to
     `docker-compose.override.yml` first.
6. Run `make check-config` to check the configuration.
7. When using HTTPS, run `make selfsigned-cert-generate` to generate a
   self-signed certificate.
   - This is for testing purposes only.  Use a proper server certificate in
     production (see step 9).
8. Run `make reborn` to create and start the containers.
   - If the containers exist, they are recreated.
   - Persistent data (the database, the configuration files, etc.) is not
     removed.
   - WARNING: `make reborn` (and `make down`) also runs
     `docker system prune -f`, which removes all stopped containers, unused
     networks, dangling images and the build cache on the host, including those
     of other projects.
   - When NEXTCLOUD_GFARM_USE_GFARM_FOR_DATADIR=1, you need to input the
     password of myproxy-logon or grid-proxy-init for the Gfarm system user
     unless you use the shared key authentication.
9. When not using a self-signed certificate, install the certificate files for
   HTTPS in one of the following ways.
   - NOTE: The HTTPS port is disabled when the certificate files do not exist.
   - Copy the following files to the `/etc/nginx/certs` volume of the reverse
     proxy container:
     - ${SERVER_NAME}.key (SSL_KEY)
     - ${SERVER_NAME}.csr (SSL_CSR)
     - ${SERVER_NAME}.crt (SSL_CERT)

     ```bash
     sudo docker cp <filename> nextcloud-gfarm-revproxy-1:/etc/nginx/certs/<filename>
     ```

   - Or write your own docker-compose.override.yml, for example, to use a Let's
     Encrypt certificate by acme-companion for nginx-proxy:
     - <https://github.com/nginx-proxy/acme-companion>
     - <https://github.com/nginx-proxy/acme-companion/blob/main/docs/Docker-Compose.md>
     - <https://github.com/nextcloud/docker/blob/master/.examples/docker-compose/with-nginx-proxy/mariadb/fpm/docker-compose.yml>
   - Run `make restart@revproxy` whenever the certificate files are updated.
10. Open the URL in a web browser.
    - example: `https://<hostname>/`
    - example: `https://<hostname>:<port>/`
11. Log in.
    - username: `admin`
    - password: the content of `./secrets/nextcloud_admin_password`
12. Open Administration settings -> External storage.
    The following names are those of Nextcloud 35.  The names in
    older versions are shown in parentheses.
    - To allow users to mount Gfarm by themselves, enable
      `Allow people to mount external storage`
      (`Allow users to mount external storage`) and select `Gfarm`.
    - To mount a Gfarm directory:
      - Press `Add storage`, and input the folder name.
      - Select `Gfarm` in `External storage`.
      - Select the authentication type in `Authentication`.
      - Specify the parameters in `Storage configuration`.
        - The Gfarm directory must be an absolute path without `,` or `\` (e.g.
          `/home/user1`).
      - Select users or groups in `Restrict to` (`Available for`) to limit who
        can use the storage (Administration settings only).
      - Press `Create` to check and save the configuration (in older versions,
        press the check mark button at the right end of the row).

## HTTPS (SSL/TLS) and Certificates and Reverse proxy

Please refer to [Make your Nextcloud available from the
internet](https://github.com/nextcloud/docker/blob/master/README.md#make-your-nextcloud-available-from-the-internet).

`docker-compose.override.yml.https` is an example that sets up a
reverse proxy (nginx-proxy) with a self-signed certificate.

You can use another reverse proxy by writing your own
`docker-compose.override.yml`.

## Documents

- [Configuration file (config.env)](doc/configuration.md): the
  parameters, and how to run two or more instances on the same host
- [Operation](doc/operation.md): stop and start, logging, backup and
  restore, upgrade of Nextcloud (including the upgrade notes from
  2.2.1 or earlier), and passwords
- [AppArmor on the host OS](doc/apparmor.md): required on a host OS
  that has the AppArmor profile of fusermount3 (e.g. Ubuntu 26.04)
- [Using Keycloak to login](doc/keycloak.md)
- [For developers](doc/development.md): tests and release procedure
- [Release notes](RELNOTES.md)
