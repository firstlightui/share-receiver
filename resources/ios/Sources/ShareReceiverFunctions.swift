import Foundation

/// Called by NativePHP as the app starts: listen for shares the extension writes while the app runs.
func shareReceiverInit() {
    ShareReceiverInbox.observeArrivals()
}

/// The inbox the share extension writes and PHP reads, in the App Group both belong to.
///
/// The extension runs in a process of its own, so it can't reach PHP. It posts a Darwin
/// notification after each share instead, which a running app turns into SharesArrived. A share
/// made while the app is suspended or closed is announced when the app comes forward or starts.
enum ShareReceiverInbox {
    /// Matches FirstlightUI\ShareReceiver\Events\SharesArrived in PHP.
    static let arrivedEvent = "FirstlightUI\\ShareReceiver\\Events\\SharesArrived"

    /// Matches IosShareExtension::ARRIVED_NOTIFICATION in PHP and the extension.
    static let arrivedNotification = "dev.firstlightui.share-receiver.arrived"

    static var directory: URL {
        let fileManager = FileManager.default
        let group = Bundle.main.object(forInfoDictionaryKey: "FirstlightShareReceiverAppGroup") as? String

        // Without the App Group entitlement the extension can't write here either; the fallback
        // only keeps PHP working, with an inbox that stays empty.
        let base = group.flatMap { fileManager.containerURL(forSecurityApplicationGroupIdentifier: $0) }
            ?? fileManager.urls(for: .applicationSupportDirectory, in: .userDomainMask)[0]

        let directory = base.appendingPathComponent("FirstlightShareReceiver/inbox", isDirectory: true)
        try? fileManager.createDirectory(at: directory, withIntermediateDirectories: true)

        return directory
    }

    static func observeArrivals() {
        CFNotificationCenterAddObserver(
            CFNotificationCenterGetDarwinNotifyCenter(),
            nil,
            { _, _, _, _, _ in
                _ = NativeElementBridge.sendNativeEvent(eventName: ShareReceiverInbox.arrivedEvent, payloadJson: "{}")
            },
            arrivedNotification as CFString,
            nil,
            .deliverImmediately
        )
    }
}

/// Bridge functions called from PHP through nativephp_call().
enum ShareReceiverFunctions {

    /// ShareReceiver.Inbox {} -> {"path"}: the inbox directory, created when missing.
    class Inbox: BridgeFunction {
        func execute(parameters: [String: Any]) throws -> [String: Any] {
            BridgeResponse.success(data: ["path": ShareReceiverInbox.directory.path])
        }
    }
}
