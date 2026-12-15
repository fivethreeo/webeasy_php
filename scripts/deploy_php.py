#!/usr/bin/env python3
"""Deploy and configure the shared PHP site."""

import argparse
from base64 import b64encode
import hashlib
import io
import json
import os
from pathlib import Path
import re
import shlex
import shutil
import subprocess
import sys
import tarfile
import tempfile
import time
from urllib.parse import urlsplit


ROOT = Path(__file__).resolve().parents[1]
IAM_PATH = "/webeasy-backup/"
TAG = "webeasy-deployment"
POLICY_NAME = "write-backups"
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
        raise DeployError("Could not read this project's saved SSH target. Save it again with configure-ssh.") from None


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


def imap_file(project):
    return target_file(project).with_suffix(".imap.json")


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
    return (f"Deployed. Apache front-controller files: {remote.path}/current/deploy/apache/."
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
        "api/ProjectRenderer.php", "api/RichText.php", "api/TemplateRenderer.php", "api/PublicSite.php",
        "api/composer.json", "api/composer.lock", "api/vendor",
        "api/public/index.php", "shared/storage.sql", "shared/starter-site",
        "deploy/apache/.htaccess", "deploy/apache/index.php",
        "apps/ios/Resources/Website/catalog.json",
        *(f"apps/ios/Resources/Website/assets/{name}" for name in ("site.css", "site.js", "logo.svg", "coast.svg")),
    )
    if not (ROOT / "api/vendor/autoload.php").is_file() or not all((ROOT / name).exists() for name in files):
        raise DeployError("Install the PHP Composer dependencies and package the website assets before deploying.")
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
                22: "The renderer requires PHP 8.3 or later with dom, intl, and mbstring.",
                23: "Database initialization failed. Check PHP's PDO driver and the private runtime.env settings.",
                24: "The server needs PHP CLI with SimpleXML and the bundled AWS SDK. Deploy the current archive before setting up backups.",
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
mkdir -p "$root/releases" "$root/state"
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
cd "$release"
php -r 'exit(PHP_VERSION_ID >= 80300 && extension_loaded("dom") && extension_loaded("intl") && extension_loaded("mbstring")
    && is_file("api/vendor/autoload.php") ? 0 : 1);' >/dev/null 2>&1 || exit 22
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
php -r '
    if (!extension_loaded("simplexml") || !is_file($argv[1])) exit(1);
    require $argv[1];
    exit(class_exists("Aws\\\\S3\\\\S3Client") ? 0 : 1);
' "$root/current/api/vendor/autoload.php" >/dev/null 2>&1 || exit 24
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
    retention_days = 14

    def __init__(self, bucket=None, project=DEFAULT_PROJECT):
        self.bucket_override = bucket
        self.prefix = f"webeasy/backups/{project}"
        self.expiration_rule_id = f"expire-{project}-backups-after-14-days"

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
        retention = "" if self.bucket_override else f" Backups expire after {self.retention_days} days."
        return f"Nightly backups scheduled at {self.hour}:{self.minute} (server time) to s3://{self.bucket}/{self.prefix}/.{retention}"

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
        self.ensure_backup_expiration(target)

    def ensure_backup_expiration(self, target):
        config = self.aws("s3api", "get-bucket-lifecycle-configuration", *target,
                          missing=b"(NoSuchLifecycleConfiguration)") or {}
        rules = config.get("Rules", [])
        prefix_filter = {"Prefix": f"{self.prefix}/"}
        expiration = {"Days": self.retention_days}
        for rule in rules:
            if rule.get("ID") == self.expiration_rule_id:
                if rule.get("Filter") != prefix_filter:
                    raise DeployError("The S3 backup expiration rule ID is already used by a different filter.")
                if rule.get("Status") == "Enabled" and rule.get("Expiration") == expiration:
                    return
                rule.update(Status="Enabled", Expiration=expiration)
                break
        else:
            rules.append({"ID": self.expiration_rule_id, "Status": "Enabled",
                          "Filter": prefix_filter, "Expiration": expiration})
        minimum = config.get("TransitionDefaultMinimumObjectSize")
        transition = ("--transition-default-minimum-object-size", minimum) if minimum else ()
        self.aws("s3api", "put-bucket-lifecycle-configuration", *target, *transition,
                 "--lifecycle-configuration", json.dumps({"Rules": rules}))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("command", choices=("deploy", "customize", "configure-ssh", "configure-db", "configure-imap",
                                            "configure-contact", "archive", "setup-backups"))
    parser.add_argument("--directory", type=Path, help="Local directory containing webeasy_templates/ and assets/ for customize")
    parser.add_argument("--host", help="SSH alias or user@host for configure-ssh")
    parser.add_argument("--install-dir", help="Absolute server install directory for configure-ssh")
    parser.add_argument("--output", type=Path, help="Output .tar.gz path for archive")
    parser.add_argument("--support-email", help="Public support email for configure-contact")
    parser.add_argument("--privacy-url", help="Public HTTPS privacy policy URL for configure-contact")
    parser.add_argument("--bucket", help="Use an existing private S3 bucket instead of the automatic bucket")
    parser.add_argument("--project", default=DEFAULT_PROJECT, help=f"Project name for the backup prefix (default: {DEFAULT_PROJECT})")
    parser.add_argument("--db-dsn", help="sqlite or a mysql:/pgsql: PDO DSN without credentials")
    parser.add_argument("--db-user", help="Database username")
    parser.add_argument("--db-password-stdin", action="store_true", help="Read the database password from stdin")
    parser.add_argument("--imap-host", help="IMAP server hostname (TLS on port 993)")
    parser.add_argument("--imap-user", help="IMAP login username")
    parser.add_argument("--imap-password-stdin", action="store_true", help="Read the IMAP password from stdin")
    args = parser.parse_args()
    try:
        if args.bucket is not None:
            checked(args.bucket, r"[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]", "S3 bucket name")
        checked(args.project, r"[A-Za-z0-9][A-Za-z0-9_-]{0,62}", "project name")
    except DeployError as error:
        parser.error(str(error))
    if (args.command == "customize") != (args.directory is not None):
        parser.error("Use --directory with customize only.")
    if args.command == "configure-ssh":
        if not args.host or not args.install_dir:
            parser.error("configure-ssh requires --host and --install-dir.")
    elif args.host is not None or args.install_dir is not None:
        parser.error("Use --host and --install-dir with configure-ssh only.")
    if (args.command == "archive") != (args.output is not None):
        parser.error("Use --output with archive only.")
    if args.command != "configure-contact" and (args.support_email is not None or args.privacy_url is not None):
        parser.error("Use --support-email and --privacy-url with configure-contact only.")
    if args.bucket is not None and args.command != "setup-backups":
        parser.error("Use --bucket with setup-backups only.")
    if args.db_dsn is None and (args.db_user is not None or args.db_password_stdin or args.command == "configure-db"):
        parser.error("Database configuration requires --db-dsn.")
    if args.db_dsn is not None and args.command not in ("configure-db", "deploy"):
        parser.error("Use database options with configure-db or deploy only.")
    if args.command == "configure-imap":
        if not (args.imap_host and args.imap_user and args.imap_password_stdin):
            parser.error("configure-imap requires --imap-host, --imap-user, and --imap-password-stdin.")
    elif args.imap_host is not None or args.imap_user is not None or args.imap_password_stdin:
        parser.error("Use IMAP options with configure-imap only.")
    try:
        if args.command == "configure-imap":
            host = checked(args.imap_host, r"[A-Za-z0-9][A-Za-z0-9.-]{0,252}", "IMAP hostname")
            password = sys.stdin.readline().rstrip("\r\n")
            if not password:
                raise DeployError("Provide a non-empty IMAP password on stdin.")
            save_settings(imap_file(args.project), {"host": host, "port": 993,
                          "user": args.imap_user, "password": password}, "IMAP settings")
            print(f"IMAP settings saved locally for {args.project}.")
            return
        if args.db_dsn is not None:
            password = sys.stdin.readline().rstrip("\r\n") if args.db_password_stdin else None
            configure_database(args.project, args.db_dsn, args.db_user or "", password)
        if args.command == "configure-db":
            print(f"Database settings saved for {args.project}. Deploy to apply them.")
            return
        if args.command == "configure-ssh":
            save_target(args.project, Remote(args.host, args.install_dir))
            print(f"SSH target saved for {args.project}.")
            return
        if args.command == "configure-contact":
            contact = contact_settings(args.support_email or "", args.privacy_url or "")
            save_settings(contact_file(args.project), contact, "contact details")
            print(f"Contact details saved for {args.project}.")
            return
        if args.command == "archive":
            with tempfile.TemporaryFile() as archive:
                package(archive, contact=load_contact(args.project))
                with args.output.open("xb") as output:
                    shutil.copyfileobj(archive, output)
            print(f"Created {args.output}.")
            return
        remote = load_target(args.project)
        if remote is None:
            raise DeployError(f"No SSH target saved for {args.project}. Use configure-ssh first.")
        if args.command == "deploy":
            print(deploy_target(remote, load_database(args.project), load_contact(args.project)))
        elif args.command == "setup-backups":
            print(Backup(args.bucket, args.project).provision(remote))
        else:
            remote.update_customization(customization_payload(args.directory))
            print("Shared template and asset overrides replaced. Public requests use them immediately.")
    except (DeployError, OSError) as error:
        parser.exit(1, f"{error}\n")


if __name__ == "__main__":
    main()
