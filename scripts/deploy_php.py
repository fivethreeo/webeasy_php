#!/usr/bin/env python3
"""Loopback-only deploy tool for the shared PHP site."""

import argparse
from base64 import b64encode
import hashlib
import hmac
from html import escape
from http.server import BaseHTTPRequestHandler, HTTPServer
import io
import json
import os
from pathlib import Path
import re
import secrets
import shlex
import shutil
import subprocess
import sys
import tarfile
import tempfile
import time
from urllib.parse import parse_qs, urlsplit


ROOT = Path(__file__).resolve().parents[1]
IAM_PATH = "/webeasy-backup/"
TAG = "webeasy-deployment"
POLICY_NAME = "write-backups"
CSS = ROOT / "website/src/everylayout"
DEFAULT_PROJECT = "webeasy_php"


class DeployError(Exception):
    pass


def checked(value, pattern, label):
    if not re.fullmatch(pattern, value, re.ASCII):
        raise DeployError(f"Invalid {label}.")
    return value


def target_file(project):
    config = Path(os.environ.get("XDG_CONFIG_HOME") or Path.home() / ".config")
    return config / "webeasy-php" / "projects" / f"{project}.json"


def load_target(project):
    try:
        values = json.loads(target_file(project).read_text())
        return Remote(values["host"], values["path"])
    except FileNotFoundError:
        return None
    except (OSError, ValueError, KeyError, TypeError, DeployError):
        raise DeployError("Could not read this project's saved SSH target. Save it again in the web UI.") from None


def save_target(project, remote):
    save_settings(target_file(project), {"host": remote.host, "path": remote.path}, "SSH target")


def save_settings(path, settings, label):
    temp = None
    try:
        path.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
        with tempfile.NamedTemporaryFile(mode="w", dir=path.parent, delete=False) as output:
            temp = Path(output.name)
            json.dump(settings, output)
        temp.replace(path)
    except OSError:
        raise DeployError(f"Could not save this project's {label} locally.") from None
    finally:
        if temp is not None:
            temp.unlink(missing_ok=True)


def database_file(project):
    return target_file(project).with_suffix(".db.json")


def database_settings(dsn, user, password):
    if dsn == "sqlite":
        return {"dsn": dsn, "user": "", "password": ""}
    driver, _, options = dsn.partition(":")
    if driver not in ("mysql", "pgsql") or not re.fullmatch(
        r"(?:[a-z_]+=[A-Za-z0-9_./:\[\]-]+;)*[a-z_]+=[A-Za-z0-9_./:\[\]-]+;?", options
    ):
        raise DeployError("Enter sqlite or a mysql:/pgsql: PDO DSN without credentials.")
    allowed = {"host", "port", "dbname"} | ({"charset", "unix_socket"} if driver == "mysql" else {"sslmode"})
    keys = [part.split("=", 1)[0] for part in options.rstrip(";").split(";")]
    if not set(keys) <= allowed or "dbname" not in keys or len(keys) != len(set(keys)):
        raise DeployError("The PDO DSN must name a database and must not contain credentials.")
    if not user:
        raise DeployError("Enter a database username.")
    if "\0" in user or "\0" in password:
        raise DeployError("Database credentials must not contain NUL bytes.")
    return {"dsn": dsn, "user": user, "password": password}


def load_database(project):
    try:
        settings = json.loads(database_file(project).read_text())
        values = [settings[key] for key in ("dsn", "user", "password")]
        if not all(isinstance(value, str) for value in values):
            raise ValueError()
        return database_settings(*values)
    except FileNotFoundError:
        return None
    except (OSError, ValueError, KeyError, TypeError, DeployError):
        raise DeployError("Could not read this project's database settings. Save them again.") from None


def configure_database(project, dsn, user, password):
    if password is None:
        try:
            old = load_database(project)
        except DeployError:
            old = None
        password = old["password"] if old and (old["dsn"], old["user"]) == (dsn, user) else ""
    settings = database_settings(dsn, user, password)
    save_settings(database_file(project), settings, "database settings")
    return settings


def contact_settings(email, privacy):
    if email and not re.fullmatch(r"[A-Za-z0-9_+-]+(?:\.[A-Za-z0-9_+-]+)*@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+", email):
        raise DeployError("Enter a valid public support email.")
    if privacy:
        try:
            url = urlsplit(privacy)
            if (url.scheme != "https" or not url.hostname or url.username is not None
                    or re.search(r"[\s\\\x00-\x1f\x7f]", privacy)):
                raise ValueError()
        except ValueError:
            raise DeployError("Enter a public HTTPS privacy policy URL.") from None
    return {"support-email": email, "privacy-url": privacy}


def contact_file(project):
    return target_file(project).with_suffix(".contact.json")


def load_contact(project):
    try:
        saved = json.loads(contact_file(project).read_text())
        return contact_settings(saved["support-email"], saved["privacy-url"])
    except FileNotFoundError:
        return None
    except (OSError, ValueError, KeyError, TypeError, DeployError):
        raise DeployError("Could not read this project's contact details. Save them again.") from None


def deploy_target(remote, database=None, contact=None):
    with tempfile.TemporaryFile() as archive:
        if contact is not None:
            package(archive, database, contact)
        elif database is None:
            package(archive)
        else:
            package(archive, database)
        remote.deploy(archive)
    return (f"Deployed. API HTTPS document root: {remote.path}/current/api/public."
            f" Static website document root after the first Save: {remote.path}/site/current."
            " Backup settings were not changed.")


def customization_payload(directory):
    result = {"templates": {}, "assets": {}}
    total = 0
    for folder, group, limit in (("webeasy_templates", "templates", 256 * 1024), ("assets", "assets", 16 * 1024 * 1024)):
        root = directory / folder
        if root.is_symlink() or not root.is_dir():
            raise DeployError(f"Include a real {folder}/ directory (it may be empty).")
        try:
            for file in sorted(root.rglob("*")):
                path = file.relative_to(directory).as_posix()
                if file.is_symlink():
                    raise DeployError(f"Symbolic links are not allowed: {path}")
                if file.is_dir():
                    continue
                if not file.is_file() or len(result[group]) >= 1024:
                    raise DeployError(f"Invalid file or too many customization files: {path}")
                with file.open("rb") as source:
                    data = source.read(limit + 1)
                if len(data) > limit:
                    raise DeployError(f"Customization file is too large: {path}")
                total += len(data)
                if total > 72 * 1024 * 1024:
                    raise DeployError("Customization files are too large in total.")
                result[group][path] = data.decode() if group == "templates" else b64encode(data).decode("ascii")
        except (OSError, UnicodeError):
            raise DeployError(f"Could not read {folder}/. Templates must be UTF-8.") from None
    payload = json.dumps(result, ensure_ascii=False).encode()
    if len(payload) > 96 * 1024 * 1024:
        raise DeployError("The customization payload is too large.")
    return payload


def package(output, database=None, contact=None):
    files = (
        "api/Application.php", "api/Publication.php", "api/Store.php", "api/manage.php", "api/backup-s3.php",
        "api/public/index.php", "shared/storage.sql", "shared/starter-site",
        "dist/renderer/webeasy", "apps/ios/Resources/Website/catalog.json",
        *(f"apps/ios/Resources/Website/assets/{name}" for name in ("site.css", "site.js", "logo.svg", "coast.svg")),
    )
    if not all((ROOT / name).exists() for name in files):
        raise DeployError("Build the PHP renderer and package the website assets before deploying.")
    with tarfile.open(fileobj=output, mode="w:gz") as archive:
        for name in files:
            archive.add(ROOT / name, arcname=name)
        for name, settings in (("database", database), ("contact", contact)):
            if settings is None:
                continue
            data = json.dumps(settings).encode()
            entry = tarfile.TarInfo(f"api/{name}.json")
            entry.mode, entry.size = 0o600, len(data)
            archive.addfile(entry, io.BytesIO(data))
    output.seek(0)


def run(args, *, stdin=None, data=None, env=None):
    try:
        return subprocess.run(args, stdin=stdin, input=data, capture_output=True, env=env,
                              timeout=180, check=False)
    except (OSError, subprocess.TimeoutExpired):
        raise DeployError(f"{args[0]} could not be started or timed out.") from None


class Remote:
    def __init__(self, host, path):
        self.host = checked(host, r"(?:[A-Za-z0-9_][A-Za-z0-9_.-]*@)?[A-Za-z0-9][A-Za-z0-9_.-]*", "SSH user/host")
        self.path = checked(path, r"(?:/[A-Za-z0-9_][A-Za-z0-9_.-]*){2,}", "absolute deployment path")

    def execute(self, script, *, stdin=None, data=None):
        command = shlex.quote(f"set -eu\numask 077\nroot={self.path}\n{script}")
        result = run(["ssh", "-T", "-o", "BatchMode=yes", "-o", "StrictHostKeyChecking=yes",
                      "-o", "ConnectTimeout=15", "--", self.host, f"sh -c {command}"],
                     stdin=stdin, data=data)
        if result.returncode:
            detail = {
                21: "The server needs PHP CLI with the configured PDO driver, and tar.",
                22: "The bundled renderer cannot run on the server. Build it for the target architecture and libc.",
                23: "Database initialization failed. Check PHP's PDO driver and the private runtime.env settings.",
                24: "The server needs AWS CLI v2 on its SSH PATH.",
                25: "The SSH account cannot read or install its crontab.",
                26: "The SSH deployment directory is busy.",
                27: "Choose an empty directory or one previously installed by this tool.",
                28: "Deploy Webeasy to this SSH target before setting up backups.",
                29: "Deploy the current Webeasy version to this SSH target before updating customization.",
                30: "Customization was rejected. Check the files and server database configuration; retry if the site changed.",
            }.get(result.returncode, "SSH or a remote command failed. Check SSH, host keys, and directory permissions.")
            raise DeployError(detail)
        return result.stdout

    def update_customization(self, payload):
        self.execute("""
test -f "$root/.webeasy-install" && test -f "$root/current/api/manage.php" || exit 29
mkdir "$root/.deploy-lock" || exit 26
trap 'rmdir "$root/.deploy-lock"' EXIT
if [ -f "$root/state/runtime.env" ]; then
    set -a
    . "$root/state/runtime.env"
    set +a
fi
php "$root/current/api/manage.php" import-customization || exit 30
""", data=payload)

    def deploy(self, archive):
        self.execute("""
mkdir -p "$root"
mkdir "$root/.deploy-lock" || exit 26
trap 'rmdir "$root/.deploy-lock"' EXIT
if [ ! -f "$root/.webeasy-install" ]; then
    test -z "$(find "$root" -mindepth 1 ! -path "$root/.deploy-lock" ! -path "$root/state" \
        ! -path "$root/state/runtime.env" -print -quit)" || exit 27
    test ! -L "$root/state" && test ! -L "$root/state/runtime.env" || exit 27
    touch "$root/.webeasy-install"
fi
mkdir -p "$root/releases" "$root/state" "$root/site"
chmod 700 "$root/state"
command -v php >/dev/null && command -v tar >/dev/null || exit 21
release=$(mktemp -d "$root/releases/release.XXXXXXXX")
next="$root/.next"
trap 'rm -f "$next"; rmdir "$root/.deploy-lock"' EXIT
tar -xzf - -C "$release"
for name in database contact; do
    if [ ! -f "$release/api/$name.json" ] && [ -f "$root/current/api/$name.json" ]; then
        cp "$root/current/api/$name.json" "$release/api/$name.json"
    fi
done
ln -s "$root/state" "$release/var"
ln -s "$root/site" "$release/site"
cd "$release"
printf '{}' | dist/renderer/webeasy normalize >/dev/null 2>&1 || exit 22
if [ -f "$root/state/runtime.env" ]; then
    set -a
    . "$root/state/runtime.env"
    set +a
fi
php api/manage.php init >/dev/null 2>&1 || exit 23
rm -f "$next"
ln -s "$release" "$next"
mv -Tf "$next" "$root/current"
""", stdin=archive)

    def backup_preflight(self, username):
        return self.execute(f"""
test -f "$root/.webeasy-install" && test -f "$root/current/api/backup-s3.php" || exit 28
aws --version 2>&1 | grep -q '^aws-cli/2\\.' || exit 24
aws --no-cli-pager --no-cli-auto-prompt s3api put-object --generate-cli-skeleton input |
    grep -q '"IfNoneMatch"' || exit 24
{READ_CRON}
file="$root/state/{username}.aws"
if [ -f "$file" ]; then
    sed -n 's/^aws_access_key_id = //p' "$file"
fi
""").decode().strip()

    def install_cron(self, username, credentials, backup, account):
        marker = hashlib.sha256(self.path.encode()).hexdigest()[:24]
        job = f"""set -eu
root={self.path}
if [ -f "$root/state/runtime.env" ]; then
    set -a
    . "$root/state/runtime.env"
    set +a
fi
unset AWS_ACCESS_KEY_ID AWS_SECRET_ACCESS_KEY AWS_SESSION_TOKEN AWS_SECURITY_TOKEN AWS_DEFAULT_PROFILE
unset AWS_ROLE_ARN AWS_ROLE_SESSION_NAME AWS_WEB_IDENTITY_TOKEN_FILE AWS_CONTAINER_CREDENTIALS_RELATIVE_URI AWS_CONTAINER_CREDENTIALS_FULL_URI
export AWS_CONFIG_FILE=/dev/null AWS_PROFILE=default AWS_EC2_METADATA_DISABLED=true
export AWS_SHARED_CREDENTIALS_FILE="$root/state/{username}.aws"
export AWS_REGION={backup.region} AWS_DEFAULT_REGION={backup.region}
export WEBEASY_S3_BUCKET={backup.bucket} WEBEASY_S3_PREFIX={backup.prefix} WEBEASY_S3_BUCKET_OWNER={account}
exec php "$root/current/api/backup-s3.php"
"""
        install_key = f"""
cat > "$tmp/key"
mv -f "$tmp/key" "$root/state/{username}.aws"
""" if credentials else ""
        self.execute(f"""
mkdir "$root/.deploy-lock" || exit 26
trap 'rmdir "$root/.deploy-lock"' EXIT
tmp=$(mktemp -d "$root/state/install.XXXXXXXX")
trap 'rm -f "$tmp/key" "$tmp/job" "$tmp/old-job" "$tmp/cron"; rmdir "$tmp" "$root/.deploy-lock"' EXIT
{READ_CRON}
{install_key}
test -s "$root/state/{username}.aws"
path=$(php -r 'echo escapeshellarg(getenv("PATH"));')
printf '#!/bin/sh\\nPATH=%s\\nexport PATH\\n' "$path" > "$tmp/job"
printf '%s' {shlex.quote(job)} >> "$tmp/job"
if [ -f "$root/state/backup-job" ]; then
    cp "$root/state/backup-job" "$tmp/old-job"
fi
mv -f "$tmp/job" "$root/state/backup-job"
printf '%s\\n' "$existing" | awk '!/ # webeasy-backup:{marker}$/' > "$tmp/cron"
printf '%s\\n' {shlex.quote(f'{backup.minute} {backup.hour} * * * /bin/sh {self.path}/state/backup-job # webeasy-backup:{marker}')} >> "$tmp/cron"
if ! crontab "$tmp/cron"; then
    if [ -f "$tmp/old-job" ]; then
        mv -f "$tmp/old-job" "$root/state/backup-job"
    else
        rm -f "$root/state/backup-job"
    fi
    exit 25
fi
""", data=credentials)


READ_CRON = """if ! existing=$(LC_ALL=C crontab -l 2>&1); then
    case "$existing" in
        'no crontab for '*) existing= ;;
        *) exit 25 ;;
    esac
fi"""


class Backup:
    hour, minute = "03", "15"

    def __init__(self, bucket=None, project=DEFAULT_PROJECT):
        self.bucket_override = bucket
        self.prefix = f"webeasy/backups/{project}"

    @staticmethod
    def profile():
        return os.environ.get("AWS_PROFILE") or os.environ.get("AWS_DEFAULT_PROFILE") or "default"

    @staticmethod
    def resolve_region():
        region = os.environ.get("AWS_REGION") or os.environ.get("AWS_DEFAULT_REGION")
        if not region:
            configured = run(["aws", "--no-cli-pager", "--no-cli-auto-prompt", "configure", "get", "region"])
            if configured.returncode not in (0, 1):
                raise DeployError("Could not read the local AWS CLI region.")
            region = configured.stdout.decode().strip() or "us-east-1"
        return checked(region, r"[a-z]{2}(-[a-z0-9]+)+-[0-9]+", "AWS region")

    def summary(self):
        if shutil.which("aws") is None:
            return "AWS CLI not installed", "Unavailable"
        try:
            region = self.resolve_region()
        except DeployError:
            region = "Unavailable; check the local AWS CLI configuration"
        return self.profile(), region

    def aws(self, service, operation, *args, missing=None, login=False, wait_for_user=False):
        command = ["aws", "--no-cli-pager", "--no-cli-auto-prompt", "--region", self.region, "--output", "json"]
        for delay in (1, 2, 4, 0) if wait_for_user else (0,):
            result = run([*command, service, operation, *args],
                         env={**os.environ, "AWS_IGNORE_CONFIGURED_ENDPOINT_URLS": "true"})
            if not (delay and result.returncode and b"(NoSuchEntity)" in result.stderr):
                break
            time.sleep(delay)
        if result.returncode:
            if missing and missing in result.stderr:
                return None
            if login and any(word in result.stderr.lower() for word in (
                b"unable to locate credentials", b"expiredtoken", b"invalidclienttokenid",
                b"token has expired", b"token for", b"error loading sso token",
            )):
                return None
            raise DeployError(f"AWS {service} {operation} failed. Check the profile, session, and IAM permissions.")
        return json.loads(result.stdout) if result.stdout.strip() else {}

    def provision(self, remote):
        if shutil.which("aws") is None:
            return "Backups unchanged: install and sign in to AWS CLI locally, then deploy again."
        self.region = self.resolve_region()
        identity = self.aws("sts", "get-caller-identity", login=True)
        if identity is None:
            return "Backups unchanged: sign in to AWS locally and deploy again."
        account = checked(identity["Account"], r"[0-9]{12}", "AWS account")
        partition = checked(identity["Arn"].split(":")[1], r"aws(?:-[a-z0-9]+)*", "AWS partition")
        bucket_id = hashlib.sha256(f"webeasy:{partition}:{account}:{self.region}".encode()).hexdigest()[:24]
        self.bucket = self.bucket_override or f"webeasy-backups-{account}-{bucket_id}"
        fingerprint = hashlib.sha256(
            f"{account}:{self.bucket}/{self.prefix}:{remote.host}:{remote.path}".encode()
        ).hexdigest()[:32]
        username = f"webeasy-{fingerprint}"
        old_key = remote.backup_preflight(username)
        self.ensure_bucket(account)
        who = ("--user-name", username)
        expected_arn = f"arn:{partition}:iam::{account}:user{IAM_PATH}{username}"
        existing = self.aws("iam", "get-user", *who, missing=b"(NoSuchEntity)")
        if existing is None:
            self.aws("iam", "create-user", *who, "--path", IAM_PATH, "--tags", f"Key={TAG},Value={fingerprint}")
        elif (existing["User"]["Arn"] != expected_arn or {"Key": TAG, "Value": fingerprint}
              not in self.aws("iam", "list-user-tags", *who)["Tags"]):
            raise DeployError("Refusing to modify a user not managed by this deployment.")
        policy = {"Version": "2012-10-17", "Statement": [{
            "Effect": "Allow", "Action": "s3:PutObject",
            "Resource": f"arn:{partition}:s3:::{self.bucket}/{self.prefix}/*",
            "Condition": {"Bool": {"aws:SecureTransport": "true"},
                          "StringEquals": {"s3:x-amz-server-side-encryption": "AES256"}},
        }]}
        self.aws("iam", "put-user-policy", *who, "--policy-name", POLICY_NAME,
                 "--policy-document", json.dumps(policy), wait_for_user=existing is None)
        keys = self.aws("iam", "list-access-keys", *who)["AccessKeyMetadata"]
        credentials, created = None, None
        if not any(k["AccessKeyId"] == old_key and k["Status"] == "Active" for k in keys):
            if keys:
                raise DeployError(f"No installed key matches IAM user {username}. Review and revoke its unused keys before retrying.")
            key = self.aws("iam", "create-access-key", *who)["AccessKey"]
            created = key["AccessKeyId"]
            credentials = f"[default]\naws_access_key_id = {created}\naws_secret_access_key = {key['SecretAccessKey']}\n".encode()
        try:
            remote.install_cron(username, credentials, self, account)
        except DeployError:
            if created:
                try:
                    self.aws("iam", "delete-access-key", *who, "--access-key-id", created)
                except DeployError:
                    raise DeployError(f"Cron setup failed and the new key could not be revoked. Review IAM user {username}.") from None
            raise
        return f"Nightly backups scheduled at {self.hour}:{self.minute} (server time) to s3://{self.bucket}/{self.prefix}/."

    def ensure_bucket(self, account):
        target = ("--bucket", self.bucket, "--expected-bucket-owner", account)
        public_access = dict.fromkeys(("BlockPublicAcls", "IgnorePublicAcls",
                                       "BlockPublicPolicy", "RestrictPublicBuckets"), True)
        bucket = self.aws("s3api", "head-bucket", *target, missing=b"(404)")
        if bucket is None:
            if self.bucket_override:
                raise DeployError("The S3 bucket selected with --bucket does not exist.")
            location = () if self.region == "us-east-1" else (
                "--create-bucket-configuration", f"LocationConstraint={self.region}",
            )
            self.aws("s3api", "create-bucket", "--bucket", self.bucket, *location,
                     missing=b"(BucketAlreadyOwnedByYou)")
            bucket = self.aws("s3api", "head-bucket", *target)
        if bucket.get("BucketRegion", self.region) != self.region:
            raise DeployError("The S3 backup bucket is in a different region than the local AWS CLI configuration.")
        if self.bucket_override:
            settings = self.aws("s3api", "get-public-access-block", *target,
                                missing=b"(NoSuchPublicAccessBlockConfiguration)")
            if (settings or {}).get("PublicAccessBlockConfiguration") != public_access:
                raise DeployError("Enable all four S3 Block Public Access settings on the selected bucket.")
            return
        self.aws("s3api", "put-public-access-block", *target, "--public-access-block-configuration",
                 "BlockPublicAcls=true,IgnorePublicAcls=true,BlockPublicPolicy=true,RestrictPublicBuckets=true")


FIELDS = (
    ("host", "SSH host or user@host (optional)", "", "text"),
    ("path", "Absolute install directory (outside the web root)", "", "text"),
)
DB_FIELDS = (
    ("dsn", "SQLite or MySQL/PostgreSQL PDO DSN", "", "text"),
    ("user", "Database username", "", "text"),
)
CONTACT_FIELDS = (
    ("support-email", "Public support email", "", "email"),
    ("privacy-url", "Public privacy policy URL (HTTPS)", "", "url"),
)


def page(token, values=None, message="", error=False, *, bucket=None, project=DEFAULT_PROJECT):
    values = values or {}
    def inputs(spec):
        return "".join(
            f'<label for="{name}">{label}</label>'
            f'<input id="{name}" name="{name}" type="{kind}" value="{escape(values.get(name, default), quote=True)}">'
            for name, label, default, kind in spec
        )
    fields = inputs(FIELDS)
    db_fields = inputs(DB_FIELDS)
    status = f'<p role="{"alert" if error else "status"}">{escape(message)}</p>' if message else ""
    backup = Backup(bucket, project)
    profile, region = backup.summary()
    destination = f"Existing bucket {bucket}" if bucket else "Automatic private Webeasy bucket"
    return f"""<!doctype html>
<html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Deploy Webeasy PHP</title><link rel="stylesheet" href="/layout.css">
<main class="center stack">
<h1>Deploy Webeasy PHP</h1>
<p><strong>Project:</strong> {escape(project)}</p>
<p>Deploy with a trusted SSH host, or leave the SSH host blank to download an archive.</p>
<p>Saving in the app builds the public site on the server. Serve <code>site/current</code> from the install
directory as a separate static-only website; keep the API document root at <code>current/api/public</code>.</p>
<section class="stack" aria-labelledby="backup-title">
<h2 id="backup-title">S3 backups</h2>
<ul class="stack">
<li><strong>Mode:</strong> Set up separately after SSH deployment. Requires a local AWS CLI login.</li>
<li><strong>Local AWS CLI profile:</strong> {escape(profile)}</li>
<li><strong>Region:</strong> {escape(region)}</li>
<li><strong>Schedule:</strong> Daily at {backup.hour}:{backup.minute} server time</li>
<li><strong>Destination:</strong> {escape(destination)}; the exact S3 path is shown after backup setup.</li>
<li><strong>Automatic prefix:</strong> <code id="backup-prefix">{escape(backup.prefix)}/</code></li>
</ul>
<p>S3 storage and requests may incur charges.</p>
</section>
{status}
<form class="stack" method="post" action="/deploy">
<input type="hidden" name="token" value="{token}">
<fieldset class="stack"><legend>SSH deployment</legend>{fields}</fieldset>
<fieldset class="stack"><legend>Database</legend>
<p>Leave the DSN blank to use saved project settings, or the server defaults if nothing is saved. Enter <code>sqlite</code>
to select SQLite explicitly, or enter a PDO DSN such as <code>mysql:host=localhost;dbname=webeasy</code>.</p>
{db_fields}
<label for="db-password">Database password (leave blank to keep the saved password for the same DSN and username)</label>
<input id="db-password" name="db-password" type="password" autocomplete="new-password">
</fieldset>
<fieldset class="stack"><legend>Support and privacy</legend>
<p>These details are public. They appear in the app and on the deployed API's <code>/contact</code> page.</p>
{inputs(CONTACT_FIELDS)}
<div><button type="submit" formaction="/save-contact">Save contact details</button></div>
</fieldset>
<div><button type="submit">Deploy or download</button></div>
<div><button type="submit" formaction="/save-target">Save SSH target</button></div>
<div><button type="submit" formaction="/save-database">Save database settings</button></div>
<div><button type="submit" formaction="/backups/setup">Set up S3 backups</button></div>
</form>
</main></html>""".encode()


class Configure(BaseHTTPRequestHandler):
    def log_message(self, *_args):
        pass

    def send(self, status, body, content_type="text/html; charset=utf-8", filename=None):
        self.send_response(status)
        self.send_header("Content-Type", content_type)
        self.send_header("Content-Length", str(len(body)))
        self.send_header("Cache-Control", "no-store")
        self.send_header("X-Content-Type-Options", "nosniff")
        self.send_header("Content-Security-Policy",
                         "default-src 'none'; style-src 'self'; "
                         "form-action 'self'; frame-ancestors 'none'; base-uri 'none'")
        if filename:
            self.send_header("Content-Disposition", f'attachment; filename="{filename}"')
        self.end_headers()
        self.wfile.write(body)

    def authorized_host(self):
        return self.headers.get("Host") == f"127.0.0.1:{self.server.server_port}"

    def render_page(self, *args, **kwargs):
        return page(self.server.token, *args, bucket=self.server.bucket, project=self.server.project, **kwargs)

    def do_GET(self):
        if not self.authorized_host():
            self.send(403, b"Invalid host.")
        elif self.path == "/":
            try:
                remote = load_target(self.server.project)
                values = {"host": remote.host, "path": remote.path} if remote else {}
                database = load_database(self.server.project)
                if database:
                    values.update(dsn=database["dsn"], user=database["user"])
                values.update(load_contact(self.server.project) or {})
                self.send(200, self.render_page(values))
            except DeployError as error:
                self.send(200, self.render_page(message=str(error), error=True))
        elif self.path == "/layout.css":
            style = b"\n".join((CSS / name).read_bytes() for name in ("base.css", "center.css", "stack.css"))
            self.send(200, style + b"""
main { --padding: var(--s0); padding-block: var(--s0); overflow-wrap: anywhere; }
h1 { font-size: var(--f1); }
input, button { font: inherit; }
input:not([type=hidden]) { inline-size: 100%; min-inline-size: 0; margin-block-start: var(--s-4); }
fieldset { min-inline-size: 0; }
""", "text/css; charset=utf-8")
        else:
            self.send(404, b"Not found.")

    def do_POST(self):
        if (not self.authorized_host() or self.path not in ("/deploy", "/save-target", "/save-database", "/save-contact", "/backups/setup")
                or self.headers.get("Origin") != f"http://127.0.0.1:{self.server.server_port}"):
            self.send(403, b"Invalid request origin.")
            return
        try:
            length = int(self.headers.get("Content-Length", "0"))
            if not 0 < length <= 8192 or self.headers.get_content_type() != "application/x-www-form-urlencoded":
                raise ValueError()
            fields = parse_qs(self.rfile.read(length).decode(), keep_blank_values=True, max_num_fields=12)
        except ValueError:
            self.send(400, b"Invalid form.")
            return
        token = fields.get("token", [""])[0]
        if not hmac.compare_digest(token.encode(), self.server.token.encode()):
            self.send(403, b"Invalid form token.")
            return
        form = {name: fields.get(name, [default])[0].strip() for name, _, default, _ in FIELDS + DB_FIELDS + CONTACT_FIELDS}
        password = fields.get("db-password", [""])[0] or None
        if form["dsn"]:
            try:
                database_settings(form["dsn"], form["user"] or "_", password or "")
            except DeployError as error:
                form["dsn"] = ""
                self.send(400, self.render_page(form, str(error), error=True))
                return
        backup_setup = self.path == "/backups/setup"
        try:
            remote = Remote(form["host"], form["path"]) if form["host"] else None
            if backup_setup:
                if remote is None:
                    raise DeployError("Enter the SSH host and install directory for backup setup.")
                result = Backup(self.server.bucket, self.server.project).provision(remote)
            elif self.path == "/save-target":
                if remote is None:
                    raise DeployError("Enter the SSH host and install directory to save this target.")
                save_target(self.server.project, remote)
                result = "SSH target saved for this project."
            elif self.path == "/save-database":
                if not form["dsn"]:
                    raise DeployError("Enter sqlite or a PDO DSN before saving.")
                configure_database(self.server.project, form["dsn"], form["user"], password)
                result = "Database settings saved for this project. Deploy to apply them."
            elif self.path == "/save-contact":
                contact = contact_settings(form["support-email"], form["privacy-url"])
                save_settings(contact_file(self.server.project), contact, "contact details")
                result = "Contact details saved for this project. Deploy or download a new archive to apply them."
            elif remote is None:
                with tempfile.TemporaryFile() as archive:
                    contact = load_contact(self.server.project)
                    if contact is None:
                        package(archive)
                    else:
                        package(archive, contact=contact)
                    self.send(200, archive.read(), "application/gzip", "webeasy-php.tar.gz")
                    return
            else:
                database = (configure_database(self.server.project, form["dsn"], form["user"], password)
                            if form["dsn"] else load_database(self.server.project))
                result = deploy_target(remote, database, load_contact(self.server.project))
                try:
                    save_target(self.server.project, remote)
                except DeployError as error:
                    self.send(200, self.render_page(form, f"{result} {error}", error=True))
                    return
            self.send(200, self.render_page(form, result))
        except DeployError as error:
            self.send(400, self.render_page(form, str(error), error=True))
        except (OSError, ValueError, KeyError, TypeError):
            result = "Backup setup could not be completed." if backup_setup else "Deployment could not be completed."
            self.send(500, self.render_page(form, result, error=True))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("command", nargs="?", choices=("deploy", "customize", "configure-db"),
                        help="Deploy, replace customization, or save database settings without starting the UI")
    parser.add_argument("--directory", type=Path, help="Local directory containing webeasy_templates/ and assets/ for customize")
    parser.add_argument("--port", type=int, default=8765)
    parser.add_argument("--bucket", help="Use an existing private S3 bucket instead of the automatic bucket")
    parser.add_argument("--project", default=DEFAULT_PROJECT, help=f"Project name for the backup prefix (default: {DEFAULT_PROJECT})")
    parser.add_argument("--db-dsn", help="sqlite or a mysql:/pgsql: PDO DSN without credentials")
    parser.add_argument("--db-user", help="Database username")
    parser.add_argument("--db-password-stdin", action="store_true", help="Read the database password from stdin")
    args = parser.parse_args()
    try:
        if args.bucket is not None:
            checked(args.bucket, r"[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]", "S3 bucket name")
        checked(args.project, r"[A-Za-z0-9][A-Za-z0-9_-]{0,62}", "project name")
    except DeployError as error:
        parser.error(str(error))
    if (args.command == "customize") != (args.directory is not None):
        parser.error("Use --directory with customize only.")
    if args.db_dsn is None and (args.db_user is not None or args.db_password_stdin or args.command == "configure-db"):
        parser.error("Database configuration requires --db-dsn.")
    if args.db_dsn is not None:
        if args.command == "customize":
            parser.error("Database settings must be applied by a deployment, not customize.")
        try:
            password = sys.stdin.readline().rstrip("\r\n") if args.db_password_stdin else None
            configure_database(args.project, args.db_dsn, args.db_user or "", password)
        except DeployError as error:
            parser.exit(1, f"{error}\n")
    if args.command == "configure-db":
        print(f"Database settings saved for {args.project}. Deploy to apply them.")
        return
    if args.command:
        try:
            remote = load_target(args.project)
            if remote is None:
                raise DeployError(f"No SSH target saved for {args.project}. Save it in the web UI first.")
            if args.command == "deploy":
                print(deploy_target(remote, load_database(args.project), load_contact(args.project)))
            else:
                remote.update_customization(customization_payload(args.directory))
                print("Shared template and asset overrides replaced. Live website files were not republished.")
        except DeployError as error:
            parser.exit(1, f"{error}\n")
        return
    with HTTPServer(("127.0.0.1", args.port), Configure) as server:
        server.token = secrets.token_urlsafe(32)
        server.bucket = args.bucket
        server.project = args.project
        print(f"Open http://127.0.0.1:{server.server_port}/ to deploy Webeasy PHP.", flush=True)
        try:
            server.serve_forever()
        except KeyboardInterrupt:
            pass


if __name__ == "__main__":
    main()
