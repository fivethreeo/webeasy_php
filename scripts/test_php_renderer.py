import copy
import difflib
import json
import subprocess
import unittest

from test_php_site import PHP
from deploy_php import ROOT


class PhpRendererParityTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.reference = ROOT / "dist/renderer/webeasy"
        cls.catalog_file = ROOT / "apps/ios/Resources/Website/catalog.json"
        if not cls.reference.is_file() or not cls.catalog_file.is_file() or not (ROOT / "api/vendor/autoload.php").is_file():
            raise unittest.SkipTest("Build the reference renderer and website and install PHP renderer dependencies")
        try:
            extensions = subprocess.check_output([*PHP, "-m"], text=True).splitlines()
        except FileNotFoundError:
            raise unittest.SkipTest("PHP CLI is unavailable") from None
        if not {"dom", "intl", "mbstring"}.issubset(extensions):
            raise unittest.SkipTest("PHP renderer extensions are unavailable")
        cls.catalog = json.loads(cls.catalog_file.read_text())
        cls.starter = json.loads((ROOT / "shared/starter-site/content.json").read_text())
        cls.metadata = json.loads((ROOT / "shared/starter-site/metadata.json").read_text())

    def compare(self, mode, payload):
        encoded = json.dumps(payload, ensure_ascii=False).encode()
        expected = json.loads(subprocess.check_output([self.reference, mode], input=encoded, cwd=ROOT))
        actual = json.loads(subprocess.check_output([*PHP, "-r", """
            require 'api/Store.php';
            require 'api/ProjectRenderer.php';
            try {
                $result = (new ProjectRenderer())->run($argv[1], jsonDecode(stream_get_contents(STDIN)));
            } catch (ApiError $error) {
                $result = ['error' => $error->getMessage()];
            }
            echo jsonEncode($result);
        """, mode], input=encoded, cwd=ROOT))
        if "files" in expected and "files" in actual:
            self.assertEqual([f["path"] for f in expected["files"]], [f["path"] for f in actual["files"]])
            for ref, php in zip(expected.pop("files"), actual.pop("files")):
                if ref != php:
                    self.fail("".join(difflib.unified_diff(
                        ref["html"].splitlines(keepends=True), php["html"].splitlines(keepends=True),
                        ref["path"] + " (C)", php["path"] + " (PHP)")))
        self.assertEqual(expected, actual)

    def test_starter_and_custom_templates(self):
        catalog = copy.deepcopy(self.catalog)
        self.compare("compile", {"project": self.starter, "catalog": catalog})
        for group in ("templates", "components"):
            for entry in catalog[group]:
                key = f"template_source/webeasy_templates/{group}/{entry['id']}.html"
                if key in self.metadata:
                    entry["source"] = self.metadata[key]
        self.compare("compile", {"project": self.starter, "catalog": catalog, "publicPathPrefix": "/host/site/"})

    def test_html_tree_normalization_and_nested_page_output(self):
        project = copy.deepcopy(self.starter)
        page = project["pages"][0]
        page["title"] = "One < two & \"three\" 'four'"
        page["children"].append(dict(page, id="nested", slug="nested", sections=[], asides=[], children=[],
                                     content="<p>&nbsp;<br></p>"))
        page["content"] = (
            '<h1>Heading</h1><p><b>Bold <i>italic</b> after</i><p>Second paragraph'
            '<figure><video poster="media/misty-river-poster.jpg"><source src="media/misty-river.mp4"'
            ' type="video/mp4"></video><figcaption> Film &amp; text </figcaption></figure>'
            '<a href="/?a=1&amp;b=2">Home</a><p><img src="media/woodland-path.jpg" alt="Trees">'
            '<svg><title>Foreign text</title></svg><script>Not rendered</script>'
        )
        project["news"][0]["shortContent"] = '<div>One <b>two</b></div><p>Three<br>four</p><p><br></p>'
        self.compare("compile", {"project": project, "catalog": self.catalog, "publicPathPrefix": "/site/"})

    def test_invalid_records_and_template_slots(self):
        for mutate in [
            lambda project: project["pages"][0].update(slug="assets"),
            lambda project: project["news"][0].update(date="2025-02-29"),
            lambda project: project["pages"][0].update(coverMediaId="missing"),
            lambda project: project["pages"][0].update(content="\0"),
            lambda project: project["pages"][0].update(content="<span>" * 130 + "</span>" * 130),
        ]:
            project = copy.deepcopy(self.starter)
            mutate(project)
            self.compare("normalize", project)
        catalog = copy.deepcopy(self.catalog)
        next(t for t in catalog["templates"] if t["id"] == "master")["source"] = "{{{title}}}"
        self.compare("compile", {"project": self.starter, "catalog": catalog})

    def test_template_sections_partials_delimiters_and_empty_site(self):
        project = {"version": 1, "pages": [], "news": [], "language": "en"}
        catalog = copy.deepcopy(self.catalog)
        next(t for t in catalog["templates"] if t["id"] == "master")["source"] = (
            "{{! Standalone comment }}\r\n"
            "  {{>preview-test}}\n"
            "{{=<% %>=}}\n<%^menu%><%title%><%/menu%>\n"
            "<%={{ }}=%>\n{{{content}}}"
        )
        catalog["components"].append({"id": "preview-test", "source": "{{#t}}\n{{news}}\n{{/t}}\n\n{{title}}\n"})
        self.compare("compile", {"project": project, "catalog": catalog})
        self.compare("prepare", {"project": project, "catalog": catalog})
