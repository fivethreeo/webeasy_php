import createDOMPurify from "dompurify";

export function previewServer(value, location) {
  const url = new URL(value);
  const loopback = ["localhost", "127.0.0.1", "[::1]"].includes(url.hostname);
  if ((url.protocol !== "https:" && !(loopback && url.origin === location.origin && url.protocol === "http:"))
    || url.username || url.password || url.search || url.hash
    || !/^\/(?:[a-zA-Z0-9_-]+(?:\/[a-zA-Z0-9_-]+)*\/?)?$/.test(url.pathname)) {
    throw new Error("Enter an HTTPS Webeasy API URL without credentials, a query, or a fragment.");
  }
  if (!url.pathname.endsWith("/")) url.pathname += "/";
  return url;
}

export async function previewRequest(server, route, { token, data, method = "POST" } = {}) {
  const headers = { Accept: "application/json" };
  if (token) headers.Authorization = `Bearer ${token}`;
  if (data !== undefined) headers["Content-Type"] = "application/json";
  const response = await fetch(new URL(route, server), {
    method, headers, body: data === undefined ? undefined : JSON.stringify(data),
    credentials: "omit", redirect: "error", cache: "no-store", referrerPolicy: "no-referrer",
  }).catch(() => { throw new Error("Cannot connect to the Webeasy server. Check its URL and browser editor access."); });
  if (!response.headers.get("Content-Type")?.includes("application/json")) {
    throw new Error("That URL did not return a Webeasy API response.");
  }
  const result = await response.json();
  if (!response.ok) {
    const error = new Error(result?.error || "The Webeasy server could not complete the request.");
    error.status = response.status;
    throw error;
  }
  return result;
}

export function previewFragment(html, window) {
  const body = window.document.createElement("template");
  body.innerHTML = html;
  return createDOMPurify(window).sanitize(body.content, {
    ALLOWED_TAGS: ["main", "header", "footer", "nav", "section", "article", "aside", "div", "span",
      "h1", "h2", "h3", "h4", "h5", "h6", "p", "br", "hr", "strong", "em", "i", "b", "s", "strike", "del",
      "u", "blockquote", "pre", "code", "ul", "ol", "li", "dl", "dt", "dd", "figure", "figcaption",
      "img", "video", "source", "a", "small", "time", "details", "summary", "table", "thead", "tbody", "tr", "th", "td"],
    ALLOWED_ATTR: ["class", "id", "href", "src", "poster", "alt", "title", "width", "height", "controls",
      "playsinline", "preload", "loading", "type", "datetime", "open", "lang", "dir"],
    ALLOW_DATA_ATTR: false, RETURN_DOM_FRAGMENT: true,
  });
}

export function isolatedPreview(html, server, window) {
  const { document, location } = window;
  const clean = previewFragment(html, window);
  const website = new URL(server.pathname.endsWith("/api/") ? "../" : "./", server);
  for (const link of clean.querySelectorAll("a[href]")) {
    if (!/^#[a-zA-Z0-9_-]+$/.test(link.getAttribute("href"))) link.removeAttribute("href");
  }
  for (const node of clean.querySelectorAll("[src], [poster]")) {
    for (const key of ["src", "poster"]) {
      if (!node.hasAttribute(key)) continue;
      const path = node.getAttribute(key);
      if (!/^(?:media|assets)\/[a-zA-Z0-9][a-zA-Z0-9._/-]*$/.test(path)
        || /(?:^|\/)\.{1,2}(?:\/|$)/.test(path)) {
        node.removeAttribute(key);
        continue;
      }
      node.setAttribute(key, new URL(path, website).href);
    }
  }
  const body = document.createElement("template");
  body.content.append(clean);
  const css = new URL("assets/site.css", location);
  const head = document.createElement("template");
  const policy = document.createElement("meta");
  policy.httpEquiv = "Content-Security-Policy";
  policy.content = `default-src 'none'; style-src ${css.href}; img-src ${website.origin}; media-src ${website.origin}; base-uri 'none'; form-action 'none'`;
  const referrer = document.createElement("meta");
  referrer.name = "referrer";
  referrer.content = "no-referrer";
  const style = document.createElement("link");
  style.rel = "stylesheet";
  style.href = css.href;
  head.content.append(policy, referrer, style);
  return `<!doctype html><html><head>${head.innerHTML}</head><body>${body.innerHTML}</body></html>`;
}
