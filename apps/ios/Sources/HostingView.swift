import SwiftUI
import PhotosUI
import UniformTypeIdentifiers
import CoreImage
import Security

enum HostingCredentials {
    private static var query: [String: Any] {
        [kSecClass as String: kSecClassGenericPassword, kSecAttrService as String: "no.webeasy.app",
         kSecAttrAccount as String: "hosting"]
    }
    static func save(_ data: Data) throws {
        let update = SecItemUpdate(query as CFDictionary, [kSecValueData as String: data] as CFDictionary)
        if update == errSecSuccess { return }
        guard update == errSecItemNotFound else { throw ContentError.invalid("Cannot save hosting securely.") }
        let item = query.merging([kSecValueData as String: data,
                                 kSecAttrAccessible as String: kSecAttrAccessibleWhenUnlockedThisDeviceOnly]) { _, new in new }
        guard SecItemAdd(item as CFDictionary, nil) == errSecSuccess else {
            throw ContentError.invalid("Cannot save hosting securely.")
        }
    }
    static func load() -> Data? {
        let item = query.merging([kSecReturnData as String: true, kSecMatchLimit as String: kSecMatchLimitOne]) { _, new in new }
        var result: CFTypeRef?
        guard SecItemCopyMatching(item as CFDictionary, &result) == errSecSuccess else { return nil }
        return result as? Data
    }
    static func remove() { SecItemDelete(query as CFDictionary) }
}

enum QRImageSource: String, Identifiable {
    case picture, camera
    var id: String { rawValue }
}

@MainActor
struct HostingView: View {
    @ObservedObject var model: NativeEditorModel
    @State private var source: QRImageSource?
    @State private var status = ""
    @State private var hostingServer: String?
    @State private var hostingDirectory = ""
    @State private var publicPathPrefix = ""
    @State private var uploadSubfolder = ""
    @State private var savedPublicPathPrefix = ""
    @State private var savedUploadSubfolder = ""
    @State private var manualEntry = false
    @State private var manualProtocol = "sftp"
    @State private var manualHost = ""
    @State private var manualPort = "22"
    @State private var manualUsername = ""
    @State private var manualPassword = ""
    @State private var manualDirectory = ""

    private var settingsChanged: Bool {
        publicPathPrefix != savedPublicPathPrefix || uploadSubfolder != savedUploadSubfolder
    }

    private func loadSettings(_ destination: HostingDestination) {
        hostingServer = "\(destination.protocol.uppercased()) \(destination.host):\(destination.port)"
        hostingDirectory = destination.directory
        publicPathPrefix = destination.publicPathPrefix ?? ""
        uploadSubfolder = destination.uploadSubfolder ?? ""
        savedPublicPathPrefix = publicPathPrefix
        savedUploadSubfolder = uploadSubfolder
    }

    private func saveManualHosting() {
        let connection: [String: Any] = ["protocol": manualProtocol, "host": manualHost, "port": Int(manualPort.trimmingCharacters(in: .whitespaces)) ?? 0,
                                         "username": manualUsername, "password": manualPassword, "directory": manualDirectory]
        let payload: [String: Any] = ["version": 1, "kind": "webeasy-publish", "connection": connection]
        guard let data = try? JSONSerialization.data(withJSONObject: payload),
              let code = String(data: data, encoding: .utf8) else { return }
        Task {
            do {
                status = try await model.importHostingQR(code)
                if let data = HostingCredentials.load(),
                   let destination = try? JSONDecoder().decode(HostingDestination.self, from: data) {
                    loadSettings(destination)
                }
                manualPassword = ""; manualEntry = false
            } catch { status = error.localizedDescription }
        }
    }

    var body: some View {
        Group {
            Form {
                Section("Hosting setup") {
                    if let hostingServer {
                        Label("Hosting configured", systemImage: "checkmark.circle.fill")
                            .font(.headline).foregroundStyle(.green)
                        Text(hostingServer)
                        Text("Destination: \(hostingDirectory)")
                        Text("This connection is only for optional hosting tools. Saving publishes through the shared server.")
                    } else {
                        Label("No hosting added", systemImage: "server.rack").font(.headline)
                        Text("Import your hosting setup QR. Pictures are decoded on this phone, not uploaded.")
                    }
                    if !status.isEmpty { Text(ui(status)) }
                }
                Section(hostingServer == nil ? "Add hosting" : "Replace hosting") {
                    Button("Read QR from picture") { source = .picture }.disabled(model.busy)
                    if UIImagePickerController.isSourceTypeAvailable(.camera) {
                        Button("Take a QR picture") { source = .camera }.disabled(model.busy)
                    }
                    Button(manualEntry ? "Hide manual entry" : "Enter hosting manually") { manualEntry.toggle() }
                        .disabled(model.busy)
                    if manualEntry {
                        Picker("Protocol", selection: $manualProtocol) {
                            Text("SFTP").tag("sftp"); Text("FTPS").tag("ftps"); Text("FTP").tag("ftp")
                        }
                        .pickerStyle(.segmented)
                        .onChange(of: manualProtocol) { _, value in manualPort = value == "sftp" ? "22" : "21" }
                        LabeledTextField(title: "Server host", text: $manualHost)
                            .textInputAutocapitalization(.never).autocorrectionDisabled().keyboardType(.URL)
                        LabeledTextField(title: "Port", text: $manualPort).keyboardType(.numberPad)
                        LabeledTextField(title: "Username", text: $manualUsername)
                            .textInputAutocapitalization(.never).autocorrectionDisabled()
                        VStack(alignment: .leading, spacing: 8) {
                            Text(ui("Password")).font(.headline)
                            SecureField("", text: $manualPassword).accessibilityLabel(ui("Password")).textFieldStyle(.roundedBorder)
                        }
                        LabeledTextField(title: "Destination folder, such as /public_html", text: $manualDirectory)
                            .textInputAutocapitalization(.never).autocorrectionDisabled()
                        Button("Save hosting") { saveManualHosting() }.disabled(!model.ready || model.busy)
                    }
                    Button("Forget hosting", role: .destructive) {
                        HostingCredentials.remove()
                        hostingServer = nil; hostingDirectory = ""
                        publicPathPrefix = ""; uploadSubfolder = ""
                        savedPublicPathPrefix = ""; savedUploadSubfolder = ""
                        status = "Hosting credentials removed."
                    }
                    .disabled(model.busy || hostingServer == nil)
                }
                if model.advancedUI { Section("Publishing paths") {
                    LabeledTextField(title: "Public URL prefix (optional)", text: $publicPathPrefix)
                        .textInputAutocapitalization(.never).autocorrectionDisabled()
                    LabeledTextField(title: "Upload subfolder (optional)", text: $uploadSubfolder)
                        .textInputAutocapitalization(.never).autocorrectionDisabled()
                    Text("Use / for a website at the domain root, or /site/ for a website under that path. The upload subfolder is relative to the QR's destination; leave it blank to publish directly there. A blank public prefix uses relative website links.")
                    Button("Save publishing settings") {
                        Task {
                            do {
                                loadSettings(try await model.savePublishingSettings(
                                    publicPathPrefix: publicPathPrefix, uploadSubfolder: uploadSubfolder))
                                status = "Publishing settings saved."
                            } catch { status = error.localizedDescription }
                        }
                    }.disabled(!settingsChanged || !model.ready || model.busy)
                }.disabled(model.busy || hostingServer == nil) }
                if model.busy { ProgressView() }
                Text(ui(model.status))
                Text("Credentials and trusted SFTP keys are kept in Keychain. FTPS validates the server certificate; SFTP requires a trusted server key.")
            }
            .navigationTitle("Hosting tools")
            .globalActions(model)
            .task {
                if let data = HostingCredentials.load(),
                   let destination = try? JSONDecoder().decode(HostingDestination.self, from: data) {
                    if !settingsChanged { loadSettings(destination) }
                }
            }
            .sheet(item: $source) { source in
                QRPicturePicker(source: source) { result in
                    self.source = nil
                    switch result {
                    case .success(let code):
                        Task {
                            do {
                                status = try await model.importHostingQR(code)
                                if let data = HostingCredentials.load(),
                                   let destination = try? JSONDecoder().decode(HostingDestination.self, from: data) {
                                    loadSettings(destination)
                                }
                            }
                            catch { status = error.localizedDescription }
                        }
                    case .failure(let error): status = error.localizedDescription
                    }
                }
            }
        }
    }
}

@MainActor
struct QRPicturePicker: UIViewControllerRepresentable {
    let source: QRImageSource
    var invalidQRCodeMessage = "Choose a picture containing one Webeasy hosting setup QR."
    let completed: (Result<String, Error>) -> Void
    @Environment(\.dismiss) private var dismiss
    func makeCoordinator() -> Coordinator { Coordinator(self) }
    func makeUIViewController(context: Context) -> UIViewController {
        if source == .camera {
            let picker = UIImagePickerController()
            picker.sourceType = .camera
            picker.delegate = context.coordinator
            return picker
        }
        var configuration = PHPickerConfiguration()
        configuration.filter = .images
        configuration.selectionLimit = 1
        let picker = PHPickerViewController(configuration: configuration)
        picker.delegate = context.coordinator
        return picker
    }
    func updateUIViewController(_ controller: UIViewController, context: Context) {}

    @MainActor
    final class Coordinator: NSObject, PHPickerViewControllerDelegate, UIImagePickerControllerDelegate, UINavigationControllerDelegate {
        let parent: QRPicturePicker
        init(_ parent: QRPicturePicker) { self.parent = parent }
        private func read(_ image: UIImage) {
            guard let image = CIImage(image: image),
                  let detector = CIDetector(ofType: CIDetectorTypeQRCode, context: nil,
                                            options: [CIDetectorAccuracy: CIDetectorAccuracyHigh]) else {
                parent.completed(.failure(ContentError.invalid("Cannot read this picture.")))
                return
            }
            let codes = detector.features(in: image).compactMap { ($0 as? CIQRCodeFeature)?.messageString }
            guard codes.count == 1, let code = codes.first else {
                parent.completed(.failure(ContentError.invalid(parent.invalidQRCodeMessage)))
                return
            }
            parent.completed(.success(code))
        }
        func picker(_ picker: PHPickerViewController, didFinishPicking results: [PHPickerResult]) {
            guard let provider = results.first?.itemProvider else { parent.dismiss(); return }
            let identifier = provider.registeredTypeIdentifiers.first { UTType($0)?.conforms(to: .image) == true } ?? UTType.image.identifier
            provider.loadDataRepresentation(forTypeIdentifier: identifier) { [weak self] data, _ in
                DispatchQueue.main.async {
                    guard let self else { return }
                    guard let data, let image = UIImage(data: data) else {
                        self.parent.completed(.failure(ContentError.invalid("Cannot read this picture.")))
                        return
                    }
                    self.read(image)
                }
            }
        }
        func imagePickerController(_ picker: UIImagePickerController, didFinishPickingMediaWithInfo info: [UIImagePickerController.InfoKey: Any]) {
            if let image = info[.originalImage] as? UIImage { read(image) }
            else { parent.completed(.failure(ContentError.invalid("Cannot read this picture."))) }
        }
        func imagePickerControllerDidCancel(_ picker: UIImagePickerController) { parent.dismiss() }
    }
}
