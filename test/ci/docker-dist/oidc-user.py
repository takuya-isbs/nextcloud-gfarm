#!/usr/bin/env python3
"""Create or delete a test user of Keycloak in docker/dist of Gfarm.

Runs in the gfarm-setup-keycloak image (see test/ci/docker-dist/setup.sh).

usage: oidc-user.py create|delete

create: (re)create the user, log in to the jwt-server as a web browser
does, and write the passphrase for jwt-agent to $OUT_DIR/passphrase.
/init_jwt of the jwt-server is not used, because it can be used only once.

A dedicated user is used, because generating a passphrase invalidates the
previous one of the same user (e.g. jwt-agent running on gfarm-c1).
"""

import html
import os
import re
import secrets
import sys
import time
import urllib.parse

import msgspec
import requests
from keycloak import KeycloakAdmin

KEYCLOAK_CONFIG = "/setup-keycloak/keycloak-config.yaml"
USER = os.environ["TEST_USER"]
JWT_SERVER_URL = os.environ["JWT_SERVER_URL"].rstrip("/")
TIMEOUT = 60
STARTUP_TIMEOUT = 300


def keycloak_admin() -> KeycloakAdmin:
    with open(KEYCLOAK_CONFIG, "rb") as f:
        conf = msgspec.yaml.decode(f.read())
    return KeycloakAdmin(
        server_url=conf["keycloak_url"],
        username=conf["admin_username"],
        password=conf["admin_password"],
        realm_name=conf["realm"],
        user_realm_name=conf["realm_master"],
        verify=True,
    )


def delete_user(admin: KeycloakAdmin) -> None:
    user_id = admin.get_user_id(USER)
    if user_id:
        admin.delete_user(user_id)


def create_user(admin: KeycloakAdmin, password: str) -> None:
    admin.create_user({
        "username": USER,
        "enabled": True,
        "email": f"{USER}@example.org",
        "emailVerified": True,
        "firstName": "Nextcloud",
        "lastName": "Test",
        # the claim used as the user name by Gfarm (xoauth2_user_claim)
        "attributes": {"hpci.id": USER},
        "credentials": [
            {"type": "password", "value": password, "temporary": False}
        ],
    })


def search(pattern: str, text: str, what: str) -> str:
    m = re.search(pattern, text, re.DOTALL)
    if m is None:
        sys.exit(f"{what} not found")
    return html.unescape(m.group(1))


def open_login_page(s: requests.Session) -> requests.Response:
    # The front server returns an error until the back server starts.
    deadline = time.monotonic() + STARTUP_TIMEOUT
    while True:
        try:
            r = s.get(JWT_SERVER_URL + "/", timeout=TIMEOUT)
            r.raise_for_status()
            return r
        except requests.RequestException:
            if time.monotonic() >= deadline:
                raise
        time.sleep(2)


def get_passphrase(password: str) -> str:
    s = requests.Session()
    r = open_login_page(s)
    action = search(r'<form[^>]*id="kc-form-login"[^>]*action="([^"]*)"',
                    r.text, "login form of Keycloak")
    r = s.post(action, data={"username": USER, "password": password},
               timeout=TIMEOUT)
    r.raise_for_status()
    if not r.url.startswith(JWT_SERVER_URL + "/"):
        sys.exit("login to Keycloak failed")
    csrf = re.search(r'<input[^>]*name="(_csrf)"[^>]*value="([^"]*)"', r.text)
    if csrf is None:
        sys.exit("form of the jwt-server not found")
    r = s.post(urllib.parse.urljoin(r.url, "passphrase"),
               data={csrf.group(1): html.unescape(csrf.group(2))},
               timeout=TIMEOUT)
    r.raise_for_status()
    return search(r'id="passphrase"[^>]*>\s*([^<\s]+)', r.text, "passphrase")


def write_secret(path: str, value: str) -> None:
    if os.path.exists(path):
        os.unlink(path)
    fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
    with os.fdopen(fd, "w") as f:
        f.write(value + "\n")
    os.chown(path, int(os.environ["OUT_UID"]), int(os.environ["OUT_GID"]))


def main() -> None:
    command = sys.argv[1] if len(sys.argv) == 2 else ""
    if command not in ("create", "delete"):
        sys.exit(__doc__)
    admin = keycloak_admin()
    delete_user(admin)
    if command == "create":
        password = secrets.token_urlsafe(24)
        create_user(admin, password)
        write_secret(os.path.join(os.environ["OUT_DIR"], "passphrase"),
                     get_passphrase(password))
    print(f"{command}: {USER}")


main()
