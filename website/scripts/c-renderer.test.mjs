import test from "node:test";
import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import { mkdir } from "node:fs/promises";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { JSDOM } from "jsdom";
import { renderRequest, normalizeRequest, prepareRequest, compileRequest } from "../src/c-renderer.js";
import { normalizeProject, prepareSite, renderSite, referencedMedia } from "../src/content-model.js";
import { loadCatalog } from "./catalog.mjs";
import { loadProject, sanitizeRichText, sanitizeShortText, contentWindow } from "./content.mjs";
import { readFile } from "node:fs/promises";
import { loadTemplateSources, templateSources } from "../src/template-sources.js";
import { rendererSources, rendererFlags } from "../../scripts/renderer-sources.mjs";

const root = fileURLToPath(new URL("../../", import.meta.url));
const source = path.join(root, "shared/renderer");
const binary = path.join(root, "dist/renderer/native-test");
await mkdir(path.dirname(binary), { recursive: true });
const build = spawnSync(process.env.CC || "cc", [
  ...rendererFlags, "-Wall", "-Wextra",
  path.join(source, "test-main.c"), ...rendererSources(),
  "-lm", "-o", binary,
], { encoding: "utf8" });
assert.equal(build.status, 0, build.error?.message ?? build.stdout + build.stderr);

function native(input, operation) {
  const result = spawnSync(binary, operation ? [operation] : [], {
    input: typeof input === "string" ? input : JSON.stringify(input), encoding: "utf8", maxBuffer: 32 * 1024 * 1024,
  });
  assert.equal(result.status, 0, result.stderr);
  return JSON.parse(result.stdout);
}
const request = (source, values, partials = {}) => ({
  partials: { entry: source, ...partials }, rawSlots: ["content", "html"],
  documents: [{ path: "index.html", template: "entry", values }],
});

test("native C and browser WASM share loops, conditionals, nested partials, UTF-8 and safe escaping", () => {
  const input = request(
    "{{#pages}}{{>item}}{{/pages}}{{^pages}}Empty{{/pages}}",
    { site: { title: "Coast" }, pages: [
      { title: "<Ø & 🌊 ' \" >", tags: ["one", "two"] }, { title: "Next", tags: [] },
    ] },
    { item: "<p>{{site.title}}:{{title}}{{#tags}}[{{.}}]{{/tags}}{{^tags}}No tags{{/tags}}</p>" },
  );
  const expected = "<p>Coast:&lt;Ø &amp; 🌊 &#39; &quot; &gt;[one][two]</p><p>Coast:NextNo tags</p>";
  assert.equal(renderRequest(input)[0].html, expected);
  assert.deepEqual(native(input).files, renderRequest(input));
  assert.equal(renderRequest(request("{{^pages}}Empty{{/pages}}", { pages: [] }))[0].html, "Empty");
});

test("native C and WASM reject unsafe raw fields, unknown partials, bad templates and invalid requests", () => {
  for (const [input, error] of [
    [request("{{{title}}}", { title: "<script>" }), /Unsupported raw slot/],
    [request("{{&title}}", { title: "<script>" }), /Unsupported raw slot/],
    [request("{{missing}}", {}), /Missing string field/],
    [request("{{>../../private}}", {}), /Template is missing/],
    [request("{{#items}}", { items: [] }), /Invalid template/],
    [request("{{>loop}}", {}, { loop: "{{>loop}}" }), /Invalid template/],
    [{}, /Invalid render request/],
  ]) {
    assert.throws(() => renderRequest(input), error);
    assert.match(native(input).error, error);
  }
  assert.match(native("{invalid").error, /Invalid render request/);
  const input = request("{{{content}}}", { content: { $render: "rich", values: { html: "<p>Body</p>" } } }, { rich: "{{{html}}}" });
  assert.equal(renderRequest(input)[0].html, "<p>Body</p>");
  assert.deepEqual(native(input).files, renderRequest(input));
});

test("native C and WASM produce identical complete websites without changing project data", async () => {
  const catalog = await loadCatalog(path.join(root, "website/src"));
  const project = await loadProject(path.join(root, "website/src"));
  const before = JSON.stringify(project);
  const input = prepareSite(project, catalog, { publicPathPrefix: "/host/site/" });
  assert.deepEqual(native(input).files, renderSite(project, catalog, { publicPathPrefix: "/host/site/" }));
  assert.equal(JSON.stringify(project), before);
});

test("blank rich-text paragraphs disappear from generated HTML without changing stored content", async () => {
  const catalog = await loadCatalog(path.join(root, "website/src"));
  const project = await loadProject(path.join(root, "website/src"));
  const page = project.pages.find(page => page.id === project.homePageId) ?? project.pages[0];
  page.content = "<p>\u2003&nbsp;<br></p>";
  project.news[0].shortContent = "<p><br></p>";

  const compiled = compileRequest({ project, catalog });
  assert.equal(compiled.project.pages.find(item => item.id === page.id).content, page.content);
  assert.equal(compiled.project.news.find(item => item.id === project.news[0].id).shortContent, "<p><br></p>");
  assert.deepEqual(compiled.files, renderSite(project, catalog));
  const homepage = compiled.files.find(file => file.path === "index.html").html;
  const news = compiled.files.find(file => file.path === "news/index.html").html;
  assert.ok(!homepage.includes(page.content));
  assert.ok(!news.includes("<p><br></p>"));
  assert.ok(!news.includes('<div class="stack rich-content"></div>'));
});

test("landing covers contain one image and a title/subtitle jumbotron; regular pages end with author/date", async () => {
  const catalog = await loadCatalog(path.join(root, "website/src"));
  const project = await loadProject(path.join(root, "website/src"));
  const page = project.pages[0];
  page.templateId = "landing-page";
  page.author = "<Author & Co>";
  page.subtitle = "<A secondary title & more>";
  page.coverMediaId = "layout-cover";
  project.media.push({ id: "layout-cover", filename: "layout-cover.png", mimeType: "image/png", originalName: "Cover.png", size: 1 });
  const input = { project, catalog };
  const compiled = compileRequest(input);
  assert.deepEqual(native(input, "compile").files, compiled.files);
  assert.deepEqual(renderSite(project, catalog), compiled.files);
  const document = new JSDOM(compiled.files.find(file => file.path === "index.html").html).window.document;
  assert.equal(document.querySelector(".jumbotron h1").textContent, page.title);
  assert.equal(document.querySelector(".jumbotron .secondary-title").textContent, page.subtitle);
  assert.ok(document.querySelector(".landing-cover .site-header"));
  assert.equal(document.querySelectorAll('img[src="media/layout-cover.png"]').length, 1);
  assert.ok(document.querySelector(".page-byline").textContent.includes(page.author));
  page.templateId = "reading-page";
  const reading = compileRequest(input);
  assert.deepEqual(native(input, "compile").files, reading.files);
  const readingDocument = new JSDOM(reading.files.find(file => file.path === "index.html").html).window.document;
  assert.equal(readingDocument.querySelector(".landing-cover"), null);
  assert.ok(readingDocument.querySelector(".reading-layout").lastElementChild.matches(".page-byline"));
  assert.equal(readingDocument.querySelector(".page-byline time").getAttribute("datetime"), page.date);
});

test("news listings omit cover images while full articles retain them", async () => {
  const catalog = await loadCatalog(path.join(root, "website/src"));
  const project = await loadProject(path.join(root, "website/src"));
  const item = project.news[0];
  item.coverMediaId = "news-cover";
  project.media.push({ id: "news-cover", filename: "news-cover.png", mimeType: "image/png", originalName: "News cover.png", size: 1 });
  const input = { project, catalog };
  const compiled = compileRequest(input);
  assert.deepEqual(native(input, "compile").files, compiled.files);
  assert.deepEqual(renderSite(project, catalog), compiled.files);
  const listing = new JSDOM(compiled.files.find(file => file.path === "news/index.html").html).window.document;
  assert.ok(listing.querySelector(".news-summary"));
  assert.equal(listing.querySelector(".news-summary .cover-image"), null);
  const article = new JSDOM(compiled.files.find(file => file.path === `news/${item.date}/${item.slug}/index.html`).html).window.document;
  assert.ok(article.querySelector('.cover-image img[src="media/news-cover.png"]'));
  project.pages = [];
  project.homePageId = null;
  const newsOnly = compileRequest(input);
  assert.deepEqual(native(input, "compile").files, newsOnly.files);
  const homepage = new JSDOM(newsOnly.files.find(file => file.path === "index.html").html).window.document;
  assert.ok(homepage.querySelector(".news-summary"));
  assert.equal(homepage.querySelector(".news-summary .cover-image"), null);
});

test("the full C pipeline matches existing normalization, preparation, media and rendered websites", async () => {
  const catalog = await loadCatalog(path.join(root, "website/src"));
  const original = JSON.parse(await readFile(path.join(root, "website/src/content.json"), "utf8"));
  for (const customize of [
    () => {},
    (project) => {
      project.homePageId = project.pages[0].children[0].id;
      project.pages[0].templateId = "landing-page";
      project.pages[0].children[0].templateId = "reading-page";
      project.pages[0].sections.push({ id: "unicode-section", heading: "Héllo & World!", subheading: "  <Ø>  ",
        content: 'Loose <b>bold</b>!<p></p><video src="media/clip.mp4" poster="media/poster.jpg"></video>', asides: [] });
    },
    (project) => { project.pages = []; project.homePageId = null; project.news = []; },
  ]) {
    const project = structuredClone(original);
    customize(project);
    const before = JSON.stringify(project);
    const expected = normalizeProject(project, sanitizeRichText, sanitizeShortText);
    assert.deepEqual(native(project, "normalize").project, expected);
    assert.deepEqual(normalizeRequest(project).project, expected);
    const input = { project, catalog, publicPathPrefix: "/host/site/" };
    const request = prepareSite(expected, catalog, { publicPathPrefix: input.publicPathPrefix });
    assert.deepEqual(native(input, "prepare").renderRequest, request);
    assert.deepEqual(prepareRequest(input).renderRequest, request);
    const compiled = native(input, "compile");
    assert.deepEqual(compiled.project, expected);
    assert.deepEqual(compiled.files, renderSite(expected, catalog, { publicPathPrefix: input.publicPathPrefix }));
    assert.deepEqual(compiled.referencedMedia, referencedMedia(expected, contentWindow));
    assert.deepEqual(compileRequest(input), compiled);
    assert.equal(JSON.stringify(project), before);
  }
});

test("full C generation rejects invalid project data and publishing paths before producing files", async () => {
  const catalog = await loadCatalog(path.join(root, "website/src"));
  const original = JSON.parse(await readFile(path.join(root, "website/src/content.json"), "utf8"));
  for (const change of [
    (project) => { project.pages[0].date = "2026-02-31"; },
    (project) => { project.pages[0].slug = "../private"; },
    (project) => { project.pages[0].slug = "news"; },
    (project) => { project.news.push(structuredClone(project.news[0])); },
    (project) => { project.pages[0].sections[0].asides[0].id = project.pages[0].id; },
    (project) => { project.pages[0].templateId = "news"; },
    (project) => { project.homePageId = "missing"; },
    (project) => { project.pages[0].title = "Before\u0000after"; },
    (project) => { project.media = [{ id: "bad-media", filename: "../secret.jpg", mimeType: "image/jpeg", originalName: "", size: 10 }]; },
  ]) {
    const project = structuredClone(original);
    change(project);
    const input = { project, catalog };
    assert.ok(native(input, "compile").error);
    assert.throws(() => compileRequest(input));
  }
  for (const publicPathPrefix of ["../private", "/site//private/", "https://example.com/", "/site/?x=1", 17]) {
    const input = { project: original, catalog, publicPathPrefix };
    assert.ok(native(input, "compile").error);
    assert.throws(() => compileRequest(input));
  }
  assert.ok(native("{invalid", "normalize").error);
  const literal = structuredClone(original);
  literal.pages[0].title = "Literal \\u0000 stays text";
  assert.equal(normalizeRequest(literal).project.pages[0].title, literal.pages[0].title);
});

test("templates control navigation, footer, headings, sidebars, covers and news without renderer HTML", async () => {
  const catalog = await loadCatalog(path.join(root, "website/src"));
  const project = await loadProject(path.join(root, "website/src"));
  const sources = templateSources(catalog);
  for (const name of ["site-header", "breadcrumbs", "subpage-navigation", "with-asides", "section", "aside", "news-summary", "cover-image", "rich-content"]) {
    const key = `webeasy_templates/components/${name}.html`;
    sources[key] = `<div data-template="${name}">${sources[key]}</div>`;
  }
  sources["webeasy_templates/components/site-footer.html"] = "<footer>Custom footer</footer>";
  const updated = loadTemplateSources(catalog, sources);
  const files = renderSite(project, updated);
  const page = new JSDOM(files.find((file) => file.path === "about/index.html").html).window.document;
  for (const name of ["site-header", "subpage-navigation", "with-asides", "section", "aside", "rich-content"]) {
    assert.ok(page.querySelector(`[data-template="${name}"]`), name);
  }
  for (const file of files) assert.ok(file.html.includes("<footer>Custom footer</footer>"));
  const news = new JSDOM(files.find((file) => file.path === "news/index.html").html).window.document;
  assert.equal(news.querySelectorAll('[data-template="news-summary"]').length, 3);
  sources["webeasy_templates/templates/page.html"] =
    "<h1>{{title}}</h1>{{#sections}}<section data-custom><h2>{{heading}}</h2>{{{html}}}{{#asides}}<p>{{heading}}</p>{{/asides}}</section>{{/sections}}";
  sources["webeasy_templates/templates/news-index.html"] =
    "<h1>All stories</h1>{{#allItems}}{{>news-summary}}{{/allItems}}";
  const structured = loadTemplateSources(catalog, sources);
  const changed = renderSite(project, structured);
  const custom = new JSDOM(changed.find((file) => file.path === "about/index.html").html).window.document;
  assert.ok(custom.querySelector("section[data-custom] h2"));
  const allNews = new JSDOM(changed.find((file) => file.path === "news/index.html").html).window.document;
  assert.equal(allNews.querySelectorAll("article").length, project.news.length);
});

test("legacy section and aside source overrides retain their generated headings", async () => {
  const catalog = await loadCatalog(path.join(root, "website/src"));
  const project = await loadProject(path.join(root, "website/src"));
  const sources = templateSources(catalog);
  sources["webeasy_templates/components/section.html"] =
    '<section data-legacy-section aria-labelledby="{{headingId}}">{{{content}}}</section>';
  sources["webeasy_templates/components/aside.html"] = '<aside data-legacy-aside>{{{content}}}</aside>';
  const updated = loadTemplateSources(catalog, sources);
  const page = new JSDOM(renderSite(project, updated).find((file) => file.path === "about/index.html").html).window.document;
  assert.equal(page.querySelector("[data-legacy-section] > header > h2").textContent, project.pages[0].sections[0].heading);
  assert.ok(page.querySelector("[data-legacy-aside] > h3"));
});

test("the project language sets lang, labels and month names in both renderers", async () => {
  const catalog = await loadCatalog(path.join(root, "website/src"));
  const project = await loadProject(path.join(root, "website/src"));
  project.language = "nb";
  const input = { project, catalog };
  const compiled = compileRequest(input);
  assert.deepEqual(native(input, "compile").files, compiled.files);
  assert.deepEqual(renderSite(normalizeProject(project, sanitizeRichText, sanitizeShortText), catalog), compiled.files);
  const month = compiled.files.find(file => /^news\/\d{4}\/\d{2}\/index\.html$/.test(file.path)).html;
  assert.match(month, /<html lang="nb">/);
  assert.match(month, />Nyheter</);
  assert.match(month, /<h2>Arkiv<\/h2>/);
  assert.match(month, /November 2026/);
  assert.throws(() => compileRequest({ project: { ...project, language: "xx" }, catalog }), /supported website language/);
});

test("a custom news label replaces the News name in both renderers", async () => {
  const catalog = await loadCatalog(path.join(root, "website/src"));
  const project = await loadProject(path.join(root, "website/src"));
  project.newsLabel = "  Journal ";
  const input = { project, catalog };
  const compiled = compileRequest(input);
  assert.deepEqual(native(input, "compile").files, compiled.files);
  const paths = compiled.files.map(file => file.path);
  assert.ok(paths.includes("journal/index.html") && paths.some(item => /^journal\/\d{4}\/index\.html$/.test(item)));
  assert.ok(!paths.some(item => item.startsWith("news/")));
  const listing = compiled.files.find(file => file.path === "journal/index.html").html;
  assert.match(listing, /href="journal\/"/);
  assert.match(listing, /<title>Journal<\/title>/);
  assert.match(listing, />Journal<\/a>/);
  assert.match(listing, /<h1>Journal<\/h1>/);
  assert.doesNotMatch(listing, />News</);
});

test("the news folder is a lowercase transliterated slug of the label and cannot clash with a page", async () => {
  const catalog = await loadCatalog(path.join(root, "website/src"));
  const project = await loadProject(path.join(root, "website/src"));
  project.newsLabel = "Dagbok på Øya!";
  const input = { project, catalog };
  const compiled = compileRequest(input);
  assert.deepEqual(native(input, "compile").files, compiled.files);
  assert.ok(compiled.files.some(file => file.path === "dagbok-pa-oya/index.html"));
  project.newsLabel = project.pages[0].slug;
  assert.throws(() => compileRequest(input), /conflicts with the news section name/);
  assert.match(native(input, "compile").error, /conflicts with the news section name/);
});
