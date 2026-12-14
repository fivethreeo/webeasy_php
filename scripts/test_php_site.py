import json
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

import deploy_php


PHP = shlex.split(os.environ.get("WEBEASY_TEST_PHP", "php"))


class PhpSiteTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        if not PHP or not shutil.which(PHP[0]):
            raise unittest.SkipTest("PHP CLI is unavailable")
        extensions = subprocess.check_output([*PHP, "-m"], text=True).splitlines()
        if "pdo_sqlite" not in extensions or not (deploy_php.ROOT / "dist/renderer/webeasy").is_file():
            raise unittest.SkipTest("PHP integration tests require PDO SQLite and the built renderer")

    def setUp(self):
        tmp = self.enterContext(tempfile.TemporaryDirectory())
        self.root = Path(tmp)
        contact = {"support-email": "support@example.test", "privacy-url": "https://example.test/privacy?source=app&lang=en"}
        with tempfile.TemporaryFile() as bundle:
            deploy_php.package(bundle, contact=contact)
            with tarfile.open(fileobj=bundle) as archive:
                archive.extractall(self.root, filter="data")
        self.env = {key: value for key, value in os.environ.items() if not key.startswith("WEBEASY_")}
        self.env.update(WEBEASY_API_PREFIX="api", WEBEASY_DATA_DIR=str(self.root / "state"))
        self.php("manage.php", "init")
        with socket.socket() as listener:
            listener.bind(("127.0.0.1", 0))
            port = listener.getsockname()[1]
        self.base = f"http://127.0.0.1:{port}/api/"
        server = subprocess.Popen([*PHP, "-S", f"127.0.0.1:{port}", "-t", "api/public", "api/public/index.php"],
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

    def request(self, path, method="GET", *, token=None, data=None, expect=200, revision=None):
        headers = {"Authorization": f"Bearer {token}"} if token else {}
        if revision is not None:
            headers["If-Match"] = f'"{revision}"'
        request = Request(self.base + path, method=method, headers=headers,
                          data=None if data is None else json.dumps(data).encode())
        try:
            response = urlopen(request, timeout=2)
        except HTTPError as error:
            response = error
        with response:
            self.assertEqual(response.status, expect, response.url)
            return json.load(response) if response.headers.get_content_type() == "application/json" else response.read().decode()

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
        current = self.root / "site/current"
        home = next(page for page in project["pages"] if page["id"] == project["homePageId"])
        home["title"] = "First live homepage"
        self.request("render", "POST", token=token, data={"project": project, "compile": True})
        self.assertFalse(current.exists(), "Preview must not publish")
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
        first = current.resolve()
        self.assertIn("First live homepage", (current / "index.html").read_text())
        self.assertEqual((current / "media/used.png").read_bytes(), image)
        self.assertFalse((current / "media/unused.png").exists())
        self.assertTrue((current / "assets/site.css").is_file())

        home["title"] = "Second live homepage"
        self.request("project", "PUT", token=token, data=project, revision=1, expect=409)
        with sqlite3.connect(self.root / "state/webeasy.sqlite") as db:
            db.execute("DELETE FROM media_data WHERE id = ?", (media_id,))
        self.request("project", "PUT", token=token, data=project, revision=2, expect=422)
        self.assertEqual(current.resolve(), first)
        self.assertIn("First live homepage", (current / "index.html").read_text())
        self.assertEqual(self.request("published", token=token)["project"], self.request("project", token=token))

        home["content"] = "<p>Now without an image.</p>"
        saved = self.request("project", "PUT", token=token, data=project, revision=2)
        self.assertIn("Second live homepage", (current / "index.html").read_text())
        self.assertFalse((current / "media/used.png").exists())
        self.assertEqual(self.request("published", token=token)["project"], saved)
