import Foundation

final class SharedApi: @unchecked Sendable {
    private let base: URL
    private let lock = NSLock()
    private var token: String?
    private var revision: String?
    private(set) var role = ""
    var address: String { base.absoluteString }
    var contactPage: URL { base.appendingPathComponent("contact") }

    init(_ server: String) throws {
        let value = server.trimmingCharacters(in: .whitespacesAndNewlines)
        guard var parts = URLComponents(string: value), parts.scheme == "https", parts.host != nil,
              parts.user == nil, parts.password == nil, parts.query == nil, parts.fragment == nil else {
            throw ContentError.invalid("Enter the HTTPS address of the Webeasy server.")
        }
        if !parts.path.hasSuffix("/") { parts.path += "/" }
        guard let url = parts.url else { throw ContentError.invalid("Invalid server address.") }
        base = url
    }

    func signIn(_ username: String, _ password: String) throws {
        try useSession(json("session", method: "POST", body: ["username": username, "password": password]))
    }

    private func useSession(_ session: [String: Any]) throws {
        guard let token = session["token"] as? String, let role = session["role"] as? String else {
            throw ContentError.invalid("Invalid sign-in response.")
        }
        self.token = token
        self.role = role
    }

    func signOut() { if token != nil { _ = try? json("session", method: "DELETE") }; token = nil; revision = nil }

    func deleteAccount() throws {
        guard try json("account", method: "DELETE")["deleted"] as? Bool == true else {
            throw ContentError.invalid("Account deletion was not confirmed by the server.")
        }
        token = nil; revision = nil
    }

    func contactLinks() throws -> (email: URL?, privacy: URL?) {
        let result = try json("contact.json")
        var mail = URLComponents()
        mail.scheme = "mailto"
        mail.path = result["email"] as? String ?? ""
        let privacy = (result["privacy"] as? String).flatMap { URL(string: $0) }
        return (mail.path.isEmpty ? nil : mail.url, privacy?.scheme == "https" && privacy?.host != nil ? privacy : nil)
    }

    func invite(_ username: String, role: String) throws -> String {
        let response = try json("invitations", method: "POST", body: ["username": username, "role": role])
        guard let token = response["token"] as? String else { throw ContentError.invalid("Invalid invitation response.") }
        return "\(base.absoluteString)#invite=\(token)"
    }

    struct User: Decodable, Identifiable, Sendable {
        let username: String
        let role: String
        var id: String { username }
    }

    struct Users: Decodable, Sendable {
        let currentUser: String
        let users: [User]
    }

    func users() throws -> Users {
        try JSONDecoder().decode(Users.self, from: request("users"))
    }

    func updateUser(_ username: String, role: String?) throws -> Users {
        var body = ["username": username]
        body["role"] = role
        _ = try json("users", method: role == nil ? "DELETE" : "PUT", body: body)
        return try users()
    }

    func accept(_ token: String, password: String) throws -> String {
        let response = try json("join", method: "POST", body: ["token": token, "password": password])
        guard let username = response["username"] as? String else { throw ContentError.invalid("Invalid invitation response.") }
        try useSession(response)
        return username
    }

    static func invitation(_ value: String) throws -> (SharedApi, String) {
        let parts = value.trimmingCharacters(in: .whitespacesAndNewlines).components(separatedBy: "#invite=")
        guard parts.count == 2, parts[1].range(of: "\\A[a-f0-9]{64}\\z", options: .regularExpression) != nil else {
            throw ContentError.invalid("Paste the complete Webeasy invitation.")
        }
        return (try SharedApi(parts[0]), parts[1])
    }

    private final class Response: @unchecked Sendable {
        var result: Result<(Data, HTTPURLResponse), Error>?
    }

    private final class NoRedirect: NSObject, URLSessionTaskDelegate {
        func urlSession(_ session: URLSession, task: URLSessionTask,
                        willPerformHTTPRedirection response: HTTPURLResponse, newRequest request: URLRequest,
                        completionHandler: @escaping @Sendable (URLRequest?) -> Void) { completionHandler(nil) }
    }

    private static let session = URLSession(configuration: .ephemeral, delegate: NoRedirect(), delegateQueue: nil)

    private func request(_ path: String, method: String = "GET", body: Data? = nil,
                         type: String = "application/json", write: Bool = false) throws -> Data {
        precondition(!Thread.isMainThread, "Shared API requests must run off the main thread.")
        lock.lock()
        defer { lock.unlock() }
        guard let url = URL(string: path, relativeTo: base) else { throw ContentError.invalid("Invalid API address.") }
        var request = URLRequest(url: url, cachePolicy: .reloadIgnoringLocalCacheData, timeoutInterval: 90)
        request.httpMethod = method
        request.httpBody = body
        if body != nil { request.setValue(type, forHTTPHeaderField: "Content-Type") }
        if let token { request.setValue("Bearer \(token)", forHTTPHeaderField: "Authorization") }
        if write {
            guard let revision else { throw ContentError.invalid("Load the shared site before editing it.") }
            request.setValue(revision, forHTTPHeaderField: "If-Match")
        }
        let signal = DispatchSemaphore(value: 0)
        let response = Response()
        let task = Self.session.dataTask(with: request) { data, urlResponse, error in
            if let error { response.result = .failure(error) }
            else if let data, let http = urlResponse as? HTTPURLResponse { response.result = .success((data, http)) }
            signal.signal()
        }
        task.resume()
        guard signal.wait(timeout: .now() + 95) == .success else {
            task.cancel()
            throw ContentError.invalid("The Webeasy server did not respond.")
        }
        guard let result = response.result else { throw ContentError.invalid("Invalid Webeasy server response.") }
        let (data, http) = try result.get()
        guard (200..<300).contains(http.statusCode) else {
            let value = (try? JSONSerialization.jsonObject(with: data)) as? [String: Any]
            throw ContentError.invalid(value?["error"] as? String ?? "The Webeasy server returned HTTP \(http.statusCode).")
        }
        if let etag = http.value(forHTTPHeaderField: "ETag") { revision = etag }
        return data
    }

    func json(_ path: String, method: String = "GET", body: [String: Any]? = nil, write: Bool = false) throws -> [String: Any] {
        let encoded = try body.map { try JSONSerialization.data(withJSONObject: $0) }
        let data = try request(path, method: method, body: encoded, write: write)
        guard let value = try JSONSerialization.jsonObject(with: data) as? [String: Any] else {
            throw ContentError.invalid("Invalid Webeasy server response.")
        }
        return value
    }

    func media(_ filename: String) throws -> Data {
        guard filename.range(of: "^[A-Za-z0-9][A-Za-z0-9_.-]*$", options: .regularExpression) != nil else {
            throw ContentError.invalid("Invalid media filename.")
        }
        return try request("media/\(filename)")
    }

    func upload(_ file: URL, id: String, mime: String, original: String) throws -> [String: Any] {
        guard let size = try file.resourceValues(forKeys: [.fileSizeKey]).fileSize, (1...32 * 1024 * 1024).contains(size) else {
            throw ContentError.invalid("Media files must be 32 MB or smaller.")
        }
        var url = URLComponents()
        url.path = "media"
        url.queryItems = [URLQueryItem(name: "id", value: id), URLQueryItem(name: "filename", value: file.lastPathComponent),
                          URLQueryItem(name: "originalName", value: original)]
        let result = try request(url.string!, method: "POST", body: Data(contentsOf: file), type: mime, write: true)
        guard let record = try JSONSerialization.jsonObject(with: result) as? [String: Any] else {
            throw ContentError.invalid("Invalid uploaded media.")
        }
        return record
    }
}
