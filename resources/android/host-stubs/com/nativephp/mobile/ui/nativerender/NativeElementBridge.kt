// Stand-in for NativePHP's NativeElementBridge, used only by the hostCheck compile.
// Signatures copied from nativephp/mobile 4.9 resources/androidstudio/.../ui/nativerender/NativeElementBridge.kt.
package com.nativephp.mobile.ui.nativerender

class NativeElementBridge {
    companion object {
        fun sendNativeEvent(eventName: String, payloadJson: String) {}
    }
}
