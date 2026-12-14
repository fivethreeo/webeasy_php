import SwiftUI
import PhotosUI
import UniformTypeIdentifiers
import CoreImage

enum QRImageSource: String, Identifiable {
    case picture, camera
    var id: String { rawValue }
}

@MainActor
struct QRPicturePicker: UIViewControllerRepresentable {
    let source: QRImageSource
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
                parent.completed(.failure(ContentError.invalid("Choose a picture containing one Webeasy invitation QR.")))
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
