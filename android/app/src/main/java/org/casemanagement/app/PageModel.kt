package org.casemanagement.app

import org.json.JSONObject

/*
 * 4.49.0: website pages in the app (the owner's decision of 2026-12-31: what was left on the
 * website is in the apps too). The server describes a website page as it describes an
 * administration section (page_read beside admin_section) and takes its forms back the same way
 * (page_save beside admin_save), so the ONE renderer of AdminScreens.kt draws both: it is told
 * which family a page belongs to, and nothing of it is copied. This file is the part with no
 * Android in it: the two families, the list of pages, the rules for a file a page answers with,
 * and the words. The unit tests (V449PagesTest) run it over the contract's own examples.
 *
 * Kept nowhere, as administration: a page's answer lives in memory for its screen only. The one
 * exception is a file a page sent, while it is offered to another app (see Api.page).
 */

/** The two families of described pages: which actions read and save one, and the key its id is sent under. */
enum class PageFamily(val id: String, val read: String, val save: String, val key: String, val noun: String) {
    ADMIN("admin", "admin_section", "admin_save", "section", "section"),
    PAGE("page", "page_read", "page_save", "page", "page");

    companion object {
        /** The family a link, a form or a "next" is marked with; unmarked, it is of the page it came in ([enclosing]). */
        fun of(marked: String?, enclosing: PageFamily): PageFamily = values().firstOrNull { it.id == marked } ?: enclosing
    }
}

/** Where a described page is read from: its family, its id, its own query, and the one part of it to show (a heading's anchor). */
data class PageTarget(val family: PageFamily, val section: String, val query: Map<String, String> = emptyMap(), val part: String? = null)

/** One page of the list the server sends (already only what this person may open). */
data class PageEntry(val id: String, val title: String, val summary: String, val group: String, val admin: Boolean)

data class PagesHome(val pages: List<PageEntry>, val proof: AdminProof?) {
    /** The pages under their group headings: groups in the order they first appear, pages in the server's order. */
    val groups: List<Pair<String, List<PageEntry>>> get() = pages.map { it.group }.distinct().map { g -> g to pages.filter { it.group == g } }
}

fun parsePages(r: JSONObject): PagesHome = PagesHome(
    r.optJSONArray("pages").objects().mapNotNull { p -> p.str("id")?.let { PageEntry(it, p.str("title") ?: it, p.str("summary") ?: "", p.str("group") ?: "", p.optBoolean("admin")) } },
    parseAdminProof(r.optJSONObject("proof")),
)

object PageRules {
    /** The first server that has website pages for the apps. */
    const val SERVER = "4.49"
    val ACTIONS = setOf("pages", "page_read", "page_save")

    /** The records the app has a screen of its own for. */
    val NATIVE = setOf("client", "track")

    /** Where a page's files are put, inside the folder opened documents are in. */
    const val FOLDER = "pages"

    const val MENU_TITLE = "Reports, billing and more"
    const val MENU_HINT = "Website pages in the app"
    const val NONE = "No more pages are available to your account."
    const val FORM_WHAT = "what you typed on this page"

    /* The app's own screens' ways in. */
    const val CLIENT_ZIP = "Download the client's file (ZIP)"
    const val CLIENT_ADMIN_STEPS = "Administrator steps for this record (legal hold, purge)"
    /** The anchor of the heading on the client's page those steps are under. */
    const val CLIENT_RECORDS_PART = "records-h"
    const val INVOICES_PAGE = "Payments, write-off, void and memo (Invoices page)"
    const val INVOICE_DOWNLOAD = "Download the invoice"
    const val TRACK_REPORT = "Training progress report"
    const val EVAL_REPORT = "Download or email the evaluation report"
    const val EQUIPMENT_IMPORT = "Import equipment"
    const val EQUIPMENT_LABELS = "QR labels"
    const val EQUIPMENT_PAGE = "Equipment page (loan from a scanned label, correct a last service date)"
    /** A row or button that waits for its page or file shows this in place of its words, as an administration button does. */
    const val DOWNLOADING = "Please wait…"
    const val ANOTHER_OPENING = "Another page is still being opened. Wait for it."
    /** The list of pages: what is being loaded, and the heading of the pages the server gives no group. */
    const val LIST_WHAT = "the list of pages"
    const val OTHER_GROUP = "Other"
    /** The client screen's heading over its two pages. */
    const val CLIENT_RECORDS_HEADING = "Record keeping"
    /** In a list of invoices the button names its invoice. */
    fun invoiceDownload(number: String): String = if (number.isBlank()) INVOICE_DOWNLOAD else "$INVOICE_DOWNLOAD $number"
    /** A link to a track: the app's own screen opens through the track's client, found among the person's active tracks. */
    const val TRACK_TITLE = "Track"
    const val TRACK_LOADING = "Loading track…"
    const val TRACK_NOT_HERE = "That track is not among your active tracks, so it cannot be opened here. Open it on the website."
    const val TRACK_ON_WEBSITE = "Open the track on the website"
    fun trackPath(id: Int): String = "track.php?id=$id"

    /* 4.49.1: the equipment label scanner (the iPhone's words; "the phone's Settings" as this app says it elsewhere). */
    const val SCAN_BUTTON = "Scan an equipment label"
    const val SCAN_TITLE = "Scan an equipment label"
    const val SCAN_HELP = "Point the camera at the QR code on the item's label. The item opens as soon as the label is read."
    const val SCAN_READ = "Label read: opening the item."
    const val SCAN_NOT_A_LABEL = "That code is not one of this system's equipment labels. Point the camera at the QR code printed on the item's label."
    const val SCAN_NO_CAMERA = "The app may not use the camera, so it cannot read a label. Allow the camera for this app in the phone's Settings, or open the Equipment page and choose the item there."
    const val SCAN_NOT_SUPPORTED = "This device cannot read a label with its camera. Open the Equipment page and choose the item there."
    const val EQUIPMENT_PAGE_INSTEAD = "Open the Equipment page instead"
    /** What a screen reader hears for the camera's picture: one plain stop. */
    const val SCAN_CAMERA = "Camera, looking for a label"

    /**
     * The item an equipment label names: the label's code is the address of the website's equipment
     * page with `scan=<number>`. Only that number is taken from the code: the address is never opened
     * and nothing else of it is used (labels are printed by the organisation's own site, whatever its
     * address was then). The iPhone's rule: an http or https address whose path ends `/equipment.php`
     * with exactly one `scan` value, of 1 to 9 digits, more than zero.
     */
    fun scanId(code: String): Int? {
        val text = code.trim()
        val colon = text.indexOf(':')
        if (colon <= 0) return null
        val scheme = text.substring(0, colon).lowercase()
        if (scheme != "https" && scheme != "http") return null
        val rest = text.substring(colon + 1).substringBefore('#')
        val mark = rest.indexOf('?')
        if (mark < 0) return null
        var path = rest.substring(0, mark)
        // "//host/path": the host is left out of the path.
        if (path.startsWith("//")) path = path.indexOf('/', 2).let { if (it < 0) "" else path.substring(it) }
        if (percentDecoded(path)?.endsWith("/equipment.php") != true) return null
        val values = rest.substring(mark + 1).split('&').mapNotNull { item ->
            val eq = item.indexOf('=')
            // A name with no "=" has no value: it does not count.
            if (eq < 0 || percentDecoded(item.substring(0, eq)) != "scan") null else percentDecoded(item.substring(eq + 1)) ?: ""
        }
        val value = values.singleOrNull() ?: return null
        if (value.isEmpty() || value.length > 9 || !value.all { it in '0'..'9' }) return null
        return value.toInt().takeIf { it > 0 }
    }

    /** [s] with its %XX parts read as UTF-8; null when one of them is not two hex digits. "+" stays "+". */
    private fun percentDecoded(s: String): String? {
        if ('%' !in s) return s
        val bytes = s.toByteArray(Charsets.UTF_8)
        val out = java.io.ByteArrayOutputStream(bytes.size)
        fun hex(b: Byte): Int = Character.digit(b.toInt().toChar(), 16)
        var i = 0
        while (i < bytes.size) {
            if (bytes[i] == '%'.code.toByte()) {
                if (i + 2 >= bytes.size) return null
                val high = hex(bytes[i + 1]); val low = hex(bytes[i + 2])
                if (high < 0 || low < 0) return null
                out.write(high * 16 + low); i += 3
            } else { out.write(bytes[i].toInt()); i++ }
        }
        return String(out.toByteArray(), Charsets.UTF_8)
    }

    /** The one button shown when a page has more for an administrator who has not just proved who they are. */
    const val ADMIN_PARTS = "Confirm it is you to see the administrator parts of this page"

    /** Why the proof is asked by that button, said in the dialog before anything is typed (the iPhone's sentence, for a phone). */
    fun adminPartsWhy(proof: AdminProof?): String =
        "Parts of this page are shown only to an administrator who has just confirmed who they are. Enter your account password, then " +
        (if (proof?.codeKind == "email") "the 6-digit code that is emailed to you" else "the 6-digit code from your authenticator app") +
        ". It lasts ${proof?.lastsMinutes ?: 10} minutes, on this phone only. Confirming changes nothing by itself."

    /** After the proof the page is read again: said once when it now shows those parts, and when the server still does not. */
    const val PARTS_SHOWN = "Confirmed. The administrator parts of this page are shown now."
    const val PARTS_NOT_SHOWN = "The server did not show the administrator parts of this page. Try confirming again, or use the website."

    const val WEBSITE_TITLE = "Done on the website"
    const val READ_FAILED = "That page could not be opened."

    /** A file that did not arrive whole, or could not be written (the iPhone's sentences). Nothing of it is kept. */
    const val FILE_NOT_KEPT = "The server sent a file, but it could not be saved on this device to open. Free some space, then ask for it again."
    const val FILE_CUT_SHORT = "The connection was lost while the file was arriving, so it was not kept. Ask for it again."

    /** The app locked while a link's page was on its way: nothing a page answered is opened under the lock. */
    const val LOCKED_MEANWHILE = "The app locked before the page arrived, so it was not opened. Choose it again."

    /** The button of a screen whose page was a file (there is nothing else to show): "Download it again: NAME". */
    const val FILE_ONLY_AGAIN = "Download it again"

    /**
     * Whether an answer is a file: it has a Content-Disposition header and its type is not JSON.
     * Decided from the headers alone, before anything of the body is read.
     */
    fun isFile(disposition: String?, contentType: String?): Boolean {
        if (disposition.isNullOrBlank()) return false
        val type = contentType?.substringBefore(';')?.trim()?.lowercase() ?: ""
        return type != "application/json" && !type.endsWith("+json")
    }

    /**
     * The file's name from its Content-Disposition header, made safe to be a file's name on the
     * phone (as a downloaded document's is): no folder, nothing but letters, digits, dot, dash,
     * underscore and space, at most 80 characters (a longer one keeps its ending). "download" when the header names none.
     */
    fun fileName(disposition: String?): String {
        val d = disposition ?: ""
        val plain = Regex("filename=\"?([^\";]+)", RegexOption.IGNORE_CASE).find(d)?.groupValues?.get(1)
        val encoded = Regex("filename\\*=[^']*'[^']*'([^;]+)", RegexOption.IGNORE_CASE).find(d)?.groupValues?.get(1)
            ?.let { try { java.net.URLDecoder.decode(it.trim().replace("+", "%2B"), "UTF-8") } catch (e: Exception) { null } }
        val safe = (plain ?: encoded)?.substringAfterLast('/')?.substringAfterLast('\\')
            ?.replace(Regex("[^A-Za-z0-9._ -]"), "_")?.trim('.', ' ')?.ifEmpty { null } ?: return "download"
        if (safe.length <= 80) return safe
        // Cut to 80 characters, keeping the ending (it says what kind of file this is).
        val ending = safe.substringAfterLast('.', "").takeIf { it.isNotEmpty() && it.length <= 10 }?.let { ".$it" } ?: ""
        return safe.dropLast(ending.length).take(80 - ending.length).trim('.', ' ') + ending
    }

    /** How a link opens: the app's own screen for a record, a website page in the app, an administration section, an address, or not at all. */
    enum class Opens { RECORD, PAGE, SECTION, ADDRESS, NOTHING }

    fun opens(link: AdminLink): Opens = when {
        link.native != null && link.nativeId > 0 -> Opens.RECORD
        link.section != null && link.family == PageFamily.PAGE -> Opens.PAGE
        link.section != null -> Opens.SECTION
        link.url != null -> Opens.ADDRESS
        else -> Opens.NOTHING
    }

    /** Said once when a file has arrived. */
    fun downloaded(name: String): String = "Downloaded $name."

    const val NOT_A_FILE = "The server did not send a file, so nothing was downloaded."

    /**
     * A file was asked for ([asked], with [query]) and the server answered with a described page
     * instead (the client's ZIP for an administrator who has not just proved who they are: one
     * sentence, and "Confirm it is you to see the administrator parts of this page"). That page is
     * opened as a page, where it is read from this answer and not asked for twice; after the proof
     * it is read again and the file arrives. Null for an answer that is not a described page: then
     * [notAFile] says why nothing was downloaded.
     */
    /**
     * The file came when the page on screen was read again after the proof for its administrator
     * parts ([partsAsked]), and that page had nothing to fill in: the page was only standing in for
     * the file, so it gives way to it. A page with a form stays (what was typed in it is kept).
     */
    fun fileReplacesPage(partsAsked: Boolean, shown: AdminPage?): Boolean = partsAsked && shown != null && shown.adminParts && shown.forms.isEmpty()

    fun pageInsteadOfFile(reply: JSONObject, asked: String, query: Map<String, String>): AdminPage? =
        if (reply.optBoolean("ok") && reply.optJSONArray("blocks") != null) parseAdminPage(reply, asked, query, PageFamily.PAGE) else null

    /**
     * A file was asked for and the server's answer is neither a file nor a described page
     * ([pageInsteadOfFile]): nothing is taken for the file. What to say: the answer's own error
     * when it gave one, otherwise [NOT_A_FILE].
     */
    fun notAFile(reply: JSONObject): String =
        parseAdminMessages(reply.optJSONArray("messages")).filter { it.type == "error" }.joinToString(" ") { it.text }.ifEmpty { NOT_A_FILE }

    /** The file types the document picker shows for these file name endings. */
    private val TYPES = mapOf(
        "csv" to listOf("text/csv", "text/comma-separated-values", "application/csv", "application/vnd.ms-excel", "text/plain"),
        "txt" to listOf("text/plain"), "pdf" to listOf("application/pdf"), "rtf" to listOf("application/rtf", "text/rtf"),
        "png" to listOf("image/png"), "jpg" to listOf("image/jpeg"), "jpeg" to listOf("image/jpeg"),
        "doc" to listOf("application/msword"), "docx" to listOf("application/vnd.openxmlformats-officedocument.wordprocessingml.document"),
        "xls" to listOf("application/vnd.ms-excel"), "xlsx" to listOf("application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"),
        "ppt" to listOf("application/vnd.ms-powerpoint"), "pptx" to listOf("application/vnd.openxmlformats-officedocument.presentationml.presentation"),
    )

    /**
     * What the system's document picker is asked to show for a file field: the types the field
     * accepts (a type as it is; a file name ending as its types, and a spreadsheet file under every
     * type phones give a CSV). Any file when the field accepts anything, or names an ending this
     * list does not know: the server checks the file either way.
     */
    fun pickerTypes(accept: List<String>): List<String> {
        val out = LinkedHashSet<String>()
        for (raw in accept) {
            val a = raw.trim().lowercase()
            when {
                a.isEmpty() -> { }
                a == "text/csv" -> out.addAll(TYPES.getValue("csv"))
                a.contains('/') -> out.add(a)
                a.startsWith(".") -> out.addAll(TYPES[a.drop(1)] ?: return listOf("*/*"))
                else -> return listOf("*/*")
            }
        }
        return if (out.isEmpty()) listOf("*/*") else out.toList()
    }

    /** How many rows of a long table are built at a time. */
    const val TABLE_ROWS = 100

    /** The button under a long table's rows: [left] rows are not built yet. */
    fun moreRows(left: Int): String = when {
        left <= 1 -> "Show the last row"
        left <= TABLE_ROWS -> "Show the last $left rows"
        else -> "Show the next $TABLE_ROWS rows ($left left)"
    }
}
