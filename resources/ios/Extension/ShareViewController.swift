import UIKit
import UniformTypeIdentifiers

/// The share extension: copies what was shared into the App Group inbox, in share-sheet order, and
/// tells a running app. Settings come from the extension's Info.plist, which the plugin's build
/// hook writes from config/share-receiver.php.
///
/// A share lands complete or not at all: it is written in a hidden ".<id>.partial" directory and
/// renamed to "<id>" once share.json is in. Nothing here deletes a share; the app does that.
final class ShareViewController: UIViewController {
    private static let arrivedNotification = "dev.firstlightui.share-receiver.arrived"
    private static let staleAfter: TimeInterval = 24 * 60 * 60

    private struct Options {
        let appGroup: String?
        let files: [String]
        let urls: Bool
        let text: Bool
        let maxItems: Int
        let openURL: URL?

        init(_ bundle: Bundle) {
            appGroup = bundle.object(forInfoDictionaryKey: "FirstlightShareReceiverAppGroup") as? String
            files = ((bundle.object(forInfoDictionaryKey: "FirstlightShareReceiverFiles") as? [String]) ?? []).map { $0.lowercased() }
            urls = bundle.object(forInfoDictionaryKey: "FirstlightShareReceiverUrls") as? Bool ?? false
            text = bundle.object(forInfoDictionaryKey: "FirstlightShareReceiverText") as? Bool ?? false
            maxItems = bundle.object(forInfoDictionaryKey: "FirstlightShareReceiverMaxItems") as? Int ?? 20
            openURL = (bundle.object(forInfoDictionaryKey: "FirstlightShareReceiverOpenURL") as? String)
                .flatMap { $0.isEmpty ? nil : URL(string: $0) }
        }

        func acceptsFile(mimeType: String) -> Bool {
            let type = mimeType.lowercased()
            return files.contains { pattern in
                pattern == "*/*" || pattern == type || (pattern.hasSuffix("/*") && type.hasPrefix(String(pattern.dropLast())))
            }
        }
    }

    private enum Entry {
        case file(name: String, original: String, mimeType: String)
        case url(String, title: String?)
        case text(String)

        var json: [String: Any] {
            switch self {
            case let .file(name, original, mimeType):
                return ["kind": "file", "file": name, "name": original, "mimeType": mimeType]
            case let .url(url, title):
                var entry: [String: Any] = ["kind": "url", "url": url]
                if let title { entry["title"] = title }
                return entry
            case let .text(text):
                return ["kind": "text", "text": text]
            }
        }
    }

    private var started = false

    override func viewDidLoad() {
        super.viewDidLoad()
        view.backgroundColor = .systemBackground

        let spinner = UIActivityIndicatorView(style: .medium)
        spinner.startAnimating()

        let name = Bundle.main.object(forInfoDictionaryKey: "CFBundleDisplayName") as? String ?? ""
        let label = UILabel()
        label.text = name.isEmpty ? "Adding…" : "Adding to \(name)…"
        label.font = .preferredFont(forTextStyle: .body)
        label.textColor = .secondaryLabel
        label.adjustsFontForContentSizeCategory = true

        let stack = UIStackView(arrangedSubviews: [spinner, label])
        stack.axis = .vertical
        stack.spacing = 12
        stack.alignment = .center
        stack.translatesAutoresizingMaskIntoConstraints = false
        view.addSubview(stack)

        NSLayoutConstraint.activate([
            stack.centerXAnchor.constraint(equalTo: view.centerXAnchor),
            stack.centerYAnchor.constraint(equalTo: view.centerYAnchor),
        ])
    }

    override func viewDidAppear(_ animated: Bool) {
        super.viewDidAppear(animated)

        guard !started else { return }
        started = true

        let options = Options(.main)
        let items = (extensionContext?.inputItems as? [NSExtensionItem]) ?? []

        Task {
            let written = await Self.write(items, options)

            await MainActor.run {
                if written {
                    CFNotificationCenterPostNotification(
                        CFNotificationCenterGetDarwinNotifyCenter(),
                        CFNotificationName(Self.arrivedNotification as CFString),
                        nil, nil, true
                    )

                    if let url = options.openURL {
                        self.openContainingApp(url)
                    }
                }

                self.extensionContext?.completeRequest(returningItems: nil)
            }
        }
    }

    /// iOS gives share extensions no API to open their app, and Xcode compiles extensions without
    /// UIApplication.open. The responder chain still reaches the host UIApplication, so the method
    /// is called through the Objective-C runtime. Off unless share-receiver.open is set.
    private func openContainingApp(_ url: URL) {
        typealias Open = @convention(c) (NSObject, Selector, URL, NSDictionary, (@convention(block) (Bool) -> Void)?) -> Void
        let selector = NSSelectorFromString("openURL:options:completionHandler:")

        var responder: UIResponder? = self
        while let current = responder {
            if current is UIApplication, current.responds(to: selector) {
                let open = unsafeBitCast(current.method(for: selector), to: Open.self)
                open(current, selector, url, NSDictionary(), nil)
                return
            }
            responder = current.next
        }
    }

    // MARK: Writing the share

    private static func write(_ items: [NSExtensionItem], _ options: Options) async -> Bool {
        let fileManager = FileManager.default

        guard let group = options.appGroup,
              let container = fileManager.containerURL(forSecurityApplicationGroupIdentifier: group) else {
            NSLog("share-receiver: the App Group is missing from the extension's entitlements")
            return false
        }

        let inbox = container.appendingPathComponent("FirstlightShareReceiver/inbox", isDirectory: true)
        removeStalePartials(in: inbox)

        let receivedAt = Int64(Date().timeIntervalSince1970 * 1000)
        let id = String(format: "%013lld-%08x", receivedAt, UInt32.random(in: .min ... .max))
        let partial = inbox.appendingPathComponent(".\(id).partial", isDirectory: true)

        do {
            try fileManager.createDirectory(at: partial, withIntermediateDirectories: true)
        } catch {
            NSLog("share-receiver: could not create the inbox: \(error)")
            return false
        }

        var entries: [Entry] = []
        var skipped = 0
        var fileIndex = 0

        // One attachment at a time, so items keep the order they were shared in.
        for item in items {
            let title = item.attributedTitle?.string ?? item.attributedContentText?.string

            for provider in item.attachments ?? [] {
                guard entries.count < options.maxItems else {
                    skipped += 1
                    continue
                }

                if let entry = await receive(provider, title: title, index: fileIndex, into: partial, options) {
                    if case .file = entry { fileIndex += 1 }
                    entries.append(entry)
                } else {
                    skipped += 1
                }
            }
        }

        guard !entries.isEmpty else {
            try? fileManager.removeItem(at: partial)
            return false
        }

        let manifest: [String: Any] = [
            "version": 1,
            "id": id,
            "receivedAt": receivedAt,
            "platform": "ios",
            "skipped": skipped,
            "items": entries.map(\.json),
        ]

        do {
            let data = try JSONSerialization.data(withJSONObject: manifest)
            try data.write(to: partial.appendingPathComponent("share.json"), options: .atomic)
            try fileManager.moveItem(at: partial, to: inbox.appendingPathComponent(id, isDirectory: true))
            return true
        } catch {
            NSLog("share-receiver: could not save the share: \(error)")
            try? fileManager.removeItem(at: partial)
            return false
        }
    }

    private static func receive(_ provider: NSItemProvider, title: String?, index: Int, into directory: URL, _ options: Options) async -> Entry? {
        let types = provider.registeredTypeIdentifiers.compactMap(UTType.init)
        let isFile = types.contains { $0.conforms(to: .fileURL) } || provider.suggestedName.map { !($0 as NSString).pathExtension.isEmpty } == true

        // A web link, such as from Safari.
        if options.urls, !isFile, types.contains(where: { $0.conforms(to: .url) }),
           let url = await loadURL(provider), !url.isFileURL {
            return .url(url.absoluteString, title: title)
        }

        // Text, such as from Notes, or a link shared as text.
        if !isFile, types.contains(where: { $0.conforms(to: .plainText) }),
           options.text || options.urls, let text = await loadText(provider) {
            let trimmed = text.trimmingCharacters(in: .whitespacesAndNewlines)

            if options.urls, let url = URL(string: trimmed), ["http", "https"].contains(url.scheme?.lowercased() ?? ""), !trimmed.contains(" ") {
                return .url(trimmed, title: title)
            }

            if options.text, !trimmed.isEmpty {
                return .text(trimmed)
            }
        }

        // A file, including photos and videos.
        let fileType = types.first { type in
            type.conforms(to: .data) && !type.conforms(to: .url) && options.acceptsFile(mimeType: type.preferredMIMEType ?? "application/octet-stream")
        }

        guard let fileType else { return nil }

        return await copyFile(provider, type: fileType, index: index, into: directory)
    }

    private static func copyFile(_ provider: NSItemProvider, type: UTType, index: Int, into directory: URL) async -> Entry? {
        let suggestedName = provider.suggestedName

        return await withCheckedContinuation { continuation in
            provider.loadFileRepresentation(forTypeIdentifier: type.identifier) { source, error in
                // The system deletes the source when this handler returns, so copy it now.
                guard let source else {
                    NSLog("share-receiver: could not load a shared file: \(String(describing: error))")
                    continuation.resume(returning: nil)
                    return
                }

                var original = suggestedName ?? source.lastPathComponent
                if (original as NSString).pathExtension.isEmpty, let ext = type.preferredFilenameExtension {
                    original += ".\(ext)"
                }

                let name = fileName(index: index, original: original)

                do {
                    try FileManager.default.copyItem(at: source, to: directory.appendingPathComponent(name))
                    continuation.resume(returning: .file(name: name, original: original, mimeType: type.preferredMIMEType ?? "application/octet-stream"))
                } catch {
                    NSLog("share-receiver: could not copy a shared file: \(error)")
                    continuation.resume(returning: nil)
                }
            }
        }
    }

    private static func loadURL(_ provider: NSItemProvider) async -> URL? {
        await withCheckedContinuation { continuation in
            provider.loadItem(forTypeIdentifier: UTType.url.identifier, options: nil) { item, _ in
                switch item {
                case let url as URL: continuation.resume(returning: url)
                case let data as Data: continuation.resume(returning: URL(dataRepresentation: data, relativeTo: nil))
                case let string as String: continuation.resume(returning: URL(string: string))
                default: continuation.resume(returning: nil)
                }
            }
        }
    }

    private static func loadText(_ provider: NSItemProvider) async -> String? {
        await withCheckedContinuation { continuation in
            provider.loadItem(forTypeIdentifier: UTType.plainText.identifier, options: nil) { item, _ in
                switch item {
                case let string as String: continuation.resume(returning: string)
                case let attributed as NSAttributedString: continuation.resume(returning: attributed.string)
                case let data as Data: continuation.resume(returning: String(data: data, encoding: .utf8))
                default: continuation.resume(returning: nil)
                }
            }
        }
    }

    /// A name for file [index] that keeps its original name and sorts in share order.
    private static func fileName(index: Int, original: String) -> String {
        var cleaned = original.components(separatedBy: CharacterSet(charactersIn: "/\\:").union(.controlCharacters)).joined(separator: "_")
        while cleaned.hasPrefix(".") { cleaned.removeFirst() }
        if cleaned.isEmpty { cleaned = "file" }

        return String(format: "%03d-", index) + String(cleaned.prefix(120))
    }

    /// Partials left by an extension that was killed mid-share.
    private static func removeStalePartials(in inbox: URL) {
        let fileManager = FileManager.default
        let cutoff = Date().addingTimeInterval(-staleAfter)

        guard let entries = try? fileManager.contentsOfDirectory(at: inbox, includingPropertiesForKeys: [.contentModificationDateKey]) else {
            return
        }

        for entry in entries where entry.lastPathComponent.hasPrefix(".") && entry.lastPathComponent.hasSuffix(".partial") {
            let modified = (try? entry.resourceValues(forKeys: [.contentModificationDateKey]))?.contentModificationDate ?? .distantPast
            if modified < cutoff {
                try? fileManager.removeItem(at: entry)
            }
        }
    }
}
