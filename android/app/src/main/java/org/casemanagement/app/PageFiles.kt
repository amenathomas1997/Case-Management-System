package org.casemanagement.app

import org.json.JSONObject

/*
 * 4.49.0: a file a website page answers with (a spreadsheet, a ZIP, a PDF, a page to print). It is
 * treated as a client's downloaded document is (Api.download): streamed to a file in the app's own
 * temporary folder and never held in memory, none on a phone with no screen lock, nothing left
 * after a failure or a change of account, removed at sign-out and after two weeks (Api's start-up).
 */

/** A file that arrived: where it is, and its name as the server gave it (made safe). */
class PageFile(val file: java.io.File, val name: String)

/** The answer to a read or a save of a described page: JSON ([reply]), or a file ([file]; [reply] then holds nothing of it). */
class PageAnswer(val reply: JSONObject, val file: PageFile? = null)

/** Why a phone with no screen lock keeps no file (the same words as for a client's document). */
const val NO_LOCK_NO_FILE = "This phone has no screen lock, so documents are not saved on it to open. Open it on the website, or set a screen lock in Settings."

/** Where one request's file answer is streamed to ([Api.page]). [canKeep]: whether this phone may keep client data at all. */
class PageFileSink(private val folder: java.io.File, private val canKeep: () -> Boolean) {
    var file: java.io.File? = null
        private set

    /**
     * Streams [body] into a file named as [disposition] says. Refused, with nothing read, on a
     * phone that may keep no file; a stream that stops part-way leaves nothing behind, and is said
     * as what it was: the connection was lost while it came, or the phone could not keep it.
     */
    fun receive(disposition: String?, body: java.io.InputStream) {
        if (!canKeep()) { try { body.close() } catch (e: java.io.IOException) { }; throw ApiException(NO_LOCK_NO_FILE) }
        val name = PageRules.fileName(disposition)
        folder.mkdirs()
        // Under a temporary name until it is whole (start-up removes what an app that was closed left).
        val part = java.io.File(folder, "$name.part.tmp")
        try {
            body.use { input ->
                part.outputStream().use { out ->
                    val buffer = ByteArray(64 * 1024)
                    while (true) {
                        val n = try { input.read(buffer) } catch (e: java.io.IOException) { throw ApiException(PageRules.FILE_CUT_SHORT) }
                        if (n < 0) break
                        out.write(buffer, 0, n)
                    }
                }
            }
            val whole = java.io.File(folder, name)
            whole.delete()
            if (!part.renameTo(whole)) throw ApiException(PageRules.FILE_NOT_KEPT)
            file = whole
        } catch (e: Exception) {
            part.delete()
            // Not the connection (that is said above): the phone could not write it (no space left).
            throw e as? ApiException ?: ApiException(PageRules.FILE_NOT_KEPT)
        }
    }

    /** The request did not end well after all (the account changed meanwhile): nothing of it stays on the phone. */
    fun discard() {
        file?.delete()
        file = null
    }
}
