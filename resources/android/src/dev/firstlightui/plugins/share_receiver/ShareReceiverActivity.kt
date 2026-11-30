package dev.firstlightui.plugins.share_receiver

import android.app.Activity
import android.content.ContentResolver
import android.content.Intent
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.provider.OpenableColumns
import android.util.Log
import android.webkit.MimeTypeMap
import com.nativephp.mobile.ui.MainActivity
import com.nativephp.mobile.ui.nativerender.NativeElementBridge
import java.io.File

/**
 * Receives ACTION_SEND and ACTION_SEND_MULTIPLE from the share sheet.
 *
 * The activity is invisible and lives only while it copies the share into the inbox, on a worker
 * thread so a large file can't freeze it. Items keep the order the sending app gave them. It never
 * touches the app's screen or PHP directly, so it works the same whether the app was running or
 * not: a running app hears SharesArrived, and a closed one finds the share when it next opens.
 * Afterwards it opens the app at the configured path, if any.
 */
class ShareReceiverActivity : Activity() {

    companion object {
        private const val TAG = "ShareReceiver"
        private const val META = "dev.firstlightui.share_receiver."
        private const val MAIN_ACTIVITY = "com.nativephp.mobile.ui.MainActivity"
        private val WEB_URL = Regex("^https?://\\S+$", RegexOption.IGNORE_CASE)
        private val URL_IN_TEXT = Regex("https?://\\S+", RegexOption.IGNORE_CASE)
    }

    private class Options(
        val files: List<String>,
        val urls: Boolean,
        val text: Boolean,
        val maxItems: Int,
        val open: String?,
    )

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)

        // Recreated after a configuration change: the first instance is still copying.
        if (savedInstanceState != null) {
            return
        }

        val received = intent
        val options = options()

        Thread({
            val written = try {
                receive(received, options)
            } catch (e: Throwable) {
                Log.e(TAG, "Could not receive share", e)
                false
            }

            runOnUiThread {
                if (written) {
                    notifyRunningApp()
                }

                if (written && !options.open.isNullOrEmpty()) {
                    openApp(options.open)
                }

                finish()
            }
        }, "firstlight-share-receiver").start()
    }

    private fun receive(intent: Intent, options: Options): Boolean {
        val draft = ShareInbox.begin(applicationContext)

        try {
            var index = 0

            fun hasRoom(): Boolean {
                if (draft.count >= options.maxItems) {
                    draft.skipped++
                    return false
                }
                return true
            }

            for (uri in streams(intent)) {
                if (!hasRoom()) continue

                if (!copy(uri, index, draft, options)) {
                    draft.skipped++
                    continue
                }

                index++
            }

            val text = intent.getCharSequenceExtra(Intent.EXTRA_TEXT)?.toString()?.trim()
            val subject = intent.getStringExtra(Intent.EXTRA_SUBJECT)?.trim()?.ifEmpty { null }

            if (!text.isNullOrEmpty() && hasRoom()) {
                when {
                    options.urls && WEB_URL.matches(text) -> draft.addUrl(text, subject)
                    options.text -> draft.addText(text)
                    // Many apps share a link as "Title https://…".
                    options.urls -> URL_IN_TEXT.find(text)?.let { draft.addUrl(it.value, subject) } ?: draft.skipped++
                    else -> draft.skipped++
                }
            }

            val committed = draft.commit()

            if (!committed) {
                Log.w(TAG, "Dropped a share with nothing this app accepts (${draft.skipped} items skipped)")
            }

            return committed
        } catch (e: Throwable) {
            draft.abandon()
            throw e
        }
    }

    private fun streams(intent: Intent): List<Uri> = when (intent.action) {
        Intent.ACTION_SEND -> listOfNotNull(
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
                intent.getParcelableExtra(Intent.EXTRA_STREAM, Uri::class.java)
            } else {
                @Suppress("DEPRECATION")
                intent.getParcelableExtra(Intent.EXTRA_STREAM) as? Uri
            }
        )
        Intent.ACTION_SEND_MULTIPLE -> (
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
                intent.getParcelableArrayListExtra(Intent.EXTRA_STREAM, Uri::class.java)
            } else {
                @Suppress("DEPRECATION")
                intent.getParcelableArrayListExtra<Uri>(Intent.EXTRA_STREAM)
            }
        )?.filterNotNull() ?: emptyList()
        else -> emptyList()
    }

    /** Copy one shared file into the draft, or return false when it isn't accepted or readable. */
    private fun copy(uri: Uri, index: Int, draft: ShareInbox.Draft, options: Options): Boolean {
        // A file:// stream could name this app's own private files.
        if (uri.scheme != ContentResolver.SCHEME_CONTENT) {
            Log.w(TAG, "Skipped a shared stream that is not a content URI: ${uri.scheme}")
            return false
        }

        val resolver = contentResolver
        val mimeType = resolver.getType(uri)
            ?: MimeTypeMap.getSingleton().getMimeTypeFromExtension(MimeTypeMap.getFileExtensionFromUrl(uri.toString()).lowercase())
            ?: "application/octet-stream"

        if (!accepts(mimeType, options.files)) {
            Log.w(TAG, "Skipped a shared $mimeType, which config/share-receiver.php does not accept")
            return false
        }

        val name = displayName(resolver, uri) ?: run {
            val extension = MimeTypeMap.getSingleton().getExtensionFromMimeType(mimeType)
            "shared" + if (extension != null) ".$extension" else ""
        }
        val file = ShareInbox.fileName(index, name)

        return try {
            val input = resolver.openInputStream(uri) ?: return false
            input.use { source -> File(draft.directory, file).outputStream().use { source.copyTo(it) } }
            draft.addFile(file, name, mimeType)
            true
        } catch (e: Exception) {
            Log.e(TAG, "Could not copy a shared file", e)
            File(draft.directory, file).delete()
            false
        }
    }

    private fun accepts(mimeType: String, patterns: List<String>): Boolean {
        val type = mimeType.lowercase()
        return patterns.any { pattern ->
            pattern == "*/*" || pattern == type || (pattern.endsWith("/*") && type.startsWith(pattern.dropLast(1)))
        }
    }

    private fun displayName(resolver: ContentResolver, uri: Uri): String? = try {
        resolver.query(uri, arrayOf(OpenableColumns.DISPLAY_NAME), null, null, null)?.use { cursor ->
            val column = cursor.getColumnIndex(OpenableColumns.DISPLAY_NAME)
            if (cursor.moveToFirst() && column >= 0) cursor.getString(column) else null
        }
    } catch (e: Exception) {
        null
    } ?: uri.lastPathSegment?.substringAfterLast('/')

    /**
     * Wake a running app's screen. When the app isn't running there is no screen and no PHP to
     * tell, and the share is announced as the app starts, so this only acts when MainActivity is up.
     */
    private fun notifyRunningApp() {
        if (MainActivity.instance == null) {
            return
        }

        try {
            NativeElementBridge.sendNativeEvent(ShareInbox.ARRIVED_EVENT, "{}")
        } catch (e: Throwable) {
            Log.w(TAG, "Could not tell the app about the share; it will find it when it comes forward", e)
        }
    }

    private fun openApp(path: String) {
        try {
            startActivity(
                Intent().setClassName(this, MAIN_ACTIVITY)
                    .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP or Intent.FLAG_ACTIVITY_CLEAR_TOP)
                    .putExtra("notification_url", path)
            )
        } catch (e: Exception) {
            Log.e(TAG, "Could not open the app after a share", e)
        }
    }

    private fun options(): Options {
        val meta = try {
            val info = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
                packageManager.getActivityInfo(componentName, PackageManager.ComponentInfoFlags.of(PackageManager.GET_META_DATA.toLong()))
            } else {
                @Suppress("DEPRECATION")
                packageManager.getActivityInfo(componentName, PackageManager.GET_META_DATA)
            }
            info.metaData
        } catch (e: Exception) {
            null
        }

        // aapt compiles meta-data values such as "true" and "20" as Boolean and Integer, so read
        // every value through toString() rather than the typed getters.
        fun value(name: String): String? = meta?.get(META + name)?.toString()

        return Options(
            files = value("files").orEmpty().split(',').map { it.trim().lowercase() }.filter { it.isNotEmpty() },
            urls = value("urls") == "true",
            text = value("text") == "true",
            maxItems = value("max_items")?.toIntOrNull() ?: 20,
            open = value("open")?.ifEmpty { null },
        )
    }
}
