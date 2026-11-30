package dev.firstlightui.plugins.share_receiver

import android.content.Context
import org.json.JSONArray
import org.json.JSONObject
import java.io.File
import java.security.SecureRandom

/**
 * The inbox directory PHP reads. Each share is a directory named "<received ms>-<8 hex>" holding
 * its files and a share.json, written in a hidden ".<id>.partial" directory and renamed when
 * complete, so PHP never sees half a share. Only PHP deletes shares, when the app is done with them.
 */
object ShareInbox {
    /** Matches FirstlightUI\ShareReceiver\Events\SharesArrived in PHP. */
    const val ARRIVED_EVENT = "FirstlightUI\\ShareReceiver\\Events\\SharesArrived"

    private const val STALE_PARTIAL_MS = 24L * 60 * 60 * 1000

    private val random = SecureRandom()

    fun directory(context: Context): File =
        File(context.filesDir, "firstlight-share-receiver/inbox").apply { mkdirs() }

    /** A share being written. Call [commit] once every item is in, or [abandon]. */
    class Draft internal constructor(val id: String, val receivedAt: Long, private val inbox: File) {
        val directory: File = File(inbox, ".$id.partial").apply { mkdirs() }
        private val items = JSONArray()
        var skipped = 0

        fun addFile(file: String, name: String, mimeType: String) {
            items.put(JSONObject().put("kind", "file").put("file", file).put("name", name).put("mimeType", mimeType))
        }

        fun addUrl(url: String, title: String?) {
            items.put(JSONObject().put("kind", "url").put("url", url).apply { if (title != null) put("title", title) })
        }

        fun addText(text: String) {
            items.put(JSONObject().put("kind", "text").put("text", text))
        }

        val count: Int get() = items.length()

        fun commit(): Boolean {
            if (items.length() == 0) {
                abandon()
                return false
            }

            val manifest = JSONObject()
                .put("version", 1)
                .put("id", id)
                .put("receivedAt", receivedAt)
                .put("platform", "android")
                .put("skipped", skipped)
                .put("items", items)

            File(directory, "share.json").writeText(manifest.toString())

            return directory.renameTo(File(inbox, id))
        }

        fun abandon() {
            directory.deleteRecursively()
        }
    }

    fun begin(context: Context): Draft {
        val inbox = directory(context)
        removeStalePartials(inbox)

        val now = System.currentTimeMillis()
        val id = "%013d-%08x".format(now, random.nextInt())

        return Draft(id, now, inbox)
    }

    /** A file name for item [index] that keeps its original name and sorts in share order. */
    fun fileName(index: Int, original: String): String {
        val cleaned = original
            .replace(Regex("[/\\\\:\\u0000-\\u001f]"), "_")
            .trimStart('.')
            .take(120)
            .ifBlank { "file" }

        return "%03d-%s".format(index, cleaned)
    }

    /** Partials left by a process that died mid-share. */
    private fun removeStalePartials(inbox: File) {
        val cutoff = System.currentTimeMillis() - STALE_PARTIAL_MS
        inbox.listFiles()?.forEach { entry ->
            if (entry.isDirectory && entry.name.startsWith(".") && entry.name.endsWith(".partial") && entry.lastModified() < cutoff) {
                entry.deleteRecursively()
            }
        }
    }
}
