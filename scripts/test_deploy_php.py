import io
import json
import os
from pathlib import Path
import subprocess
import tarfile
import tempfile
import sys
import unittest
from unittest.mock import patch

import deploy_php


class DeploymentTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.target = self.root / "app"
        self.shims = self.root / "bin"
        self.shims.mkdir()
        self.write_shim("aws", "exit 1\n")
        self.write_shim("php", """case "$1" in
    -r)
        if [ "$#" -eq 3 ]; then test -f "$3"; else printf "'%s'" "$PATH"; fi ;;
    *) test "$1" = api/manage.php && test "$2" = init && touch var/db ;;
esac
""")
        self.write_shim("crontab", """
if [ "$1" = -l ]; then
    cat "$MOCK_CRON"
elif [ "$FAIL_CRON" = 1 ]; then
    exit 1
else
    cp "$1" "$MOCK_CRON"
fi
""")
        self.cron = self.root / "cron"
        self.cron.write_text("0 2 * * * /bin/other-job\n")
        self.env = {**os.environ, "PATH": f"{self.shims}:{os.environ['PATH']}", "MOCK_CRON": str(self.cron)}
        self.identity = {"Account": "123456789012", "Arn": "arn:aws:iam::123456789012:user/deployer"}
        self.secret = "fake-backup-secret"
        self.remote = deploy_php.Remote("user@host", str(self.target))
        self.backup = deploy_php.Backup()
        self.calls = []
        self.user = None
        self.active = []
        self.bucket_exists = False
        self.bucket_error = None
        self.lifecycle = None
        self.public_access = dict.fromkeys(("BlockPublicAcls", "IgnorePublicAcls",
                                           "BlockPublicPolicy", "RestrictPublicBuckets"), True)
        aws_env = patch.dict(os.environ, {"AWS_REGION": "", "AWS_DEFAULT_REGION": "", "AWS_PROFILE": "local",
                                          "XDG_CONFIG_HOME": str(self.root / "config")})
        aws_env.start()
        self.addCleanup(aws_env.stop)
        local_cli = patch.object(deploy_php.shutil, "which", return_value="/mock/aws")
        local_cli.start()
        self.addCleanup(local_cli.stop)
        mock_run = patch.object(deploy_php, "run", side_effect=self.run_command)
        mock_run.start()
        self.addCleanup(mock_run.stop)

    def write_shim(self, command, script):
        path = self.shims / command
        path.write_text(f"#!/bin/sh\nset -eu\nFAIL_CRON=${{FAIL_CRON:-0}}\n{script}")
        path.chmod(0o700)

    def run_command(self, args, *, stdin=None, data=None, env=None):
        self.calls.append(args)
        if args[0] == "ssh":
            self.assertIn("StrictHostKeyChecking=yes", args)
            return subprocess.run(["sh", "-c", args[-1]], stdin=stdin, input=data,
                                  capture_output=True, env=self.env, check=False)
        if args[-3:] == ["configure", "get", "region"]:
            return subprocess.CompletedProcess(args, 0, b"eu-north-1\n", b"")
        action = args[8]
        result = {}
        if action == "get-caller-identity":
            if self.identity is None:
                return subprocess.CompletedProcess(args, 1, b"", b"Unable to locate credentials")
            result = self.identity
        elif action == "head-bucket":
            self.assertIn("--expected-bucket-owner", args)
            if self.bucket_error:
                return subprocess.CompletedProcess(args, 1, b"", self.bucket_error)
            if not self.bucket_exists:
                return subprocess.CompletedProcess(args, 1, b"", b"error (404)")
            result = {"BucketRegion": args[args.index("--region") + 1]}
        elif action == "create-bucket":
            self.bucket_exists = True
        elif action == "put-public-access-block":
            self.assertIn("--expected-bucket-owner", args)
            self.assertIn("BlockPublicAcls=true,IgnorePublicAcls=true,BlockPublicPolicy=true,RestrictPublicBuckets=true", args)
        elif action == "get-public-access-block":
            self.assertIn("--expected-bucket-owner", args)
            result = {"PublicAccessBlockConfiguration": self.public_access}
        elif action == "get-bucket-lifecycle-configuration":
            self.assertIn("--expected-bucket-owner", args)
            if self.lifecycle is None:
                return subprocess.CompletedProcess(args, 1, b"", b"error (NoSuchLifecycleConfiguration)")
            result = self.lifecycle
        elif action == "put-bucket-lifecycle-configuration":
            self.assertIn("--expected-bucket-owner", args)
            self.lifecycle = json.loads(args[args.index("--lifecycle-configuration") + 1])
            if "--transition-default-minimum-object-size" in args:
                self.lifecycle["TransitionDefaultMinimumObjectSize"] = args[
                    args.index("--transition-default-minimum-object-size") + 1]
        elif action == "get-user":
            if self.user is None:
                return subprocess.CompletedProcess(args, 1, b"", b"error (NoSuchEntity)")
            result = {"User": self.user}
        elif action == "create-user":
            name = args[args.index("--user-name") + 1]
            self.user = {"Arn": f"arn:aws:iam::123456789012:user/webeasy-backup/{name}"}
            self.tags = [{"Key": deploy_php.TAG, "Value": name.removeprefix("webeasy-")}]
        elif action == "list-user-tags":
            result = {"Tags": self.tags}
        elif action == "put-user-policy":
            self.policy = json.loads(args[args.index("--policy-document") + 1])
        elif action == "list-access-keys":
            result = {"AccessKeyMetadata": self.active}
        elif action == "create-access-key":
            self.active = [{"AccessKeyId": "TESTKEY", "Status": "Active"}]
            result = {"AccessKey": {**self.active[0], "SecretAccessKey": self.secret}}
        elif action == "delete-access-key":
            self.active = []
        else:
            self.fail(f"Unexpected AWS operation: {action}")
        return subprocess.CompletedProcess(args, 0, json.dumps(result).encode(), b"")

    def package(self, archive, database=None, contact=None):
        with tarfile.open(fileobj=archive, mode="w:gz") as tar:
            for name, contents in (("api/vendor/autoload.php", b"<?php\n"), ("api/backup-s3.php", b"<?php\n")):
                entry = tarfile.TarInfo(name)
                entry.size, entry.mode = len(contents), 0o700
                tar.addfile(entry, io.BytesIO(contents))
        archive.seek(0)

    def deploy(self):
        with tempfile.TemporaryFile() as archive:
            self.package(archive)
            self.remote.deploy(archive)

    def test_deploy_and_redeploy_reuses_storage_key_and_preserves_cron(self):
        self.deploy()
        first_release = (self.target / "current").resolve()
        self.backup.provision(self.remote)
        [credentials] = (self.target / "state").glob("*.aws")
        self.assertEqual(credentials.stat().st_mode & 0o777, 0o600)
        self.assertIn(self.secret, credentials.read_text())
        statement = self.policy["Statement"][0]
        self.assertEqual(statement["Action"], "s3:PutObject")
        self.assertRegex(statement["Resource"],
                         r"^arn:aws:s3:::webeasy-backups-123456789012-[0-9a-f]{24}/webeasy/backups/webeasy_php/\*$")
        self.assertEqual(statement["Condition"]["Bool"], {"aws:SecureTransport": "true"})
        self.assertEqual(statement["Condition"]["StringEquals"], {"s3:x-amz-server-side-encryption": "AES256"})
        (self.target / "state/db").write_text("existing site")
        website = self.target / "site"
        (website / "build").mkdir(parents=True)
        (website / "build/index.html").write_text("existing homepage")
        (website / "current").symlink_to("build")
        self.deploy()
        self.assertNotEqual((self.target / "current").resolve(), first_release)
        self.assertEqual((self.target / "current/var/db").read_text(), "existing site")
        self.assertFalse((self.target / "current/site").exists())
        self.assertEqual((website / "current/index.html").read_text(), "existing homepage")
        self.backup.provision(self.remote)
        self.assertIn("0 2 * * * /bin/other-job\n15 03 * * * ", self.cron.read_text())
        self.assertEqual(self.cron.read_text().count("webeasy-backup:"), 1)
        self.assertEqual(sum("create-access-key" in args for args in self.calls), 1)
        self.assertEqual(sum("put-bucket-lifecycle-configuration" in args for args in self.calls), 1)
        self.assertEqual(self.lifecycle["Rules"], [{"ID": "expire-webeasy_php-backups-after-14-days",
            "Status": "Enabled", "Filter": {"Prefix": "webeasy/backups/webeasy_php/"}, "Expiration": {"Days": 14}}])
        [create] = [args for args in self.calls if "create-bucket" in args]
        self.assertIn("LocationConstraint=eu-north-1", create)
        self.assertNotIn(self.secret, str(self.calls))

    def test_missing_local_login_skips_remote_backup_changes(self):
        self.deploy()
        self.identity = None
        self.assertIn("sign in", self.backup.provision(self.remote))
        self.assertIsNone(self.user)
        self.assertFalse(self.bucket_exists)
        self.assertEqual(self.cron.read_text(), "0 2 * * * /bin/other-job\n")
        self.assertFalse((self.target / "state/backup-job").exists())

    def test_us_east_1_omits_location_constraint(self):
        self.deploy()
        with patch.dict(os.environ, {"AWS_REGION": "us-east-1"}):
            self.backup.provision(self.remote)
        [create] = [args for args in self.calls if "create-bucket" in args]
        self.assertNotIn("--create-bucket-configuration", create)

    def test_backup_expiration_preserves_other_rules_and_transition_default(self):
        self.deploy()
        self.bucket_exists = True
        other_rule = {"ID": "other-project", "Status": "Enabled",
                      "Filter": {"Prefix": "webeasy/backups/webeasy_php-other/"}, "Expiration": {"Days": 30}}
        own_rule = {"ID": "expire-webeasy_php-backups-after-14-days", "Status": "Disabled",
                    "Filter": {"Prefix": "webeasy/backups/webeasy_php/"}, "Expiration": {"Days": 7}}
        self.lifecycle = {"Rules": [other_rule, own_rule],
                          "TransitionDefaultMinimumObjectSize": "varies_by_storage_class"}
        self.backup.provision(self.remote)
        self.assertEqual(self.lifecycle, {
            "Rules": [other_rule, {**own_rule, "Status": "Enabled", "Expiration": {"Days": 14}}],
            "TransitionDefaultMinimumObjectSize": "varies_by_storage_class",
        })

    def test_bucket_override_is_used_without_modifying_bucket(self):
        self.deploy()
        self.bucket_exists = True
        result = deploy_php.Backup("existing-backups").provision(self.remote)
        self.assertIn("s3://existing-backups/webeasy/backups/", result)
        self.assertTrue(self.policy["Statement"][0]["Resource"].startswith(
            "arn:aws:s3:::existing-backups/webeasy/backups/"))
        self.assertFalse(any("create-bucket" in args or "put-public-access-block" in args for args in self.calls))
        self.assertFalse(any("put-bucket-lifecycle-configuration" in args for args in self.calls))

    def test_bucket_override_must_exist_and_block_public_access(self):
        self.deploy()
        backup = deploy_php.Backup("existing-backups")
        with self.assertRaisesRegex(deploy_php.DeployError, "does not exist"):
            backup.provision(self.remote)
        self.bucket_exists = True
        self.public_access["RestrictPublicBuckets"] = False
        with self.assertRaisesRegex(deploy_php.DeployError, "Block Public Access"):
            backup.provision(self.remote)
        self.assertFalse(any("create-bucket" in args or "put-public-access-block" in args for args in self.calls))
        self.assertIsNone(self.user)

    def test_bucket_permission_error_does_not_create_or_configure_resources(self):
        self.deploy()
        self.bucket_error = b"error (403)"
        with self.assertRaisesRegex(deploy_php.DeployError, "head-bucket"):
            self.backup.provision(self.remote)
        self.assertFalse(self.bucket_exists)
        self.assertIsNone(self.user)
        self.assertFalse((self.target / "state/backup-job").exists())

    def test_database_settings_are_project_scoped_and_private(self):
        dsn = "pgsql:host=localhost;dbname=webeasy"
        with patch.object(sys, "argv", ["deploy_php.py", "configure-db", "--project", "first",
                                       "--db-dsn", dsn, "--db-user", "web", "--db-password-stdin"]), \
                patch.object(sys, "stdin", io.StringIO("private-test-password\n")), patch("builtins.print"):
            deploy_php.main()
        settings = deploy_php.configure_database("first", dsn, "web", None)
        self.assertEqual(settings["password"], "private-test-password")
        self.assertIsNone(deploy_php.load_database("second"))
        self.assertEqual(deploy_php.database_file("first").stat().st_mode & 0o777, 0o600)
        with self.assertRaisesRegex(deploy_php.DeployError, "must not contain credentials"):
            deploy_php.configure_database("first", dsn + ";password=secret", "web", None)
        self.assertEqual(deploy_php.load_database("first"), settings)

    def test_imap_settings_are_local_project_scoped_and_private(self):
        with patch.object(sys, "argv", ["deploy_php.py", "configure-imap", "--project", "first",
                                       "--imap-host", "imap.example.test", "--imap-user", "mail@example.test",
                                       "--imap-password-stdin"]), \
                patch.object(sys, "stdin", io.StringIO(" test-password \n")), patch("builtins.print") as output:
            deploy_php.main()
        saved = deploy_php.imap_file("first")
        self.assertEqual(saved.stat().st_mode & 0o777, 0o600)
        self.assertEqual(json.loads(saved.read_text()), {"host": "imap.example.test", "port": 993,
                         "user": "mail@example.test", "password": " test-password "})
        self.assertFalse(deploy_php.imap_file("second").exists())
        self.assertNotIn("test-password", str(output.call_args))
        self.assertEqual(self.calls, [])

    def test_direct_deploy_uses_only_the_selected_projects_saved_target(self):
        deploy_php.save_target("first", self.remote)
        other = deploy_php.Remote("user@other", str(self.root / "other-app"))
        deploy_php.save_target("second", other)
        saved = deploy_php.target_file("second")
        self.assertEqual(saved.stat().st_mode & 0o777, 0o600)
        self.assertEqual(json.loads(saved.read_text()), {"host": other.host, "path": other.path})
        self.assertIsNone(deploy_php.load_target("unknown"))
        with patch.object(sys, "argv", ["deploy_php.py", "deploy", "--project", "second"]), \
                patch.object(deploy_php, "package", side_effect=self.package), patch("builtins.print"):
            deploy_php.main()
        self.assertTrue((Path(other.path) / "current/api/backup-s3.php").is_file())
        self.assertFalse(self.target.exists())
        self.assertFalse(any("sts" in args or "iam" in args or "s3api" in args for args in self.calls))

    def test_backup_setup_requires_an_installed_app_before_provisioning(self):
        with self.assertRaisesRegex(deploy_php.DeployError, "Deploy Webeasy"):
            self.backup.provision(self.remote)
        self.assertFalse(self.bucket_exists)
        self.assertIsNone(self.user)

    def test_customize_sends_local_batch_to_saved_target(self):
        deploy_php.save_target("second", self.remote)
        local = self.root / "custom"
        template = local / "webeasy_templates/templates/home.html"
        template.parent.mkdir(parents=True)
        template.write_text("<main>New template</main>")
        asset = local / "assets/style.css"
        asset.parent.mkdir()
        asset.write_bytes(b"body{}")
        with patch.object(sys, "argv", ["deploy_php.py", "customize", "--project", "second",
                                       "--directory", str(local)]), \
                patch.object(deploy_php.Remote, "execute") as execute, patch("builtins.print"):
            deploy_php.main()
        args, kwargs = execute.call_args
        self.assertIn("import-customization", args[0])
        self.assertEqual(json.loads(kwargs["data"]), {
            "templates": {"webeasy_templates/templates/home.html": "<main>New template</main>"},
            "assets": {"assets/style.css": "Ym9keXt9"},
        })
        (asset.parent / "link.css").symlink_to(asset)
        with self.assertRaisesRegex(deploy_php.DeployError, "Symbolic links"):
            deploy_php.customization_payload(local)

    def test_backup_command_uses_the_saved_target_and_project_prefix(self):
        self.deploy()
        deploy_php.save_target("my-project", self.remote)
        self.bucket_exists = True
        with patch.object(sys, "argv", ["deploy_php.py", "setup-backups", "--project", "my-project",
                                       "--bucket", "existing-backups"]), patch("builtins.print"):
            deploy_php.main()
        resource = self.policy["Statement"][0]["Resource"]
        self.assertEqual(resource, "arn:aws:s3:::existing-backups/webeasy/backups/my-project/*")
        self.assertEqual(self.cron.read_text().count("webeasy-backup:"), 1)

    def test_cli_saves_target_and_archives_contact_without_database_credentials(self):
        project = "manual"
        def cli(*args):
            with patch.object(sys, "argv", ["deploy_php.py", *args, "--project", project]), patch("builtins.print"):
                deploy_php.main()

        cli("configure-ssh", "--host", self.remote.host, "--install-dir", self.remote.path)
        self.assertEqual(deploy_php.load_target(project).path, self.remote.path)
        self.assertEqual(self.calls, [])
        cli("configure-contact", "--support-email", "support@example.test")
        deploy_php.configure_database(project, "mysql:host=localhost;dbname=webeasy", "web", "private-password")
        output = self.root / "manual.tar.gz"
        with patch.object(deploy_php, "package", side_effect=self.package) as package:
            cli("archive", "--output", str(output))
        package.assert_called_once()
        self.assertEqual(package.call_args.kwargs, {"contact": {"support-email": "support@example.test", "privacy-url": ""}})
        with tarfile.open(output) as archive:
            self.assertNotIn("api/database.json", archive.getnames())
        cli("configure-contact")
        self.assertEqual(deploy_php.load_contact(project), {"support-email": "", "privacy-url": ""})

    def test_ssh_target_changes_credentials_but_not_project_prefix(self):
        self.deploy()
        self.backup.provision(self.remote)
        original_user = self.user
        original_resource = self.policy["Statement"][0]["Resource"]
        self.user, self.active = None, []
        self.remote = deploy_php.Remote("user@other-host", str(self.root / "other-app"))
        self.deploy()
        self.backup.provision(self.remote)
        self.assertNotEqual(self.user, original_user)
        self.assertEqual(self.policy["Statement"][0]["Resource"], original_resource)

    def test_failed_crontab_revokes_new_key(self):
        self.deploy()
        self.env["FAIL_CRON"] = "1"
        with self.assertRaisesRegex(deploy_php.DeployError, "crontab"):
            self.backup.provision(self.remote)
        self.assertEqual(self.active, [])
        self.assertFalse((self.target / "state/backup-job").exists())
        self.assertEqual(self.cron.read_text(), "0 2 * * * /bin/other-job\n")

    def test_refuses_unrelated_install_directory(self):
        self.target.mkdir()
        unrelated = self.target / "current"
        unrelated.write_text("another project")
        with self.assertRaisesRegex(deploy_php.DeployError, "empty directory"):
            self.deploy()
        self.assertEqual(unrelated.read_text(), "another project")


if __name__ == "__main__":
    unittest.main()
