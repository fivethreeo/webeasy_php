import json
from hashlib import sha256
import os
from pathlib import Path
import shlex
import shutil
import socket
import sqlite3
import subprocess
import tarfile
import tempfile
import time
import unittest
from urllib.error import HTTPError, URLError
from urllib.request import Request, urlopen
from uuid import uuid4

import deploy_php


PHP = shlex.split(os.environ.get("WEBEASY_TEST_PHP", "php"))


class PhpSiteTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        if not PHP or not shutil.which(PHP[0]):
            raise unittest.SkipTest("PHP CLI is unavailable")
        extensions = subprocess.check_output([*PHP, "-m"], text=True).splitlines()
        if not {"pdo_sqlite", "dom", "intl", "mbstring"}.issubset(extensions) or not (
            deploy_php.ROOT / "api/vendor/autoload.php"
        ).is_file():
            raise unittest.SkipTest("PHP integration tests require PDO SQLite and the PHP renderer dependencies")

    def setUp(self):
        tmp = self.enterContext(tempfile.TemporaryDirectory())
        self.root = Path(tmp)
        contact = {"support-email": "support@example.test", "privacy-url": "https://example.test/privacy?source=app&lang=en"}
        with tempfile.TemporaryFile() as bundle:
            deploy_php.package(bundle, contact=contact)
            with tarfile.open(fileobj=bundle) as archive:
                archive.extractall(self.root, filter="data")
        self.env = {key: value for key, value in os.environ.items() if not key.startswith("WEBEASY_")}
        self.env.update(WEBEASY_API_PREFIX="api", WEBEASY_DATA_DIR=str(self.root / "state"),
                        WEBEASY_EDITOR_ORIGIN="https://editor.example.test")
        self.php("manage.php", "init")
        with socket.socket() as listener:
            listener.bind(("127.0.0.1", 0))
            port = listener.getsockname()[1]
        self.base = f"http://127.0.0.1:{port}/api/"
        router = self.root / "deploy/apache/index.php"
        router.write_text(router.read_text().replace("'/home/ACCOUNT/webeasy-private'", "__DIR__ . '/../..'")
                          .replace('$app = readlink("$install/current");', '$app = $install;'))
        server = subprocess.Popen([*PHP, "-S", f"127.0.0.1:{port}", "-t", "deploy/apache", "deploy/apache/index.php"],
                                  cwd=self.root, env=self.env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        self.addCleanup(server.wait, 5)
        self.addCleanup(server.terminate)
        for _ in range(50):
            try:
                self.request("contact.json")
                return
            except URLError:
                if server.poll() is not None:
                    break
                time.sleep(0.02)
        self.fail("PHP server did not start")

    def php(self, script, *args, text=None):
        return subprocess.run([*PHP, f"api/{script}", *args], cwd=self.root, env=self.env, input=text,
                              text=True, capture_output=True, check=True).stdout

    def request(self, path, method="GET", *, token=None, data=None, expect=200, revision=None, headers=None):
        headers = dict(headers or {})
        if token:
            headers["Authorization"] = f"Bearer {token}"
        if revision is not None:
            headers["If-Match"] = f'"{revision}"' if isinstance(revision, int) else revision
        url = self.base.removesuffix("/api/") + path if path.startswith("/") else self.base + path
        request = Request(url, method=method, headers=headers,
                          data=None if data is None else json.dumps(data).encode())
        try:
            response = urlopen(request, timeout=2)
        except HTTPError as error:
            response = error
        with response:
            result = json.load(response) if response.headers.get_content_type() == "application/json" else response.read().decode()
            self.assertEqual(response.status, expect, result.get("error", response.url) if isinstance(result, dict) else response.url)
            return result

    def test_deletion_revokes_sessions_and_prevents_old_backups_restoring_account(self):
        password = "integration-password"
        self.php("manage.php", "account", "admin", "admin", text=password + "\n")
        admin = self.request("session", "POST", data={"username": "admin", "password": password})["token"]
        invitation = self.request("invitations", "POST", token=admin,
                                  data={"username": "editor", "role": "editor"}, expect=201)["token"]
        credentials = {"username": "editor", "password": password}
        editor = self.request("join", "POST", data={"token": invitation, "password": password}, expect=201)["token"]
        second_session = self.request("session", "POST", data=credentials)["token"]
        old = self.root / "old.json"
        old.write_text(self.php("backup-s3.php", "--stdout"))
        project = self.request("project", token=admin)
        self.request("account", "DELETE", expect=401)
        self.assertEqual(self.request("account", "DELETE", token=editor), {"deleted": True})
        for token in (editor, second_session):
            self.request("project", token=token, expect=401)
        self.request("session", "POST", data=credentials, expect=401)
        self.assertEqual(self.request("project", token=admin), project)
        latest = json.loads(self.php("backup-s3.php", "--stdout"))
        self.assertEqual([account["username"] for account in latest["accounts"]], ["admin"])
        self.assertEqual(len(latest["deleted_accounts"]), 1)
        self.php("manage.php", "restore-site", str(old), "--accounts")
        self.request("session", "POST", data=credentials, expect=401)
        self.php("manage.php", "account", "editor", "editor", text=password + "\n")
        self.request("session", "POST", data=credentials)

    def test_password_reset_revokes_sessions_and_accepts_only_new_password(self):
        old_password = "original-password"
        new_password = "replacement-password"
        self.php("manage.php", "account", "reviewer", "editor", text=old_password + "\n")
        old_credentials = {"username": "reviewer", "password": old_password}
        old_session = self.request("session", "POST", data=old_credentials)
        self.assertEqual(old_session["role"], "editor")

        self.php("manage.php", "account", "reviewer", "admin", text=new_password + "\n")
        self.request("project", token=old_session["token"], expect=401)
        self.request("session", "POST", data=old_credentials, expect=401)
        new_session = self.request("session", "POST", data={**old_credentials, "password": new_password})
        self.assertEqual(new_session["role"], "admin")
        self.request("users", token=new_session["token"])

    def test_contact_is_public_and_html_escapes_links(self):
        self.assertEqual(self.request("contact.json"), {"email": "support@example.test",
                         "privacy": "https://example.test/privacy?source=app&lang=en"})
        page = self.request("contact")
        self.assertIn('href="mailto:support@example.test"', page)
        self.assertIn('href="https://example.test/privacy?source=app&amp;lang=en"', page)
        self.assertFalse((self.root / "api/public/contact.json").exists())

    def test_only_admins_manage_other_accounts_and_revoked_sessions_lose_access(self):
        password = "integration-password"
        self.php("manage.php", "account", "admin", "admin", text=password + "\n")
        admin = self.request("session", "POST", data={"username": "admin", "password": password})["token"]
        invitation = self.request("invitations", "POST", token=admin,
                                  data={"username": "guest", "role": "viewer"}, expect=201)["token"]
        guest = self.request("join", "POST", data={"token": invitation, "password": password}, expect=201)
        self.assertEqual(guest["role"], "viewer")
        credentials = {"username": "guest", "password": password}
        self.assertEqual(self.request("users", token=admin),
                         {"currentUser": "admin", "users": [{"username": "admin", "role": "admin"},
                                                           {"username": "guest", "role": "viewer"}]})
        self.request("users", token=guest["token"], expect=403)
        self.request("users", "PUT", token=guest["token"], data={"username": "guest", "role": "admin"}, expect=403)
        self.request("users", "DELETE", token=guest["token"], data={"username": "admin"}, expect=403)
        self.request("users", "DELETE", token=admin, data={"username": "admin"}, expect=409)
        before = self.request("project", token=admin)
        self.request("users", "PUT", token=admin, data={"username": "guest", "role": "viewer"})
        self.request("project", token=guest["token"])
        self.request("users", "PUT", token=admin, data={"username": "guest", "role": "editor"})
        self.request("project", token=guest["token"], expect=401)
        guest = self.request("session", "POST", data=credentials)
        self.assertEqual(guest["role"], "editor")
        self.request("users", "DELETE", token=admin, data={"username": "guest"})
        self.request("project", token=guest["token"], expect=401)
        self.request("session", "POST", data=credentials, expect=401)
        self.assertEqual(self.request("project", token=admin), before)

    def test_save_publishes_and_failed_or_stale_save_leaves_live_site_intact(self):
        password = "integration-password"
        self.php("manage.php", "account", "editor", "editor", text=password + "\n")
        token = self.request("session", "POST", data={"username": "editor", "password": password})["token"]
        self.php("manage.php", "account", "viewer", "viewer", text=password + "\n")
        viewer = self.request("session", "POST", data={"username": "viewer", "password": password})["token"]
        project = self.request("project", token=token)
        cache = self.root / "state/render-cache"
        home = next(page for page in project["pages"] if page["id"] == project["homePageId"])
        home["title"] = "First live homepage"
        self.request("render", "POST", token=token, data={"project": project, "compile": True})
        self.assertFalse(cache.exists(), "Preview must not warm the public cache")
        self.assertNotIn("First live homepage", self.request("/"), "Preview must not publish")
        self.request("project", "PUT", token=viewer, data=project, revision=1, expect=403)

        image = b"test image bytes"
        media_id = "46c04c7e-f2b8-11ee-bec0-9fe99f603742"
        with sqlite3.connect(self.root / "state/webeasy.sqlite") as db:
            for filename in ("used.png", "unused.png"):
                id = media_id if filename == "used.png" else "0707b011-3a89-461f-879e-86deebe924a3"
                db.execute("INSERT INTO media VALUES (?, ?, 'image/png', ?, ?)", (id, filename, filename, len(image)))
                db.execute("INSERT INTO media_data VALUES (?, ?)", (id, "dGVzdCBpbWFnZSBieXRlcw=="))
        home["content"] = '<figure><img src="media/used.png"></figure>'
        self.request("project", "PUT", token=token, data=project, revision=1)
        self.assertIn("First live homepage", self.request("/"))
        self.assertEqual(self.request("/media/used.png"), image.decode())
        self.assertEqual(self.request("/media/used.png", headers={"Range": "bytes=0-3"}, expect=206), "test")
        self.request("/media/unused.png", expect=404)
        self.assertTrue(self.request("/assets/site.css"))
        self.assertFalse((self.root / "site").exists())

        home["title"] = "Second live homepage"
        self.request("project", "PUT", token=token, data=project, revision=1, expect=409)
        with sqlite3.connect(self.root / "state/webeasy.sqlite") as db:
            db.execute("DELETE FROM media_data WHERE id = ?", (media_id,))
        self.request("project", "PUT", token=token, data=project, revision=2, expect=422)
        self.assertIn("First live homepage", self.request("/"))
        self.assertEqual(self.request("published", token=token)["project"], self.request("project", token=token))

        home["content"] = "<p>Now without an image.</p>"
        saved = self.request("project", "PUT", token=token, data=project, revision=2)
        self.assertIn("Second live homepage", self.request("/"))
        self.request("/media/used.png", expect=404)
        self.assertEqual(self.request("published", token=token)["project"], saved)

    def test_collaborators_share_live_content_and_reuse_unaffected_cached_pages(self):
        password = "integration-password"
        tokens = []
        for name in ("admin", "editor"):
            self.php("manage.php", "account", name, name, text=password + "\n")
            tokens.append(self.request("session", "POST", data={"username": name, "password": password})["token"])
        admin, editor = tokens
        stale = self.request("project", token=editor)
        edited = self.request("project", token=admin)
        paths = [f'/{page["slug"]}/' for page in edited["pages"]]
        changed, unchanged = paths[:2]
        old = {path: self.request(path) for path in (changed, unchanged)}
        def cached(path):
            slot = sha256(f"{path[1:]}index.html".encode()).hexdigest()[:2]
            return json.loads((self.root / f"state/render-cache/{slot}.json").read_text())

        previous = cached(unchanged)
        self.assertFalse((self.root / "site").exists())
        edited["pages"][0]["content"] = "<p>Edited by the first collaborator.</p>"
        self.request("project", "PUT", token=admin, data=edited, revision='W/"1"')
        self.request("project", "PUT", token=editor, data=stale, revision='W/"1"', expect=409)
        self.assertIn("Edited by the first collaborator.", self.request(changed))
        self.assertEqual(old[unchanged], self.request(unchanged))
        current = cached(unchanged)
        self.assertNotEqual(previous.pop("version"), current.pop("version"))
        self.assertEqual(previous, current)
        self.assertEqual(self.request("project", token=editor)["pages"][0]["content"], edited["pages"][0]["content"])
        self.request("customization", "PUT", token=admin, revision=2,
                     data={"templates": {"webeasy_templates/templates/master.html": "<main>{{title}} {{{content}}}</main>"},
                           "assets": {"assets/custom.txt": "bGl2ZSBhc3NldA=="}})
        self.assertTrue(self.request(unchanged).startswith("<main>"))
        self.assertEqual(self.request("/assets/custom.txt"), "live asset")
        self.assertNotEqual(cached(unchanged)["dependencies"], current["dependencies"])
        snapshot = json.loads(self.php("backup-s3.php", "--stdout"))
        snapshot["project"]["pages"][0]["content"] = "<p>Restored and live.</p>"
        backup_path = self.root / "restore.json"
        backup_path.write_text(json.dumps(snapshot))
        self.php("manage.php", "restore-site", str(backup_path))
        self.assertIn("Restored and live.", self.request(changed))
        self.request("/private/cache.json", expect=404)
        self.request("/index.php", expect=404)

    def test_public_routes_match_preview_for_saved_content(self):
        self.php("manage.php", "account", "editor", "editor", text="integration-password\n")
        token = self.request("session", "POST", data={"username": "editor", "password": "integration-password"})["token"]
        project = self.request("project", token=token)
        preview = self.request("render", "POST", token=token, data={"project": project, "compile": True})
        self.assertFalse((self.root / "state/render-cache").exists())
        for file in preview["files"]:
            path = "/" + file["path"].removesuffix("index.html")
            self.assertEqual(self.request(path), file["html"], path)
        self.request("/not-a-page/", expect=404)

    def test_browser_preview_preflight_is_limited_to_the_configured_origin(self):
        for route in ("session", "render"):
            for origin in ("https://editor.example.test", "https://other.example.test"):
                allowed = origin == "https://editor.example.test"
                req = Request(self.base + route, method="OPTIONS", headers={
                    "Origin": origin, "Access-Control-Request-Method": "POST",
                    "Access-Control-Request-Headers": "authorization, content-type",
                })
                try:
                    response = urlopen(req, timeout=2)
                except HTTPError as error:
                    response = error
                with response:
                    self.assertEqual(response.status, 204 if allowed else 403)
                    self.assertEqual(response.headers.get("Access-Control-Allow-Origin"), origin if allowed else None)
                    self.assertIsNone(response.headers.get("Access-Control-Allow-Credentials"))
        self.request("render", "POST", data={"project": {}, "compile": True}, expect=401)

    def test_backup_upload_uses_the_php_sdk_with_conditional_encrypted_writes(self):
        stub = self.root / "capture-upload.php"
        stub.write_text(r"""<?php
            namespace Aws\S3;
            class S3Client {
                public function __construct(private array $config) {}
                public function putObject(array $object): void {
                    $object['Body'] = stream_get_contents($object['Body']);
                    file_put_contents(getenv('CAPTURE'), json_encode([$this->config, $object], JSON_THROW_ON_ERROR));
                }
            }
        """)
        capture = self.root / "upload.json"
        env = self.env | {
            "CAPTURE": str(capture), "AWS_DEFAULT_REGION": "eu-north-1",
            "WEBEASY_S3_BUCKET": "example-backups", "WEBEASY_S3_PREFIX": "webeasy/backups/example",
            "WEBEASY_S3_BUCKET_OWNER": "123456789012",
        }
        result = subprocess.run([*PHP, "-d", "disable_functions=proc_open", "-d", f"auto_prepend_file={stub}",
                                 "api/backup-s3.php"], cwd=self.root, env=env, text=True, capture_output=True, check=True)
        config, upload = json.loads(capture.read_text())
        self.assertEqual(config, {"version": "latest", "region": "eu-north-1",
                                  "ignore_configured_endpoint_urls": True, "scheme": "https"})
        self.assertEqual(json.loads(upload.pop("Body")), json.loads(self.php("backup-s3.php", "--stdout")))
        key = upload.pop("Key")
        self.assertRegex(key, r"^webeasy/backups/example/\d{4}/\d{2}/\d{2}/\d{6}-r1-[a-f0-9]{12}\.json$")
        self.assertEqual(upload, {"Bucket": "example-backups", "ContentType": "application/json",
                                  "ServerSideEncryption": "AES256", "ChecksumAlgorithm": "SHA256",
                                  "IfNoneMatch": "*", "ExpectedBucketOwner": "123456789012"})
        self.assertIn(f"Uploaded s3://example-backups/{key}", result.stdout)

    def test_content_timestamps_track_saved_items_and_survive_backup(self):
        password = "integration-password"
        self.php("manage.php", "account", "admin", "admin", text=password + "\n")
        token = self.request("session", "POST", data={"username": "admin", "password": password})["token"]
        project = self.request("project", token=token)
        self.assertEqual(project["contentTimes"], {})
        parent = next(page for page in project["pages"] if page["id"] == project["homePageId"])
        child_id, news_id = str(uuid4()), str(uuid4())
        parent["children"].append(dict(parent, id=child_id, title="New subpage", menuTitle="New subpage",
                                       slug="new-subpage", children=[], asides=[], sections=[]))
        project["news"].append(dict(project["news"][0], id=news_id, title="New article", slug="new-article",
                                    date="2000-01-01", asides=[], sections=[]))
        parent_key, child_key, news_key = "page:" + parent["id"], "page:" + child_id, "news:" + news_id
        project["contentTimes"] = {child_key: {"createdAt": 0}}
        first = self.request("project", "PUT", token=token, data=project, revision=1)["contentTimes"]
        self.assertEqual(set(first), {child_key, news_key})
        for key in first:
            self.assertGreater(first[key]["createdAt"], 0)
            self.assertEqual(first[key]["createdAt"], first[key]["updatedAt"])

        project = self.request("project", token=token)
        self.assertEqual(project["contentTimes"], first)
        self.assertEqual(self.request("project", "PUT", token=token, data=project, revision=2)["contentTimes"], first)
        parent = next(page for page in project["pages"] if page["id"] == project["homePageId"])
        parent["title"] = "Edited legacy page"
        next(child for child in parent["children"] if child["id"] == child_id)["title"] = "Edited subpage"
        project["news"] = [item for item in project["news"] if item["id"] != news_id]
        self.request("project", "PUT", token=token, data=project, revision=2, expect=409)
        self.assertEqual(self.request("project", token=token)["contentTimes"], first)
        edited = self.request("project", "PUT", token=token, data=project, revision=3)["contentTimes"]
        self.assertEqual(set(edited), {parent_key, child_key})
        self.assertEqual(set(edited[parent_key]), {"updatedAt"})
        self.assertEqual(edited[child_key]["createdAt"], first[child_key]["createdAt"])
        self.assertGreaterEqual(edited[child_key]["updatedAt"], first[child_key]["updatedAt"])

        snapshot = self.root / "timestamp-backup.json"
        snapshot.write_text(self.php("backup-s3.php", "--stdout"))
        legacy = json.loads(snapshot.read_text())
        self.assertEqual(legacy["project"].pop("contentTimes"), edited)
        legacy_path = self.root / "legacy-backup.json"
        legacy_path.write_text(json.dumps(legacy))
        self.php("manage.php", "restore-site", str(legacy_path))
        self.assertEqual(self.request("project", token=token)["contentTimes"], {})
        self.php("manage.php", "restore-site", str(snapshot))
        self.assertEqual(self.request("project", token=token)["contentTimes"], edited)
