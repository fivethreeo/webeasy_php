import Foundation
import UIKit
import UniformTypeIdentifiers
import ImageIO

final class ContentStore: @unchecked Sendable {
    let websiteRoot: URL
    let mediaDirectory: URL
    let api: SharedApi
    private let queue = DispatchQueue(label: "no.webeasy.media")
    private let cacheLock = NSLock()
    private var sources: Data?

    init(api: SharedApi) throws {
        self.api = api
        let files = FileManager.default
        guard let bundled = Bundle.main.url(forResource: "Website", withExtension: nil) else {
            throw ContentError.invalid("Website resources are unavailable.")
        }
        let root = files.temporaryDirectory.appendingPathComponent("Webeasy-session-\(UUID().uuidString)", isDirectory: true)
        websiteRoot = root
        mediaDirectory = root.appendingPathComponent("media", isDirectory: true)
        do {
            try files.createDirectory(at: mediaDirectory, withIntermediateDirectories: true)
            for name in ["assets", "field.html", "generator.html", "catalog.json"] {
                try files.copyItem(at: bundled.appendingPathComponent(name), to: root.appendingPathComponent(name))
            }
        } catch { try? files.removeItem(at: root); throw error }
    }

    deinit { try? FileManager.default.removeItem(at: websiteRoot) }

    func project() throws -> [String: Any] {
        let project = try api.json("project")
        try setSources(api.json("templates"))
        for media in (project["media"] as? [[String: Any]] ?? []) {
            guard let filename = media["filename"] as? String else { continue }
            // WKWebView needs local file URLs for the editing field; this is a disposable cache.
            if let file = try? Self.safeFile(mediaDirectory, filename), !FileManager.default.fileExists(atPath: file.path),
               let data = try? api.media(filename) { try? data.write(to: file, options: .atomic) }
        }
        return project
    }

    func render(_ data: Data) throws -> Data {
        let project = try JSONSerialization.jsonObject(with: data)
        return try JSONSerialization.data(withJSONObject:
            api.json("render", method: "POST", body: ["project": project, "compile": true]))
    }

    func save(_ data: Data) throws -> Data {
        try JSONSerialization.data(withJSONObject: api.json("project", method: "PUT", body: object(data), write: true))
    }
    func publishedSnapshot() throws -> Data? {
        guard let project = try api.json("published")["project"] as? [String: Any] else { return nil }
        return try JSONSerialization.data(withJSONObject: project)
    }
    func templateSources() -> Data? {
        cacheLock.lock(); defer { cacheLock.unlock() }
        return sources
    }
    private func setSources(_ new: [String: Any]) throws {
        let encoded = new.isEmpty ? nil : try JSONSerialization.data(withJSONObject: new)
        cacheLock.lock(); defer { cacheLock.unlock() }
        sources = encoded
    }
    private func object(_ data: Data) throws -> [String: Any] {
        guard let result = try JSONSerialization.jsonObject(with: data) as? [String: Any] else {
            throw ContentError.invalid("Invalid shared-site data.")
        }
        return result
    }
    func saveTemplateSources(_ data: Data) throws {
        let templates = try object(data)
        _ = try api.json("templates", method: "PUT", body: templates, write: true)
        try setSources(templates)
    }
    private func assetFiles() throws -> [String: Data] {
        try api.json("assets").mapValues {
            guard let value = $0 as? String, let data = Data(base64Encoded: value) else {
                throw ContentError.invalid("Invalid website asset.")
            }
            return data
        }
    }
    func customizationFiles() throws -> [String: Data] {
        var files = try assetFiles()
        let catalog = try Catalog.load(sources: templateSources())
        for (group, entries) in [("templates", catalog.templates), ("components", catalog.components)] {
            for entry in entries { files["webeasy_templates/\(group)/\(entry.id).html"] = Data(entry.source.utf8) }
        }
        for path in CustomizationAssets.bundled where files[path] == nil {
            files[path] = try Data(contentsOf: Self.safeFile(websiteRoot, path))
        }
        return files
    }
    func saveCustomization(_ sources: Data, assets: [String: Data]) throws {
        try CustomizationAssets.validate(assets)
        let templates = try object(sources)
        _ = try api.json("customization", method: "PUT", body: ["templates": templates,
            "assets": assets.mapValues { $0.base64EncodedString() }], write: true)
        try setSources(templates)
    }
    func backupSnapshot() throws -> URL {
        let data = try JSONSerialization.data(withJSONObject: api.json("backup"))
        let directory = FileManager.default.temporaryDirectory.appendingPathComponent("Webeasy-backup-\(UUID().uuidString)")
        try FileManager.default.createDirectory(at: directory, withIntermediateDirectories: false)
        do { try data.write(to: directory.appendingPathComponent("webeasy-site.json"), options: .atomic); return directory }
        catch { try? FileManager.default.removeItem(at: directory); throw error }
    }
    func restoreSnapshot(_ directory: URL) throws {
        let data = try Data(contentsOf: directory.appendingPathComponent("webeasy-site.json"))
        _ = try api.json("backup", method: "PUT", body: object(data), write: true)
        let fileManager = FileManager.default
        for url in try fileManager.contentsOfDirectory(at: mediaDirectory, includingPropertiesForKeys: nil) {
            try fileManager.removeItem(at: url)
        }
    }

    private func text(_ record: [String: Any], _ key: String, required: Bool = false) throws -> String {
        guard let value = record[key] as? String,
              !required || !value.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty else {
            throw ContentError.invalid("Missing \(key).")
        }
        return value
    }

    static func safeFile(_ root: URL, _ path: String) throws -> URL {
        try WebsiteFiles.file(root, path)
    }

    private func optimizedImage(_ source: URL, width: Int?, quality: Int?) throws -> (data: Data, mime: String) {
        guard let imageSource = CGImageSourceCreateWithURL(source as CFURL, [kCGImageSourceShouldCache: false] as CFDictionary),
              let properties = CGImageSourceCopyPropertiesAtIndex(imageSource, 0, nil) as? [CFString: Any],
              let rawWidth = properties[kCGImagePropertyPixelWidth] as? Int,
              let rawHeight = properties[kCGImagePropertyPixelHeight] as? Int,
              rawWidth > 0, rawHeight > 0 else {
            throw ContentError.invalid("Cannot read this image. Choose JPEG or PNG.")
        }
        guard CGImageSourceGetCount(imageSource) == 1 else {
            throw ContentError.invalid("Animated images must be imported with width and quality left blank.")
        }
        let orientation = properties[kCGImagePropertyOrientation] as? Int ?? 1
        let rotated = (5...8).contains(orientation)
        let originalWidth = rotated ? rawHeight : rawWidth
        let originalHeight = rotated ? rawWidth : rawHeight
        let targetWidth = min(width ?? originalWidth, originalWidth)
        let targetHeight = max(1, Int((Double(originalHeight) * Double(targetWidth) / Double(originalWidth)).rounded()))
        guard Double(targetWidth) * Double(targetHeight) <= 32_000_000 else {
            throw ContentError.invalid("Image is too large to optimize. Choose a smaller maximum width.")
        }
        let options: [CFString: Any] = [
            kCGImageSourceCreateThumbnailFromImageAlways: true,
            kCGImageSourceCreateThumbnailWithTransform: true,
            kCGImageSourceThumbnailMaxPixelSize: max(targetWidth, targetHeight),
        ]
        guard let thumbnail = CGImageSourceCreateThumbnailAtIndex(imageSource, 0, options as CFDictionary) else {
            throw ContentError.invalid("Cannot resize this image. Choose JPEG or PNG.")
        }
        let alpha = [CGImageAlphaInfo.first, .last, .premultipliedFirst, .premultipliedLast, .alphaOnly]
            .contains(thumbnail.alphaInfo)
        let png = CGImageSourceGetType(imageSource) as String? == UTType.png.identifier || alpha
        let format = UIGraphicsImageRendererFormat()
        format.scale = 1
        format.opaque = !png
        let size = CGSize(width: CGFloat(targetWidth), height: CGFloat(targetHeight))
        let image = UIGraphicsImageRenderer(size: size, format: format).image { _ in
            UIImage(cgImage: thumbnail).draw(in: CGRect(origin: .zero, size: size))
        }
        guard let data = png ? image.pngData() : image.jpegData(compressionQuality: CGFloat(quality ?? 85) / 100) else {
            throw ContentError.invalid("Cannot save the resized image.")
        }
        return (data, png ? "image/png" : "image/jpeg")
    }

    func importMedia(_ source: URL, kind: String, typeIdentifier: String, basename: String = "",
                     width: Int? = nil, quality: Int? = nil, minimumWidth: Int? = nil) throws -> [String: Any] {
        try queue.sync {
            guard width == nil || (1...16384).contains(width!),
                  quality == nil || (1...100).contains(quality!),
                  kind == "image" || (width == nil && quality == nil) else {
                throw ContentError.invalid("Image width must be 1-16384 pixels and JPEG quality 1-100%.")
            }
            let id = UUID().uuidString
            if let minimumWidth {
                guard kind == "image", width == nil || width! >= minimumWidth else {
                    throw ContentError.invalid("Cover width must be at least \(minimumWidth) pixels.")
                }
                try verifyMinimumWidth(source, minimum: minimumWidth)
            }
            let requested = basename.trimmingCharacters(in: .whitespacesAndNewlines)
            guard requested.isEmpty || requested.range(of: "^[A-Za-z0-9][A-Za-z0-9_-]{0,79}$", options: .regularExpression)
                == (requested.startIndex..<requested.endIndex) else {
                throw ContentError.invalid("Use up to 80 letters, numbers, hyphens, or underscores for the basename, without an extension.")
            }
            let stem = requested.isEmpty ? id : requested
            func nextFile(_ ext: String) throws -> URL {
                var number = 1
                while true {
                    let filename = "\(stem)\(number == 1 ? "" : "-\(number)").\(ext)"
                    let file = try Self.safeFile(mediaDirectory, filename)
                    if !FileManager.default.fileExists(atPath: file.path) { return file }
                    number += 1
                }
            }
            let type = UTType(filenameExtension: source.pathExtension) ?? UTType(typeIdentifier)
            var mime = type?.preferredMIMEType ?? ""
            let formats = ["image/jpeg": "jpg", "image/png": "png", "image/gif": "gif", "image/webp": "webp",
                           "video/mp4": "mp4", "video/webm": "webm", "video/quicktime": "mov", "video/ogg": "ogg"]
            var file: URL
            if kind == "image", width != nil || quality != nil {
                let optimized = try optimizedImage(source, width: width, quality: quality)
                mime = optimized.mime
                file = try nextFile(mime == "image/png" ? "png" : "jpg")
                try optimized.data.write(to: file, options: .atomic)
            } else if kind == "image", formats[mime] == nil {
                guard let image = UIImage(contentsOfFile: source.path), let data = image.jpegData(compressionQuality: 0.9) else {
                    throw ContentError.invalid("Cannot read this image. Choose JPEG or PNG.")
                }
                mime = "image/jpeg"
                file = try nextFile("jpg")
                try data.write(to: file, options: .atomic)
            } else {
                guard mime.hasPrefix("\(kind)/"), let ext = formats[mime] else {
                    throw ContentError.invalid("Unsupported media format. MP4 is recommended for video.")
                }
                file = try nextFile(ext)
                try FileManager.default.copyItem(at: source, to: file)
            }
            do {
                if let minimumWidth { try verifyMinimumWidth(file, minimum: minimumWidth) }
                let size = (try file.resourceValues(forKeys: [.fileSizeKey])).fileSize ?? 0
                guard size > 0 else { throw ContentError.invalid("The selected media file is empty.") }
                let record = try api.upload(file, id: id, mime: mime, original: source.lastPathComponent)
                if let filename = record["filename"] as? String, filename != file.lastPathComponent {
                    let destination = try Self.safeFile(mediaDirectory, filename)
                    if FileManager.default.fileExists(atPath: destination.path) { try FileManager.default.removeItem(at: destination) }
                    try FileManager.default.moveItem(at: file, to: destination)
                }
                return record
            } catch { try? FileManager.default.removeItem(at: file); throw error }
        }
    }

    private func verifyMinimumWidth(_ file: URL, minimum: Int) throws {
        guard let source = CGImageSourceCreateWithURL(file as CFURL, nil),
              let properties = CGImageSourceCopyPropertiesAtIndex(source, 0, nil) as? [CFString: Any] else {
            throw ContentError.invalid("Cannot read cover image dimensions.")
        }
        let orientation = properties[kCGImagePropertyOrientation] as? Int ?? 1
        let key = (5...8).contains(orientation) ? kCGImagePropertyPixelHeight : kCGImagePropertyPixelWidth
        guard let width = properties[key] as? Int, width >= minimum else {
            throw ContentError.invalid("Cover images must be at least \(minimum) pixels wide; smaller images are not enlarged.")
        }
    }

    func exportSite(_ documents: [[String: Any]], references: [String]) throws -> URL {
        try queue.sync {
            let files = FileManager.default
            let directory = files.temporaryDirectory.appendingPathComponent("Webeasy-\(UUID().uuidString)", isDirectory: true)
            try files.createDirectory(at: directory, withIntermediateDirectories: true)
            func copy(_ source: URL, _ path: String) throws {
                let target = try Self.safeFile(directory, path)
                try files.createDirectory(at: target.deletingLastPathComponent(), withIntermediateDirectories: true)
                if files.fileExists(atPath: target.path) { try files.removeItem(at: target) }
                try files.copyItem(at: source, to: target)
            }
            do {
                let assets = try assetFiles()
                for document in documents {
                    let path = try text(document, "path", required: true)
                    guard path.hasSuffix(".html") else { throw ContentError.invalid("Invalid exported document.") }
                    let target = try Self.safeFile(directory, path)
                    try files.createDirectory(at: target.deletingLastPathComponent(), withIntermediateDirectories: true)
                    try text(document, "html").write(to: target, atomically: true, encoding: .utf8)
                }
                for path in Set(["assets/site.css", "assets/site.js", "assets/logo.svg"] + references + Array(assets.keys)) {
                    guard path.hasPrefix("assets/") || path.hasPrefix("media/") else { throw ContentError.invalid("Invalid media reference.") }
                    if path.hasPrefix("media/") {
                        let target = try Self.safeFile(directory, path)
                        try files.createDirectory(at: target.deletingLastPathComponent(), withIntermediateDirectories: true)
                        try api.media(String(path.dropFirst(6))).write(to: target, options: .atomic)
                        continue
                    }
                    if let data = assets[path] {
                        let target = try Self.safeFile(directory, path)
                        try files.createDirectory(at: target.deletingLastPathComponent(), withIntermediateDirectories: true)
                        try data.write(to: target, options: .atomic)
                    } else { try copy(Self.safeFile(websiteRoot, path), path) }
                }
                return directory
            } catch { try? files.removeItem(at: directory); throw error }
        }
    }
}
