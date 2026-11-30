package dev.firstlightui.plugins.share_receiver

import androidx.fragment.app.FragmentActivity
import com.nativephp.mobile.bridge.BridgeFunction
import com.nativephp.mobile.bridge.BridgeResponse

/** Bridge functions called from PHP through nativephp_call(). */
object ShareReceiverFunctions {
    /** ShareReceiver.Inbox {} -> {"path"}: the inbox directory, created when missing. */
    class Inbox(private val activity: FragmentActivity) : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> =
            BridgeResponse.success(mapOf("path" to ShareInbox.directory(activity.applicationContext).absolutePath))
    }
}
