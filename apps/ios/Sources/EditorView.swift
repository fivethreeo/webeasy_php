import SwiftUI
import WebKit
import UniformTypeIdentifiers
import CoreImage
import CoreImage.CIFilterBuiltins

@MainActor
final class ContentNode: ObservableObject, Identifiable {
    let id: String
    @Published var fields: [String: String]
    @Published var children: [ContentNode]
    @Published var sections: [ContentNode]
    @Published var asides: [ContentNode]

    init(_ record: [String: Any]) {
        id = record["id"] as? String ?? UUID().uuidString
        fields = record.compactMapValues { $0 as? String }
        children = (record["children"] as? [[String: Any]] ?? []).map { ContentNode($0) }
        sections = (record["sections"] as? [[String: Any]] ?? []).map { ContentNode($0) }
        asides = (record["asides"] as? [[String: Any]] ?? []).map { ContentNode($0) }
    }

    var json: [String: Any] {
        var result: [String: Any] = fields
        result["id"] = id
        result["children"] = children.map(\.json)
        result["sections"] = sections.map(\.json)
        result["asides"] = asides.map(\.json)
        return result
    }

    func restore(_ record: [String: Any]) {
        func nodes(_ key: String, _ existing: [ContentNode]) -> [ContentNode] {
            let byID = Dictionary(uniqueKeysWithValues: existing.map { ($0.id, $0) })
            return (record[key] as? [[String: Any]] ?? []).map { item in
                if let id = item["id"] as? String, let node = byID[id] { node.restore(item); return node }
                return ContentNode(item)
            }
        }
        children = nodes("children", children)
        sections = nodes("sections", sections)
        asides = nodes("asides", asides)
        fields = record.compactMapValues { $0 as? String }
    }
}

enum ContentKind: Hashable { case page, news, section, aside }

private struct ContentRoute: Hashable {
    enum RichText: Hashable { case body, short }

    let node: ContentNode
    let kind: ContentKind
    var richText: RichText? = nil

    static func == (lhs: Self, rhs: Self) -> Bool {
        lhs.node === rhs.node && lhs.kind == rhs.kind && lhs.richText == rhs.richText
    }

    func hash(into hasher: inout Hasher) {
        hasher.combine(ObjectIdentifier(node))
        hasher.combine(kind)
        hasher.combine(richText)
    }
}

@MainActor
private func endEditing() {
    UIApplication.shared.sendAction(#selector(UIResponder.resignFirstResponder), to: nil, from: nil, for: nil)
}

struct NativePreview: Identifiable {
    let id = UUID()
    let root: URL
    let path: String
    let temporary: Bool
}

@MainActor
final class NativeEditorModel: NSObject, ObservableObject, WKNavigationDelegate {
    @Published var pages: [ContentNode] = []
    @Published var news: [ContentNode] = []
    @Published var status = ""
    @Published var ready = false
    @Published var unsaved = false
    @Published var advancedUI = UserDefaults.standard.bool(forKey: "advancedUI") {
        didSet { UserDefaults.standard.set(advancedUI, forKey: "advancedUI") }
    }
    @Published var busy = false
    @Published var preview: NativePreview?
    @Published var homePageID: String?
    @Published var language = "en"
    @Published var newsLabel = ""
    @Published private(set) var store: ContentStore?
    @Published var catalog: Catalog?
    @Published private(set) var contentTimes: [String: [String: Double]] = [:]
    private var media: [[String: Any]] = []
    private let generator = WKWebView()
    private var revision = 0
    private var savedNodes: [String: Data] = [:]
    private var savedHomePageID: String?
    private var savedProject: Data?
    private var publishedProject: Data?
    private var automaticSlugs: Set<String> = []

    func connect(server: String, username: String, password: String, invitation: String?) async -> (String, String)? {
        guard !busy else { return nil }
        busy = true; status = ""
        defer { busy = false }
        var api: SharedApi?
        var joined: String?
        do {
            let invite = try invitation.map(SharedApi.invitation)
            let remote = try invite?.0 ?? SharedApi(server)
            api = remote
            joined = try await Task.detached { () -> String? in
                if let (_, token) = invite { return try remote.accept(token, password: password) }
                try remote.signIn(username.trimmingCharacters(in: .whitespacesAndNewlines), password)
                return nil
            }.value
            let (connected, data, published) = try await Task.detached {
                let store = try ContentStore(api: remote)
                let data = try JSONSerialization.data(withJSONObject: store.project())
                return (store, data, try store.publishedSnapshot())
            }.value
            guard let project = try JSONSerialization.jsonObject(with: data) as? [String: Any] else {
                throw ContentError.invalid("Invalid shared-site data.")
            }
            catalog = try Catalog.load(sources: connected.templateSources())
            savedProject = data
            contentTimes = project["contentTimes"] as? [String: [String: Double]] ?? [:]
            publishedProject = published
            pages = (project["pages"] as? [[String: Any]] ?? []).map { ContentNode($0) }
            news = (project["news"] as? [[String: Any]] ?? []).map { ContentNode($0) }
            homePageID = project["homePageId"] as? String ?? pages.first?.id
            language = project["language"] as? String ?? "en"
            newsLabel = project["newsLabel"] as? String ?? ""
            savedNodes = try snapshot()
            savedHomePageID = homePageID
            media = project["media"] as? [[String: Any]] ?? []
            UserDefaults.standard.set(remote.address, forKey: "sharedServer")
            unsaved = false
            store = connected
            generator.navigationDelegate = self
            generator.loadFileURL(connected.websiteRoot.appendingPathComponent("generator.html"), allowingReadAccessTo: connected.websiteRoot)
        } catch {
            if let api {
                Task.detached { api.signOut() }
                if let joined {
                    status = "Account created. Sign in as \(joined) to retry loading the site."
                    return (api.address, joined)
                }
            }
            status = error.localizedDescription
        }
        return nil
    }

    func signOut() {
        guard !busy, let api = store?.api else { return }
        clearSession(message: "")
        Task.detached { api.signOut() }
    }

    func deleteAccount() async -> Bool {
        guard !busy, let api = store?.api else { return false }
        busy = true
        defer { busy = false }
        do {
            try await Task.detached { try api.deleteAccount() }.value
            clearSession(message: ui("Your account was deleted."))
            return true
        } catch {
            status = error.localizedDescription
            return false
        }
    }

    private func clearSession(message: String) {
        store = nil
        ready = false
        unsaved = false
        automaticSlugs.removeAll()
        generator.stopLoading()
        pages = []; news = []; media = []; catalog = nil; preview = nil; contentTimes = [:]
        savedNodes = [:]; savedProject = nil; publishedProject = nil
        status = message
    }

    func webView(_ webView: WKWebView, didFinish navigation: WKNavigation!) {
        guard store != nil else { return }
        ready = true
        status = "Connected to the shared site."
    }

    var newsPath: String {
        let map: [Character: String] = ["æ": "ae", "Æ": "ae", "ø": "o", "Ø": "o", "å": "a", "Å": "a"]
        let slug = newsLabel.map { c -> String in
            if let mapped = map[c] { return mapped }
            guard c.isASCII, c.isLetter || c.isNumber else { return "-" }
            return c.lowercased()
        }.joined().split(separator: "-", omittingEmptySubsequences: true).joined(separator: "-")
        return slug.isEmpty ? "news" : slug
    }

    func mediaImage(_ id: String) -> UIImage? {
        guard let filename = media.first(where: { $0["id"] as? String == id })?["filename"] as? String,
              let directory = store?.mediaDirectory else { return nil }
        return UIImage(contentsOfFile: directory.appendingPathComponent(filename).path)
    }

    func changed() {
        if homePageID == nil || pagePath(homePageID!) == nil { homePageID = pages.first?.id }
        revision += 1
        unsaved = true
        status = "Unsaved changes."
    }

    func removePages(_ ids: Set<String>) {
        func prune(_ nodes: [ContentNode]) -> [ContentNode] {
            nodes.filter { !ids.contains($0.id) }.map { node in node.children = prune(node.children); return node }
        }
        pages = prune(pages)
        changed()
    }

    func addNode(news isNews: Bool) {
        let node = newNode(isNews ? .news : .page, siblings: isNews ? self.news : pages, rootPage: !isNews)
        if isNews { news.append(node) } else { pages.append(node) }
        changed()
    }

    private func nodeData(_ node: ContentNode) throws -> Data {
        var record = node.json
        record["_homepage"] = node.id == homePageID
        return try JSONSerialization.data(withJSONObject: record, options: .sortedKeys)
    }
    private func snapshot() throws -> [String: Data] {
        var result: [String: Data] = [:]
        func collect(_ nodes: [ContentNode]) throws {
            for node in nodes {
                result[node.id] = try nodeData(node)
                try collect(node.children); try collect(node.sections); try collect(node.asides)
            }
        }
        try collect(pages); try collect(news)
        return result
    }
    func hasChanges(_ node: ContentNode) -> Bool { savedNodes[node.id] != (try? nodeData(node)) }
    func discard(_ node: ContentNode) {
        if node.id == homePageID || node.id == savedHomePageID { homePageID = savedHomePageID }
        if let data = savedNodes[node.id],
           let record = try? JSONSerialization.jsonObject(with: data) as? [String: Any] {
            node.restore(record)
        } else {
            func remove(_ nodes: inout [ContentNode]) {
                nodes.removeAll { $0.id == node.id }
                for item in nodes { remove(&item.children); remove(&item.sections); remove(&item.asides) }
            }
            remove(&pages); remove(&news)
        }
        changed()
        status = "Changes discarded."
    }

    func registerMedia(_ record: [String: Any]) {
        if !media.contains(where: { $0["id"] as? String == record["id"] as? String }) { media.append(record) }
    }

    func newNode(_ kind: ContentKind, siblings: [ContentNode], rootPage: Bool = false) -> ContentNode {
        let prefix = kind == .news ? "news" : "page"
        let formatter = DateFormatter()
        formatter.locale = Locale(identifier: "en_US_POSIX")
        formatter.dateFormat = "yyyy-MM-dd"
        let node = ContentNode(["id": UUID().uuidString, "title": "New \(prefix)", "menuTitle": "New page",
                            "date": formatter.string(from: Date()),
                            "heading": kind == .section ? "New section" : "", "content": "<p></p>", "shortContent": "<p></p>"])
        node.fields["slug"] = ContentSlugs.generated("New \(prefix)", news: kind == .news, record: node.fields,
                                                    siblings: siblings.map(\.fields), rootPage: rootPage)
        if kind == .page || kind == .news { automaticSlugs.insert(node.id) }
        return node
    }

    func updateText(_ node: ContentNode, kind: ContentKind, key: String, value: String) {
        if key == "slug" { automaticSlugs.remove(node.id) }
        let source = kind == .page ? "menuTitle" : kind == .news ? "title" : nil
        var siblings: [ContentNode] = []
        var rootPage = false
        let automatic = automaticSlugs.contains(node.id) && savedNodes[node.id] == nil
        if automatic && key == source {
            if kind == .news { siblings = news }
            else {
                func find(_ nodes: [ContentNode]) -> [ContentNode]? {
                    if nodes.contains(where: { $0.id == node.id }) { return nodes }
                    for item in nodes { if let found = find(item.children) { return found } }
                    return nil
                }
                siblings = find(pages) ?? []
                rootPage = pages.contains { $0.id == node.id }
            }
        }
        var fields = node.fields
        ContentSlugs.update(&fields, source: source, key: key, value: value, automatic: automatic,
                            siblings: siblings.map(\.fields), rootPage: rootPage)
        node.fields = fields
        changed()
    }

    private func resolveSlugConflicts() {
        let savedIDs = Set(savedNodes.keys)
        var resolved = false
        func resolve(_ nodes: [ContentNode], rootPage: Bool = false, news: Bool = false) {
            let records = ContentSlugs.resolve(nodes.map(\.fields), savedIDs: savedIDs, rootPage: rootPage, news: news)
            for (node, record) in zip(nodes, records) where node.fields["slug"] != record["slug"] {
                node.fields["slug"] = record["slug"]; resolved = true
            }
        }
        func collect(_ nodes: [ContentNode], root: Bool) {
            resolve(nodes, rootPage: root)
            for node in nodes { collect(node.children, root: false) }
        }
        collect(pages, root: true)
        resolve(news, news: true)
        if resolved { changed() }
    }

    private var project: [String: Any] {
        ["version": 1, "homePageId": homePageID.map { $0 as Any } ?? NSNull(), "language": language, "newsLabel": newsLabel, "pages": pages.map(\.json), "news": news.map(\.json), "media": media]
    }

    private func generatePreview() async throws -> [String: Any] {
        guard let store else { throw ContentError.invalid("Storage unavailable.") }
        let data = try JSONSerialization.data(withJSONObject: project)
        let rendered = try await Task.detached { try store.render(data) }.value
        guard let output = try JSONSerialization.jsonObject(with: rendered) as? [String: Any] else {
            throw ContentError.invalid("Cannot generate website content.")
        }
        return output
    }

    func changes(published: Bool) async throws -> [ProjectChange]? {
        guard ready, !busy else { throw ContentError.invalid("Wait for the current operation to finish.") }
        guard let baseline = published ? publishedProject : savedProject else { return nil }
        let input: [String: Any] = ["before": try JSONSerialization.jsonObject(with: baseline), "after": project]
        let serialized = String(decoding: try JSONSerialization.data(withJSONObject: input), as: UTF8.self)
        let argument = try JSONSerialization.data(withJSONObject: serialized, options: .fragmentsAllowed)
        let result = try await generator.evaluateJavaScript(
            "window.WebeasyGenerator.changes(\(String(decoding: argument, as: UTF8.self)))")
        guard let serialized = result as? String, let data = serialized.data(using: .utf8),
              let output = try JSONSerialization.jsonObject(with: data) as? [String: Any] else {
            throw ContentError.invalid("Cannot compare content.")
        }
        if let error = output["error"] as? String { throw ContentError.invalid(error) }
        return try JSONDecoder().decode([ProjectChange].self,
            from: JSONSerialization.data(withJSONObject: output["changes"]!))
    }

    func save(afterSaved: (() -> Void)? = nil) {
        guard !busy, ready, let store, store.api.role != "viewer" else { return }
        endEditing()
        resolveSlugConflicts()
        busy = true
        let savedRevision = revision
        Task {
            defer { busy = false }
            do {
                let nodes = try snapshot()
                let savedHome = homePageID
                let draft = try JSONSerialization.data(withJSONObject: project)
                let data = try await Task.detached { try store.save(draft) }.value
                if let saved = try JSONSerialization.jsonObject(with: data) as? [String: Any] {
                    contentTimes = saved["contentTimes"] as? [String: [String: Double]] ?? [:]
                }
                savedNodes = nodes
                automaticSlugs.subtract(nodes.keys)
                savedHomePageID = savedHome
                savedProject = data
                publishedProject = data
                if savedRevision == revision { unsaved = false }
                status = savedRevision == revision ? "Saved and published." : "More recent changes remain unsaved."
                if savedRevision == revision { afterSaved?() }
            } catch { status = error.localizedDescription }
        }
    }

    func site(_ path: String?, export: Bool) {
        guard !busy, ready, let store else { return }
        busy = true
        Task {
            defer { busy = false }
            do {
                let output = try await generatePreview()
                let data = try JSONSerialization.data(withJSONObject: output)
                let directory = try await Task.detached {
                    guard let output = try JSONSerialization.jsonObject(with: data) as? [String: Any],
                          let files = output["files"] as? [[String: Any]],
                          let references = output["referencedMedia"] as? [String] else { throw ContentError.invalid("Invalid website.") }
                    return try store.exportSite(files, references: references)
                }.value
                if export {
                    preview = NativePreview(root: directory, path: "", temporary: true)
                    status = "Website ready to export."
                } else {
                    preview = NativePreview(root: directory, path: path ?? "index.html", temporary: true)
                }
            } catch { status = error.localizedDescription }
        }
    }

    func contentTimestamp(_ id: String, news: Bool, field: String) -> Date? {
        guard let millis = contentTimes["\(news ? "news" : "page"):\(id)"]?[field] else { return nil }
        return Date(timeIntervalSince1970: millis / 1000)
    }

    func pagePath(_ id: String) -> String? {
        func find(_ nodes: [ContentNode], _ prefix: String) -> String? {
            for node in nodes {
                let route = prefix + (node.fields["slug"] ?? "") + "/"
                if node.id == id { return route + "index.html" }
                if let result = find(node.children, route) { return result }
            }
            return nil
        }
        return find(pages, "")
    }
}

@MainActor
private struct SharedSignIn: View {
    @ObservedObject var model: NativeEditorModel
    @State private var server = UserDefaults.standard.string(forKey: "sharedServer") ?? SharedSignIn.defaultServer

    private static var defaultServer: String {
        #if WEBEASY_SIDESTORE
        return "https://webeasy.cavabonga.no/api/"
        #else
        return ""
        #endif
    }
    @State private var username = ""
    @State private var password = ""
    @State private var invitation = ""
    @State private var joining = false
    @State private var source: QRImageSource?

    var body: some View {
        let inviteServer = joining ? (try? SharedApi.invitation(invitation).0.address) : nil
        NavigationStack {
            Form {
                if joining {
                    TextField("Paste invitation link", text: $invitation)
                        .textInputAutocapitalization(.never).autocorrectionDisabled().keyboardType(.URL)
                    if UIImagePickerController.isSourceTypeAvailable(.camera) {
                        Button("Take a QR picture") { source = .camera }
                    }
                    Button("Read QR from picture") { source = .picture }
                    if let inviteServer { Text("\(ui("Join server")): \(inviteServer)") }
                } else {
                    TextField("Server HTTPS URL", text: $server)
                        .textInputAutocapitalization(.never).autocorrectionDisabled().keyboardType(.URL)
                    TextField("Username", text: $username)
                        .textInputAutocapitalization(.never).autocorrectionDisabled().textContentType(.username)
                }
                SecureField(ui(joining ? "Choose a password" : "Password"), text: $password)
                    .textContentType(joining ? .newPassword : .password)
                Button(ui(joining ? "Accept invitation" : "Sign in")) {
                    let secret = password
                    password = ""
                    Task {
                        if let (address, account) = await model.connect(server: server, username: username,
                                password: secret, invitation: joining ? invitation : nil) {
                            server = address; username = account; invitation = ""; joining = false
                        }
                    }
                }.disabled(password.isEmpty || (joining ? inviteServer == nil : server.isEmpty || username.isEmpty))
                Button(ui(joining ? "Back to sign in" : "Accept an invitation")) {
                    joining.toggle(); password = ""; invitation = ""; model.status = ""
                }
                let contact = try? SharedApi(joining ? (inviteServer ?? "") : server)
                NavigationLink("Privacy policy") { PrivacyPolicy() }
                if let contact {
                    NavigationLink("Support") {
                        Form { SharedContact(address: contact.address) }
                            .navigationTitle("Support")
                    }
                }
                if model.busy { ProgressView() }
                if !model.status.isEmpty { Text(ui(model.status)) }
            }
            .navigationTitle("Webeasy")
            .disabled(model.busy)
            .sheet(item: $source) { source in
                QRPicturePicker(source: source) { result in
                    self.source = nil
                    do {
                        let link = try result.get()
                        _ = try SharedApi.invitation(link)
                        invitation = link
                        model.status = ""
                    } catch { model.status = error.localizedDescription }
                }
            }
        }
    }
}

@MainActor
private struct SharedContact: View {
    let address: String
    @State private var email: URL?

    var body: some View {
        Group {
            if let email { Link("Email support", destination: email) }
        }
        .task(id: address) {
            email = nil
            let supportEmail = try? await Task.detached { try SharedApi(address).supportEmail() }.value
            guard !Task.isCancelled else { return }
            email = supportEmail
        }
    }
}

private struct PrivacyPolicy: View {
    var body: some View {
        List {
            Section("Account and site data") {
                Text("Webeasy sends your sign-in details, edits, and uploaded media to the Webeasy server you choose. Your server manages your account and access to the shared site.")
            }
            Section("Device access") {
                Text("The app remembers your server address and editor preferences on your device. It uses the camera or selected photos only when you choose to scan an invitation or add media.")
            }
            Section("Publishing and backups") {
                Text("Saving publishes your site content and referenced media to the website. Your site operator manages server logs and backups. Contact them about how long they keep that data.")
            }
            Section("Delete your account") {
                Text("To delete your account, sign in and choose Delete account in Settings. This revokes your sessions but does not remove shared website content. Contact your site operator for other privacy requests.")
            }
            Section("App privacy contact") {
                Text(verbatim: "privacy@cavabonga.no").textSelection(.enabled)
            }
        }
        .navigationTitle("Privacy policy")
    }
}

@MainActor
struct EditorView: View {
    @StateObject private var model = NativeEditorModel()
    @State private var pageRoutes: [ContentRoute] = []
    @State private var newsRoutes: [ContentRoute] = []
    @State private var inviteUsername = ""
    @State private var inviteRole = "editor"
    @State private var accounts: SharedApi.Users?
    @State private var removeUser: SharedApi.User?
    @State private var usersStatus = ""
    @State private var pageTitle = ""
    @State private var pageDate: ContentDateFilter?
    @State private var newsTitle = ""
    @State private var newsDate: ContentDateFilter?
    @State private var pickingPageDate = false
    @State private var pickingNewsDate = false
    @Environment(\.locale) private var locale
    @State private var issuedInvitation: IssuedInvitation?
    @State private var confirmSignOut = false
    @State private var confirmDeleteAccount = false

    var body: some View {
        if model.store == nil {
            SharedSignIn(model: model)
        } else {
            tabs
                .sheet(item: $issuedInvitation) { invitation in
                    NavigationStack {
                        Form {
                            if let qr = invitation.qr {
                                Image(decorative: qr, scale: 1)
                                    .interpolation(.none).resizable().scaledToFit()
                                    .frame(maxWidth: 240).padding(16).background(.white)
                                    .accessibilityLabel("Invitation QR code")
                            }
                            Text("Scan in Webeasy or share the link. It expires after 24 hours or after one use.")
                            ShareLink(item: invitation.link) { Label("Share link", systemImage: "square.and.arrow.up") }
                        }
                        .navigationTitle("Webeasy invitation")
                        .toolbar { Button("Done") { issuedInvitation = nil } }
                    }
                }
        }
    }

    private struct IssuedInvitation: Identifiable {
        let id = UUID()
        let link: String
        var qr: CGImage? {
            let filter = CIFilter.qrCodeGenerator()
            filter.message = Data(link.utf8)
            guard let image = filter.outputImage else { return nil }
            return CIContext().createCGImage(image, from: image.extent)
        }
    }

    private var tabs: some View {
        TabView {
            contentList(news: false, path: $pageRoutes).tabItem { Label("Pages", systemImage: "doc") }
            contentList(news: true, path: $newsRoutes).tabItem { Label("News", systemImage: "newspaper") }
            settings().tabItem { Label("Settings", systemImage: "gearshape") }
            ChangesView(model: model).tabItem { Label("Changes", systemImage: "list.bullet.rectangle") }
            if model.store?.api.role == "admin" {
                users().tabItem { Label("Users", systemImage: "person.2") }
            }
        }
        .sheet(item: $model.preview) { item in
            if item.path.isEmpty {
                ExportFolder(directory: item.root, finished: { model.preview = nil })
                    .onDisappear { try? FileManager.default.removeItem(at: item.root) }
            } else {
                PreviewSheet(item: item) { model.preview = nil }
                .onDisappear { if item.temporary { try? FileManager.default.removeItem(at: item.root) } }
            }
        }
    }

    private struct PageRow: Identifiable {
        let node: ContentNode, depth: Int, path: String
        var id: String { node.id }
    }

    private func pageRows(_ nodes: [ContentNode], depth: Int, prefix: String) -> [PageRow] {
        nodes.flatMap { node -> [PageRow] in
            let path = prefix + (node.fields["slug"] ?? "")
            return [PageRow(node: node, depth: depth, path: path)] + pageRows(node.children, depth: depth + 1, prefix: path + "/")
        }
    }

    private func contentList(news isNews: Bool, path: Binding<[ContentRoute]>) -> some View {
        let title = isNews ? $newsTitle : $pageTitle
        let date = isNews ? $newsDate : $pageDate
        let pickingDate = isNews ? $pickingNewsDate : $pickingPageDate
        let query = title.wrappedValue.trimmingCharacters(in: .whitespacesAndNewlines)
        let dateFilter = date.wrappedValue
        let filtering = !query.isEmpty || dateFilter != nil
        func timestamp(_ node: ContentNode) -> Date? {
            guard let dateFilter else { return nil }
            return model.contentTimestamp(node.id, news: isNews, field: dateFilter.field.rawValue)
        }
        func matches(_ node: ContentNode) -> Bool {
            guard query.isEmpty || ["title", "menuTitle"].contains(where: {
                node.fields[$0]?.localizedStandardContains(query) == true
            }) else { return false }
            guard let dateFilter else { return true }
            return timestamp(node).map { dateFilter.matches($0) } ?? false
        }
        return NavigationStack(path: path) {
            List {
                Text(ui(model.status))
                Section {
                    TextField("Search titles", text: title)
                    Button {
                        pickingDate.wrappedValue = true
                    } label: {
                        LabeledContent {
                            if let dateFilter { Text(dateFilter.label(locale: locale)) }
                        } label: {
                            Text("Filter by date and time")
                        }
                    }
                    if filtering {
                        Button("Clear filters") { title.wrappedValue = ""; date.wrappedValue = nil }
                    }
                }
                if isNews { Button("Latest three news items") { model.site("\(model.newsPath)/index.html", export: false) } }
                if isNews {
                    let rows = model.news.filter(matches)
                    if filtering && rows.isEmpty { Text("No matching items.") }
                    ForEach(rows) { node in
                        NavigationLink(value: ContentRoute(node: node, kind: .news)) {
                            VStack(alignment: .leading) {
                                Text(node.fields["title"] ?? "Untitled")
                                if let stamp = timestamp(node) {
                                    Text(stamp, format: .dateTime.year().month().day().hour().minute()).foregroundStyle(.secondary)
                                } else if let date = node.fields["date"], !date.isEmpty { Text(date).foregroundStyle(.secondary) }
                            }
                        }
                        .moveDisabled(filtering)
                    }
                    .onDelete { offsets in
                        let ids = Set(offsets.map { rows[$0].id })
                        model.news.removeAll { ids.contains($0.id) }
                        model.changed()
                    }
                    .onMove { source, destination in
                        guard !filtering else { return }
                        model.news.move(fromOffsets: source, toOffset: destination); model.changed()
                    }
                } else {
                    let rows = pageRows(model.pages, depth: 0, prefix: "").filter { matches($0.node) }
                    if filtering && rows.isEmpty { Text("No matching items.") }
                    ForEach(rows) { row in
                        NavigationLink(value: ContentRoute(node: row.node, kind: .page)) {
                            VStack(alignment: .leading, spacing: 2) {
                                Text(row.node.fields["menuTitle"] ?? row.node.fields["title"] ?? "Untitled")
                                Text(row.path).font(.caption).foregroundStyle(.secondary)
                                if let stamp = timestamp(row.node) {
                                    Text(stamp, format: .dateTime.year().month().day().hour().minute()).foregroundStyle(.secondary)
                                } else if let date = row.node.fields["date"], !date.isEmpty { Text(date).foregroundStyle(.secondary) }
                            }
                            .padding(.leading, CGFloat(row.depth) * 20)
                        }
                    }
                    .onDelete { offsets in
                        model.removePages(Set(offsets.map { rows[$0].node.id }))
                    }
                }
            }
            .sheet(isPresented: pickingDate) {
                ContentDatePicker(filter: date)
            }
            .navigationDestination(for: ContentRoute.self) { route in
                let pop = {
                    guard path.wrappedValue.last == route else { return }
                    // UIKit can hang while adjusting scroll insets during an animated pop.
                    var transaction = Transaction(animation: nil)
                    transaction.disablesAnimations = true
                    withTransaction(transaction) { path.wrappedValue.removeLast() }
                }
                if let richText = route.richText {
                    let key = richText == .short ? "shortContent" : "content"
                    let content = Binding(
                        get: { route.node.fields[key] ?? "" },
                        set: { model.updateText(route.node, kind: route.kind, key: key, value: $0) }
                    )
                    NativeRichField(content: content, model: model, paragraphsOnly: richText == .short)
                        .navigationTitle(ui(richText == .short ? "Short content" : route.kind == .news ? "Long content" : "Content"))
                        .navigationBarTitleDisplayMode(.inline)
                        .navigationBarBackButtonHidden(true)
                        .toolbar {
                            ToolbarItem(placement: .topBarLeading) {
                                Button {
                                    endEditing()
                                    pop()
                                } label: { Label("Back", systemImage: "chevron.left") }
                            }
                            ToolbarItem(placement: .topBarTrailing) {
                                Button("Save") { model.save() }.disabled(!model.ready || model.busy)
                            }
                        }
                } else {
                    NativeContentForm(node: route.node, kind: route.kind, model: model, goBack: pop)
                }
            }
            .navigationTitle(ui(isNews ? "News" : "Pages"))
            .globalActions(model)
            .toolbar {
                Button("Export") { model.site(nil, export: true) }.disabled(!model.ready || model.busy)
            }
        }
    }

    private func manageUsers(_ operation: @escaping @Sendable (SharedApi) throws -> SharedApi.Users) {
        guard !model.busy, let api = model.store?.api else { return }
        model.busy = true
        usersStatus = ""
        Task {
            defer { model.busy = false }
            do { accounts = try await Task.detached { try operation(api) }.value }
            catch { usersStatus = error.localizedDescription }
        }
    }

    private func roleLabel(_ role: String) -> String {
        ui(role == "admin" ? "Admin" : role == "editor" ? "Editor" : "Viewer")
    }

    private func users() -> some View {
        NavigationStack {
            List {
                if !usersStatus.isEmpty { Text(ui(usersStatus)) }
                Section("Users") {
                    ForEach(accounts?.users ?? []) { user in
                        VStack(alignment: .leading) {
                            Text(user.username)
                            if user.username == accounts?.currentUser {
                                Text(roleLabel(user.role)).foregroundStyle(.secondary)
                            } else {
                                Menu(roleLabel(user.role)) {
                                    ForEach(["admin", "editor", "viewer"], id: \.self) { role in
                                        Button(roleLabel(role)) { manageUsers { try $0.updateUser(user.username, role: role) } }
                                    }
                                }.disabled(model.busy)
                                Button("Remove user", role: .destructive) { removeUser = user }
                                    .buttonStyle(.borderless).disabled(model.busy)
                            }
                        }
                    }
                }
                Section("Invite user") {
                    TextField("Username", text: $inviteUsername)
                        .textInputAutocapitalization(.never).autocorrectionDisabled()
                    Picker("Role", selection: $inviteRole) {
                        Text("Editor").tag("editor")
                        Text("Viewer").tag("viewer")
                    }
                    Button("Create invitation") {
                        guard let api = model.store?.api else { return }
                        let account = inviteUsername.trimmingCharacters(in: .whitespacesAndNewlines)
                        let role = inviteRole
                        model.busy = true
                        usersStatus = ""
                        Task {
                            defer { model.busy = false }
                            do {
                                let link = try await Task.detached { try api.invite(account, role: role) }.value
                                issuedInvitation = IssuedInvitation(link: link)
                                inviteUsername = ""
                            } catch { usersStatus = error.localizedDescription }
                        }
                    }.disabled(model.busy || inviteUsername.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty)
                }
            }
            .navigationTitle("Users")
            .toolbar {
                Button("Refresh users") { manageUsers { try $0.users() } }.disabled(model.busy)
            }
            .onAppear { manageUsers { try $0.users() } }
            .alert("Remove user?", isPresented: Binding(get: { removeUser != nil },
                   set: { if !$0 { removeUser = nil } }), presenting: removeUser) { user in
                Button("Remove user", role: .destructive) { manageUsers { try $0.updateUser(user.username, role: nil) } }
                Button("Cancel", role: .cancel) {}
            } message: { user in
                Text(user.username + "\n" + ui("This removes site access and signs the user out on all devices."))
            }
        }
    }

    private func settings() -> some View {
        NavigationStack {
            Form {
                Section("Shared site") {
                    Button("Sign out", role: .destructive) {
                        if model.unsaved { confirmSignOut = true } else { signOut() }
                    }.disabled(model.busy)
                    Button("Delete account", role: .destructive) {
                        confirmDeleteAccount = true
                    }.disabled(model.busy)
                    Text(ui(model.status))
                }
                Section("Support and privacy") {
                    NavigationLink("Privacy policy") { PrivacyPolicy() }
                    if let address = model.store?.api.address {
                        SharedContact(address: address)
                    }
                }
                Section("Editor mode") {
                    Picker("Editor mode", selection: $model.advancedUI) {
                        Text("Simple").tag(false)
                        Text("Advanced").tag(true)
                    }.pickerStyle(.segmented).disabled(model.busy)
                    Text("Simple hides sections and covers. Advanced shows all options.")
                }
                Section("Website language") {
                    Picker("Website language", selection: Binding(get: { model.language }, set: { model.language = $0; model.changed() })) {
                        Text("English").tag("en")
                        Text("Norsk").tag("nb")
                    }.pickerStyle(.segmented).disabled(model.busy || !model.ready)
                    TextField("News section name (for example Journal or Blog)", text: Binding(get: { model.newsLabel },
                        set: { model.newsLabel = String($0.prefix(40)); model.changed() })).disabled(model.busy || !model.ready)
                }
            }
            .navigationTitle("Settings")
            .globalActions(model)
            .confirmationDialog("Discard unsaved changes?", isPresented: $confirmSignOut, titleVisibility: .visible) {
                Button("Sign out", role: .destructive, action: signOut)
                Button("Cancel", role: .cancel) {}
            }
            .alert("Delete your account?", isPresented: $confirmDeleteAccount) {
                Button("Delete account", role: .destructive) {
                    Task { if await model.deleteAccount() { resetAccountViews() } }
                }
                Button("Cancel", role: .cancel) {}
            } message: {
                Text(ui(model.unsaved
                     ? "Your account will be permanently deleted and unsaved changes will be lost. The shared website will stay online."
                     : "Your account will be permanently deleted and signed out on all devices. The shared website will stay online."))
            }
        }
    }

    private func signOut() {
        resetAccountViews()
        model.signOut()
    }

    private func resetAccountViews() {
        issuedInvitation = nil
        inviteUsername = ""
        inviteRole = "editor"; accounts = nil; removeUser = nil; usersStatus = ""
        pageTitle = ""; pageDate = nil; newsTitle = ""; newsDate = nil
        pickingPageDate = false; pickingNewsDate = false
        pageRoutes = []
        newsRoutes = []
    }

}

private enum ContentTimestampField: String, CaseIterable {
    case created = "createdAt"
    case updated = "updatedAt"

    var title: String { ui(self == .created ? "Created" : "Last updated") }
}

private struct ContentDateFilter {
    var date = Date.now
    var wholeMonth = false
    var includeTime = false
    var field = ContentTimestampField.updated

    func matches(_ stamp: Date) -> Bool {
        let calendar = Calendar(identifier: .gregorian)
        if wholeMonth { return calendar.isDate(date, equalTo: stamp, toGranularity: .month) }
        guard calendar.isDate(date, inSameDayAs: stamp) else { return false }
        return !includeTime || calendar.dateComponents([.hour, .minute], from: date)
            == calendar.dateComponents([.hour, .minute], from: stamp)
    }

    func label(locale: Locale) -> String {
        let style = Date.FormatStyle(locale: locale, calendar: Calendar(identifier: .gregorian))
            .year().month(.wide)
        let format = wholeMonth ? style : includeTime ? style.day().hour().minute() : style.day()
        return "\(field.title): \(date.formatted(format))"
    }
}

private struct ContentDatePicker: View {
    @Environment(\.dismiss) private var dismiss
    @Binding var filter: ContentDateFilter?
    @State private var draft: ContentDateFilter

    init(filter: Binding<ContentDateFilter?>) {
        _filter = filter
        _draft = State(initialValue: filter.wrappedValue ?? ContentDateFilter())
    }

    var body: some View {
        NavigationStack {
            Form {
                Picker("Date field", selection: $draft.field) {
                    ForEach(ContentTimestampField.allCases, id: \.self) { field in
                        Text(field.title).tag(field)
                    }
                }
                DatePicker("Date", selection: $draft.date, displayedComponents: .date)
                    .datePickerStyle(.graphical)
                    .environment(\.calendar, Calendar(identifier: .gregorian))
                Toggle("Include the whole month", isOn: $draft.wholeMonth)
                if !draft.wholeMonth {
                    Toggle("Filter by time", isOn: $draft.includeTime)
                    if draft.includeTime {
                        DatePicker("Time", selection: $draft.date, displayedComponents: .hourAndMinute)
                            .datePickerStyle(.wheel)
                    }
                }
            }
            .navigationTitle("Filter by date and time")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .cancellationAction) { Button("Cancel", role: .cancel) { dismiss() } }
                ToolbarItem(placement: .confirmationAction) {
                    Button("Select") {
                        if draft.wholeMonth { draft.includeTime = false }
                        filter = draft
                        dismiss()
                    }
                }
            }
        }
    }
}

@MainActor
struct LabeledTextField: View {
    let title: String
    @Binding var text: String

    var body: some View {
        VStack(alignment: .leading, spacing: 8) {
            Text(ui(title)).font(.headline)
            TextField("", text: $text)
                .accessibilityLabel(ui(title))
                .textFieldStyle(.roundedBorder)
        }
    }
}

@MainActor
private struct NativeContentForm: View {
    @ObservedObject var node: ContentNode
    let kind: ContentKind
    @ObservedObject var model: NativeEditorModel
    let goBack: () -> Void
    @State private var editingCover = false
    @State private var pickingCover = false
    @State private var coverOptions: NativeCoverOptions?
    @State private var confirmingBack = false
    private var confirmsChanges: Bool { kind == .page || kind == .news }

    private func back() {
        endEditing()
        if confirmsChanges && model.hasChanges(node) { confirmingBack = true }
        else { goBack() }
    }

    private func text(_ key: String) -> Binding<String> {
        Binding(get: { node.fields[key] ?? "" }, set: { model.updateText(node, kind: kind, key: key, value: $0) })
    }
    private var date: Binding<Date> {
        let formatter = DateFormatter()
        formatter.locale = Locale(identifier: "en_US_POSIX")
        formatter.dateFormat = "yyyy-MM-dd"
        return Binding(get: { formatter.date(from: node.fields["date"] ?? "") ?? Date() },
                       set: { node.fields["date"] = formatter.string(from: $0); model.changed() })
    }

    var body: some View {
        Form {
            if kind == .page || kind == .news {
                LabeledTextField(title: "Title", text: text("title"))
                if kind == .page {
                    LabeledTextField(title: "Menu title", text: text("menuTitle"))
                    LabeledTextField(title: "Secondary title (optional)", text: text("subtitle"))
                    LabeledTextField(title: "Author (optional)", text: text("author"))
                    Picker("Page layout", selection: Binding(get: { node.fields["templateId"] ?? "page" },
                                                             set: { node.fields["templateId"] = $0; model.changed() })) {
                        ForEach(model.catalog?.templates.filter { $0.pageLayout == true } ?? []) { entry in
                            Text(ui(entry.title)).tag(entry.id)
                        }
                    }
                    Button(ui(model.homePageID == node.id ? "Current homepage" : "Use as homepage")) {
                        model.homePageID = node.id; model.changed()
                    }.disabled(model.homePageID == node.id)
                }
                LabeledTextField(title: "Slug", text: text("slug")).textInputAutocapitalization(.never).autocorrectionDisabled()
                DatePicker("Date", selection: date, displayedComponents: .date)
                ForEach(ContentTimestampField.allCases, id: \.self) { field in
                    LabeledContent(field.title) {
                        if let stamp = model.contentTimestamp(node.id, news: kind == .news, field: field.rawValue) {
                            Text(stamp, format: .dateTime.year().month().day().hour().minute())
                        } else {
                            Text("Unknown")
                        }
                    }
                }
            } else {
                LabeledTextField(title: kind == .aside ? "Heading (optional)" : "Heading", text: text("heading"))
                if kind == .section { LabeledTextField(title: "Subheading (optional)", text: text("subheading")) }
            }
            Section(kind == .news ? "Short content" : "Content") {
                NavigationLink(value: ContentRoute(node: node, kind: kind, richText: kind == .news ? .short : .body)) {
                    Text(ui(kind == .news ? "Edit short content" : "Edit content"))
                }
                if kind == .news { Text("Paragraphs and inline formatting only, including links.") }
            }
            if kind == .news {
                Section("Long content") {
                    NavigationLink("Edit long content", value: ContentRoute(node: node, kind: kind, richText: .body))
                }
            }
            if model.advancedUI && (kind == .page || kind == .news) {
                Section("Cover image (optional)") {
                    let coverID = node.fields["coverMediaId"] ?? ""
                    if !coverID.isEmpty {
                        Text("Cover selected")
                        if let image = model.mediaImage(coverID) {
                            Image(uiImage: image).resizable().scaledToFit().frame(maxHeight: 240).accessibilityHidden(true)
                        }
                    }
                    Button(ui(coverID.isEmpty ? "Add cover image" : "Replace cover image")) {
                        coverOptions = nil; editingCover = true
                    }.disabled(model.busy)
                    if !coverID.isEmpty {
                        LabeledTextField(title: "Cover alternative text", text: text("coverAlt"))
                        Button("Remove cover image") { node.fields["coverMediaId"] = ""; node.fields["coverAlt"] = ""; model.changed() }
                            .disabled(model.busy)
                    }
                    Text("Covers must be at least 1200 pixels wide. Optional resizing and JPEG quality are available.")
                }
            }
            if model.advancedUI && (kind == .page || kind == .news) {
                Section("Sections") {
                    ForEach(node.sections) { section in
                        NavigationLink(section.fields["heading"] ?? "Section", value: ContentRoute(node: section, kind: .section))
                    }
                    .onDelete { node.sections.remove(atOffsets: $0); model.changed() }
                    .onMove { node.sections.move(fromOffsets: $0, toOffset: $1); model.changed() }
                    Button("Add section") { node.sections.append(model.newNode(.section, siblings: node.sections)); model.changed() }
                }
            }
            if kind != .aside {
                Section("Asides") {
                    ForEach(node.asides) { aside in
                        NavigationLink(aside.fields["heading"].flatMap { $0.isEmpty ? nil : $0 } ?? "Aside",
                                       value: ContentRoute(node: aside, kind: .aside))
                    }
                    .onDelete { node.asides.remove(atOffsets: $0); model.changed() }
                    .onMove { node.asides.move(fromOffsets: $0, toOffset: $1); model.changed() }
                    Button("Add aside") { node.asides.append(model.newNode(.aside, siblings: node.asides)); model.changed() }
                }
            }
            if kind == .page {
                Section("Subpages") {
                    ForEach(node.children) { child in
                        NavigationLink(child.fields["menuTitle"] ?? "Page", value: ContentRoute(node: child, kind: .page))
                    }
                    .onDelete { node.children.remove(atOffsets: $0); model.changed() }
                    .onMove { node.children.move(fromOffsets: $0, toOffset: $1); model.changed() }
                    Button("Add subpage") { node.children.append(model.newNode(.page, siblings: node.children)); model.changed() }
                }
                Button("Preview page") { model.site(model.pagePath(node.id), export: false) }
            }
            if kind == .news {
                Button("Preview news") { model.site("\(model.newsPath)/\(node.fields["date"] ?? "")/\(node.fields["slug"] ?? "")/index.html", export: false) }
            }
            Text(ui(model.status))
        }
        .navigationTitle(node.fields[kind == .page || kind == .news ? "title" : "heading"] ?? "Content")
            .globalActions(model)
        .navigationBarBackButtonHidden(true)
        .alert("Save changes?", isPresented: $confirmingBack) {
            Button("Save and publish") { model.save(afterSaved: goBack) }
                .disabled(!model.ready || model.busy || model.store?.api.role == "viewer")
            Button("Don't save", role: .destructive) { model.discard(node); goBack() }
            Button("Cancel", role: .cancel) {}
        } message: {
            Text("Save changes before going back? Don't save discards changes to this item.")
        }
        .fullScreenCover(isPresented: $editingCover, onDismiss: { pickingCover = coverOptions != nil }) {
            NativeRichField.Coordinator.MediaDetailsView(kind: "image", cover: true) { details in
                if let details {
                    let options = details["imageOptions"] as? [String: Int] ?? [:]
                    coverOptions = NativeCoverOptions(basename: details["basename"] as? String ?? "", alt: details["alt"] as? String ?? "",
                        width: options["width"], quality: options["quality"])
                }
                editingCover = false
            }
        }
        .sheet(isPresented: $pickingCover) {
            if let coverOptions {
                NativeCoverPicker(model: model, options: coverOptions) { media, error in
                    if let media, let id = media["id"] as? String {
                        model.registerMedia(media)
                        node.fields["coverMediaId"] = id
                        node.fields["coverAlt"] = coverOptions.alt
                        model.changed()
                    } else if let error { model.status = error }
                    model.busy = false
                    pickingCover = false
                }
                .interactiveDismissDisabled(model.busy)
            }
        }
        .toolbar {
            ToolbarItem(placement: .topBarLeading) {
                Button(action: back) { Label("Back", systemImage: "chevron.left") }.disabled(confirmsChanges && model.busy)
            }
        }
    }
}

@MainActor
private struct ExportFolder: UIViewControllerRepresentable {
    let directory: URL
    let finished: () -> Void
    func makeCoordinator() -> Coordinator { Coordinator(finished) }
    func makeUIViewController(context: Context) -> UIDocumentPickerViewController {
        let controller = UIDocumentPickerViewController(forExporting: [directory], asCopy: true)
        controller.delegate = context.coordinator
        return controller
    }
    func updateUIViewController(_ controller: UIDocumentPickerViewController, context: Context) {}
    final class Coordinator: NSObject, UIDocumentPickerDelegate {
        let finished: () -> Void
        init(_ finished: @escaping () -> Void) { self.finished = finished }
        func documentPicker(_ controller: UIDocumentPickerViewController, didPickDocumentsAt urls: [URL]) { finished() }
        func documentPickerWasCancelled(_ controller: UIDocumentPickerViewController) { finished() }
    }
}

private struct PreviewSheet: View {
    let item: NativePreview
    let done: () -> Void

    var body: some View {
        VStack(spacing: 0) {
            HStack {
                Text("Preview").font(.headline)
                Spacer()
                Button("Done", action: done).buttonStyle(.borderedProminent)
            }
            .padding(.horizontal).padding(.vertical, 10).background(.bar)
            WebsitePreview(path: item.path, resourceRoot: item.root)
        }
    }
}

private struct GlobalActions: ViewModifier {
    @ObservedObject var model: NativeEditorModel

    func body(content: Content) -> some View {
        content.toolbar {
            ToolbarItemGroup(placement: .topBarTrailing) {
                Menu {
                    Button("Add page") { model.addNode(news: false) }
                    Button("Add news") { model.addNode(news: true) }
                } label: { Label("Add", systemImage: "plus") }
                    .disabled(!model.ready || model.busy)
                Button { model.save() } label: {
                    Label("Save and publish", systemImage: model.unsaved ? "square.and.arrow.down.fill" : "square.and.arrow.down")
                }
                .tint(model.unsaved ? .red : nil)
                .disabled(!model.ready || model.busy || model.store?.api.role == "viewer")
            }
        }
    }
}

extension View {
    func globalActions(_ model: NativeEditorModel) -> some View { modifier(GlobalActions(model: model)) }
}
