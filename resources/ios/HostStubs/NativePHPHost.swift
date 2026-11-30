import Foundation

// Stand-ins for NativePHP host types, used only by bin/typecheck-ios. Signatures copied from
// nativephp/mobile 4.9 resources/xcode/NativePHP/{Bridge/BridgeRouter,NativeRender/NativeElementBridge}.swift.
// Keep them in sync when upgrading NativePHP; a real build is the final check.

protocol BridgeFunction {
    func execute(parameters: [String: Any]) throws -> [String: Any]
}

struct BridgeResponse {
    static func success(data: [String: Any] = [:]) -> [String: Any] {
        data
    }

    static func error(code: String, message: String, data: [String: Any] = [:]) -> [String: Any] {
        ["status": "error", "code": code, "message": message, "data": data]
    }
}

final class NativeElementBridge {
    @discardableResult
    static func sendNativeEvent(eventName: String, payloadJson: String) -> Bool {
        false
    }
}
