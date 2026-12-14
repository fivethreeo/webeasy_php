import SwiftUI
import WebKit

struct WebsitePreview: UIViewRepresentable {
    let path: String
    var resourceRoot: URL? = nil

    func makeCoordinator() -> Coordinator {
        Coordinator()
    }

    func makeUIView(context: Context) -> WKWebView {
        let view = WKWebView()
        view.navigationDelegate = context.coordinator
        // Published pages have no background of their own; keep the preview light like a browser, not dark-mode black.
        view.overrideUserInterfaceStyle = .light
        view.isOpaque = true
        view.backgroundColor = .white
        view.scrollView.backgroundColor = .white
        return view
    }

    func updateUIView(_ view: WKWebView, context: Context) {
        guard let base = resourceRoot ?? Bundle.main.url(forResource: "Website", withExtension: nil) else { return }
        // WebKit checks the real path (/private/var/...), which Foundation's resolvingSymlinksInPath strips back to /var.
        let root = Self.realURL(base)
        // standardizedFileURL would strip /private again, so resolve the file itself with realpath.
        let url = Self.realURL(root.appendingPathComponent(path))
        guard url.path.hasPrefix(root.path + "/") else {
            return
        }
        context.coordinator.root = root
        context.coordinator.homePath = resourceRoot == nil ? "home.html" : "index.html"
        if context.coordinator.loadedPath != path {
            context.coordinator.loadedPath = path
            view.loadFileURL(url, allowingReadAccessTo: root)
        }
    }

    static func realURL(_ url: URL) -> URL {
        guard let resolved = realpath(url.path, nil) else { return url.standardizedFileURL }
        defer { free(resolved) }
        return URL(fileURLWithPath: String(cString: resolved))
    }

    @MainActor
    final class Coordinator: NSObject, WKNavigationDelegate {
        var root: URL?
        var loadedPath: String?
        var homePath = "index.html"

        private func show(_ webView: WKWebView, _ error: Error) {
            let message = error.localizedDescription
                .replacingOccurrences(of: "&", with: "&amp;").replacingOccurrences(of: "<", with: "&lt;")
            webView.loadHTMLString("<meta name=viewport content='width=device-width'><body style='font:16px -apple-system;padding:24px'>"
                + "<h3>Preview failed</h3><p>\(message)</p>", baseURL: nil)
        }

        func webView(_ webView: WKWebView, didFail navigation: WKNavigation!, withError error: Error) { show(webView, error) }
        func webView(_ webView: WKWebView, didFailProvisionalNavigation navigation: WKNavigation!, withError error: Error) {
            if (error as NSError).code != NSURLErrorCancelled { show(webView, error) }
        }

        func webView(
            _ webView: WKWebView,
            decidePolicyFor navigationAction: WKNavigationAction,
            decisionHandler: @escaping (WKNavigationActionPolicy) -> Void
        ) {
            guard let url = navigationAction.request.url, let root else { decisionHandler(.cancel); return }
            if navigationAction.navigationType == .linkActivated {
                if ["https", "http", "mailto", "tel"].contains(url.scheme ?? "") {
                    decisionHandler(.cancel)
                    UIApplication.shared.open(url)
                    return
                }
                if url.isFileURL && url.path == "/" {
                    decisionHandler(.cancel)
                    webView.loadFileURL(root.appendingPathComponent(homePath), allowingReadAccessTo: root)
                    return
                }
            }
            if url.isFileURL && WebsitePreview.realURL(url).path == root.path {
                decisionHandler(.cancel)
                webView.loadFileURL(root.appendingPathComponent(homePath), allowingReadAccessTo: root)
                return
            }
            guard url.isFileURL,
                  WebsitePreview.realURL(url).path.hasPrefix(root.path + "/") else {
                decisionHandler(.cancel)
                return
            }
            if url.hasDirectoryPath {
                decisionHandler(.cancel)
                webView.loadFileURL(url.appendingPathComponent("index.html"), allowingReadAccessTo: root)
            } else { decisionHandler(.allow) }
        }
    }
}
