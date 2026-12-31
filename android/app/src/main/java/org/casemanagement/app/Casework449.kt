package org.casemanagement.app

import org.json.JSONArray
import org.json.JSONObject

/*
 * 4.49.0: the daily casework the website had and the apps did not, on the server's new actions
 * (inc/api_449.php): closed sessions, several ended sessions recorded at once, homework practice
 * and feedback, a homework draft from a note, the documentation review's acknowledgement, a new
 * referral, a draft invoice from a track, client requests published and closed, a note's earlier
 * versions, AI quality ratings, a work entry's signature, and lists read a page at a time.
 *
 * This file is the part with no screen in it: what is asked, what is sent and how an answer is
 * read. None of these changes is kept to send later: each is sent once, with a signal.
 */

/** Where a list read a page at a time stands: the server's count of all rows, and whether more can be asked for. */
data class PageInfo(val total: Int, val more: Boolean)

object Paging {
    /**
     * Reads the paging fields of a reply whose rows so far number [shown] (this page included).
     * The count is the server's `total` (or its older name [totalKey]); an older server sends no
     * `more`, and then there is more when its count is above what is shown.
     */
    fun info(r: JSONObject, shown: Int, totalKey: String? = null): PageInfo {
        val total = listOfNotNull(totalKey, "total").firstOrNull { r.has(it) && !r.isNull(it) }?.let { r.optInt(it, shown) } ?: shown
        val more = if (r.has("more") && !r.isNull("more")) r.optBoolean("more") else total > shown
        return PageInfo(maxOf(total, shown), more)
    }

    /** [query] with the next page asked for: the rows after the [shown] already here. */
    fun next(query: Map<String, String>, shown: Int, limit: Int? = null, offsetKey: String = "offset"): Map<String, String> =
        query + (offsetKey to shown.toString()) + (limit?.let { mapOf("limit" to it.toString()) } ?: emptyMap())

    /** The rows of [page] that are not already in [have] (a row added on the server meanwhile shifts a page by one). */
    fun <T> fresh(have: List<T>, page: List<T>, id: (T) -> Int): List<T> {
        val seen = have.map(id).toSet()
        return page.filter { id(it) !in seen }
    }
}

/* ---------- Closed sessions, and several ended sessions recorded at once ---------- */

data class ClosedSession(
    val id: Int, val startAt: String?, val endAt: String?, val status: String, val clientId: Int, val client: String,
    val instructor: String?, val trackId: Int?, val trackTitle: String?, val location: String?, val remote: Boolean, val notes: String?,
    val groupUid: String?, val checkedInAt: String?, val clientTime: String?, val notePending: Boolean, val canWriteNote: Boolean, val workLogId: Int?,
)

data class ClosedSessions(
    val sessions: List<ClosedSession>, val page: PageInfo, val statuses: List<String>, val offices: List<Pair<String, String>>,
    val filtered: Boolean, val emptyText: String,
)

/** The Closed sessions filters; dates are YYYY-MM-DD ("" for none). */
data class ClosedFilters(val clientId: String = "", val officeId: String = "", val status: String = "", val from: String = "", val to: String = "", val mine: Boolean = false) {
    val any: Boolean get() = clientId.isNotEmpty() || officeId.isNotEmpty() || status.isNotEmpty() || from.isNotEmpty() || to.isNotEmpty() || mine

    fun query(): Map<String, String> = buildMap {
        if (clientId.isNotEmpty()) put("client_id", clientId)
        if (officeId.isNotEmpty()) put("office_id", officeId)
        if (status.isNotEmpty()) put("status", status)
        if (from.isNotEmpty()) put("from", from)
        if (to.isNotEmpty()) put("to", to)
        if (mine) put("mine", "1")
    }
}

data class CloseChoice(val id: Int, val label: String)

/** The form to record several ended sessions at once, in the server's words. */
data class CloseChoices(
    val sessions: List<CloseChoice>, val offered: Boolean, val title: String, val sessionsLabel: String, val toLabel: String,
    val toChoices: List<Pair<String, String>>, val toDefault: String, val button: String, val confirm: String,
)

data class CloseSkipped(val id: Int, val name: String, val why: String)

/** What recording several sessions did: how many, the server's sentence, and each one it could not record with why. */
data class CloseResult(val recorded: Int, val recordedIds: List<Int>, val to: String, val skipped: List<CloseSkipped>, val message: String) {
    /** Each skipped session as one line: "Jordan Example, Mon Dec 28, 10:00 AM: Its outcome was already recorded." */
    val skippedLines: List<String> get() = skipped.map { listOf(it.name, it.why).filter { p -> p.isNotBlank() }.joinToString(": ") }

    /** The result as it is said once: the server's sentence, then every session it skipped and why. */
    val said: String get() = (listOf(message) + skippedLines).filter { it.isNotBlank() }.joinToString(" ")
}

/* ---------- Homework practice ---------- */

data class PracticeUpdate(
    val id: Int, val homeworkId: Int, val homeworkTitle: String, val minutes: Int, val difficulty: String, val notes: String, val createdAt: String?,
    val line: String, val staffFeedback: String?, val feedbackAt: String?, val feedbackBy: String?,
)

data class PracticeUpdates(
    val clientId: Int, val clientName: String, val homeworkId: Int?, val homeworkTitle: String?, val updates: List<PracticeUpdate>, val page: PageInfo,
    val note: String, val emptyText: String, val feedbackLabel: String, val feedbackMax: Int,
)

/** A homework draft from a note: it fills the Assign homework form, and nothing is saved until Assign. */
data class HomeworkDraft(val title: String, val instructions: String, val minutes: Int, val dueDays: Int, val dueDate: String?, val message: String, val warning: String?) {
    /** What is said once with the draft: the server's sentence, then its warning when it has one. */
    val said: String get() = listOfNotNull(message.ifBlank { null }, warning).joinToString(" ")
}

/* ---------- A draft invoice from a track ---------- */

data class InvoicePreview(
    val trackId: Int, val trackTitle: String, val clientName: String, val summary: String, val billable: Boolean, val canGenerate: Boolean,
    val button: String, val confirm: String, val noCharge: Boolean,
)

/* ---------- A note's earlier versions ---------- */

data class NoteVersion(val id: Int, val subject: String, val noteType: String, val noteFormat: String, val body: String, val line: String)

data class NoteVersions(val noteId: Int, val subject: String, val createdAt: String?, val heading: String, val versions: List<NoteVersion>)

/* ---------- AI quality ---------- */

data class AiRequest(
    val id: Int, val feature: String, val createdAt: String?, val outcome: String, val cutOff: Boolean, val title: String, val provider: String,
    val model: String, val charsIn: Int, val charsOut: Int, val detail: String, val rating: String?, val comment: String,
)

data class AiQuality(
    val requests: List<AiRequest>, val intro: String, val ratings: List<String>, val ratingLabel: String, val commentLabel: String, val commentMax: Int,
    val button: String, val isAdmin: Boolean, val summary: List<String>, val staffFeedback: List<String>,
)

/** A work entry's drawn signature: held in memory for the screen that shows it, never written to the phone. */
class WorkLogSignature(val id: Int, val signedName: String?, val text: String, val alt: String, val image: ByteArray)

object Casework {
    /** The server version these actions came with. */
    const val SERVER = "4.49"

    /** Every new action that changes something: sent once with a signal, never kept to send later. */
    val POSTS = setOf(
        "close_sessions", "homework_feedback", "ai_homework_draft", "doc_review_ack", "add_referral", "generate_invoice",
        "portal_request_publish", "portal_requests_close", "ai_quality_rate",
    )

    const val CLOSE_MAX = 200
    const val REFERRAL_NAME_MAX = 120
    const val REFERRAL_REASON_MAX = 255
    const val RATIONALE_MAX = 1000
    const val SUBJECT_MAX = 255

    private fun JSONObject.intOrNull(key: String): Int? = if (!has(key) || isNull(key)) null else optInt(key, 0).takeIf { it > 0 }
    private fun JSONObject.text(key: String): String = str(key) ?: ""
    private fun ids(ids: Collection<Int>): JSONArray = JSONArray().also { a -> ids.sorted().forEach { a.put(it) } }

    fun closedSession(s: JSONObject) = ClosedSession(
        s.optInt("id"), s.str("start_at"), s.str("end_at"), s.text("status"), s.optInt("client_id"), s.text("client"),
        s.str("instructor"), s.intOrNull("track_id"), s.str("track_title"), s.str("location"), s.optBoolean("is_remote"), s.str("notes"),
        s.str("group_uid"), s.str("checked_in_at"), s.str("client_time"), s.optBoolean("note_pending"), s.optBoolean("can_write_note"), s.intOrNull("work_log_id"),
    )

    /** Reads a page of closed sessions; [before]: how many rows the screen already shows. */
    fun closedSessions(r: JSONObject, before: Int = 0): ClosedSessions {
        val rows = r.optJSONArray("sessions").objects().map { closedSession(it) }.filter { it.id > 0 }
        return ClosedSessions(
            rows, Paging.info(r, before + rows.size), r.optJSONArray("statuses").strings(),
            r.optJSONArray("offices").objects().filter { it.optInt("id") > 0 }.map { it.optInt("id").toString() to it.text("name") },
            r.optBoolean("filtered"), r.text("empty_text"),
        )
    }

    fun closeChoices(r: JSONObject) = CloseChoices(
        r.optJSONArray("sessions").objects().filter { it.optInt("id") > 0 }.map { CloseChoice(it.optInt("id"), it.str("label") ?: it.text("client")) },
        r.optBoolean("offered"), r.text("title"), r.text("sessions_label"), r.text("to_label"),
        r.optJSONArray("to_choices").objects().map { it.text("value") to (it.str("label") ?: it.text("value")) }.filter { it.first.isNotEmpty() },
        r.text("to_default"), r.text("button"), r.text("confirm"),
    )

    fun closeBody(sessionIds: Collection<Int>, to: String): JSONObject = JSONObject().put("session_ids", ids(sessionIds)).put("to", to)

    /** Reads what `close_sessions` answered: a 200, or the 409 that recorded none (its sentence is `error`). */
    fun closeResult(r: JSONObject) = CloseResult(
        r.optInt("recorded"), r.optJSONArray("recorded_ids").let { a -> if (a == null) emptyList() else List(a.length()) { a.optInt(it) }.filter { it > 0 } },
        r.text("to"), r.optJSONArray("skipped").objects().map { CloseSkipped(it.optInt("id"), it.text("name"), it.text("why")) },
        r.str("message") ?: r.text("error"),
    )

    /** The 409 that recorded nothing still names every session it skipped: read as a result, not only as an error. */
    fun closeRefusal(e: ApiException): CloseResult? = e.reply?.takeIf { e.status == 409 && it.has("skipped") }?.let { closeResult(it) }

    fun practiceUpdate(u: JSONObject) = PracticeUpdate(
        u.optInt("id"), u.optInt("homework_id"), u.text("homework_title"), u.optInt("minutes"), u.text("difficulty"), u.text("notes"), u.str("created_at"),
        u.text("line"), u.str("staff_feedback"), u.str("feedback_at"), u.str("feedback_by"),
    )

    fun practiceUpdates(r: JSONObject, before: Int = 0): PracticeUpdates {
        val rows = r.optJSONArray("updates").objects().map { practiceUpdate(it) }.filter { it.id > 0 }
        return PracticeUpdates(
            r.optInt("client_id"), r.text("client_name"), r.intOrNull("homework_id"), r.str("homework_title"), rows, Paging.info(r, before + rows.size),
            r.text("note"), r.text("empty_text"), r.text("feedback_label"), r.optInt("feedback_max", 2000).takeIf { it > 0 } ?: 2000,
        )
    }

    fun practiceQuery(clientId: Int, homeworkId: Int): Map<String, String> =
        if (homeworkId > 0) mapOf("homework_id" to homeworkId.toString()) else mapOf("client_id" to clientId.toString())

    fun feedbackBody(practiceId: Int, feedback: String): JSONObject = JSONObject().put("practice_id", practiceId).put("feedback", feedback.trim())

    fun homeworkDraftBody(trackId: Int, noteId: Int): JSONObject = JSONObject().put("track_id", trackId).put("note_id", noteId)

    fun homeworkDraft(r: JSONObject) = HomeworkDraft(
        r.text("title"), r.text("instructions"), r.optInt("minutes"), r.optInt("due_days"),
        r.str("due_date")?.takeIf { Regex("\\d{4}-\\d{2}-\\d{2}").matches(it) }, r.text("message"), r.str("warning")?.trim()?.ifEmpty { null },
    )

    fun reviewAckBody(noteId: Int, fingerprint: String, rationale: String): JSONObject =
        JSONObject().put("note_id", noteId).put("fingerprint", fingerprint).put("rationale", rationale.trim())

    /** The note was edited since the review list was read: the list is read again and the server's sentence said. */
    fun reviewStale(e: ApiException): Boolean = e.status == 409 && e.reply?.optBoolean("stale") == true

    fun referralBody(name: String, reason: String): JSONObject =
        JSONObject().put("name", name.trim()).also { b -> reason.trim().takeIf { it.isNotEmpty() }?.let { b.put("reason", it) } }

    fun invoicePreview(r: JSONObject) = InvoicePreview(
        r.optInt("track_id"), r.text("track_title"), r.text("client_name"), r.text("summary"), r.optBoolean("billable"),
        // Offered only with the server's own button and question: never a guess at what would be invoiced.
        r.optBoolean("can_generate") && r.str("button") != null, r.text("button"), r.text("confirm"), r.optBoolean("no_charge"),
    )

    fun requestsCloseBody(requestIds: Collection<Int>, to: String): JSONObject = JSONObject().put("request_ids", ids(requestIds)).put("to", to)

    /** The open requests that can be set to Done or Declined together, by the server's own mark on each row. */
    fun bulkClosable(requests: List<JSONObject>): List<JSONObject> = requests.filter { it.optBoolean("can_bulk_close") && it.optInt("id") > 0 }

    fun noteVersions(r: JSONObject): NoteVersions {
        val versions = r.optJSONArray("versions").objects().map {
            NoteVersion(it.optInt("id"), it.text("subject"), it.text("note_type"), it.str("note_format") ?: "free", it.text("body"), it.text("line"))
        }
        return NoteVersions(r.optInt("note_id"), r.text("subject"), r.str("created_at"), r.str("heading") ?: versionsLabel(versions.size), versions)
    }

    /** What Log hours sends as `session_subject`: the subject typed, only when a session note is written with it. */
    fun sessionSubject(note: String, subject: String): String? =
        subject.trim().take(SUBJECT_MAX).takeIf { it.isNotEmpty() && note.isNotBlank() }

    /** The button under a note that has earlier versions, in the server's words for the heading they open under. */
    fun versionsLabel(n: Int): String = "Earlier versions ($n)"

    fun aiQuality(r: JSONObject) = AiQuality(
        r.optJSONArray("requests").objects().filter { it.optInt("id") > 0 }.map {
            AiRequest(it.optInt("id"), it.text("feature"), it.str("created_at"), it.text("outcome"), it.optBoolean("cut_off"), it.text("title"), it.text("provider"),
                it.text("model"), it.optInt("chars_in"), it.optInt("chars_out"), it.text("detail"), it.str("rating"), it.text("comment"))
        },
        r.text("intro"), r.optJSONArray("ratings").strings(), r.text("rating_label"), r.text("comment_label"), r.optInt("comment_max", 1000).takeIf { it > 0 } ?: 1000,
        r.text("button"), r.optBoolean("is_admin"), r.optJSONArray("summary").strings(), r.optJSONArray("staff_feedback").strings(),
    )

    fun rateBody(usageId: Int, rating: String, comment: String): JSONObject = JSONObject().put("usage_id", usageId).put("rating", rating).put("comment", comment.trim())

    /** Reads a signature answer: null when it holds no picture that can be read (nothing is then shown as one). */
    fun signature(r: JSONObject): WorkLogSignature? {
        val bytes = try { java.util.Base64.getDecoder().decode(r.optString("data")) } catch (e: IllegalArgumentException) { return null }
        if (bytes.isEmpty()) return null
        return WorkLogSignature(r.optInt("id"), r.str("signed_name"), r.text("text"), r.text("alt"), bytes)
    }

    /**
     * Who was at a Pre-ETS session, in the website's words: "Present: A, B." (or "Present: nobody."), then
     * "Absent: C." only when someone was. Nothing for a row of a server that does not name them.
     */
    fun attendanceLines(s: JSONObject): List<String> {
        if (!s.has("present_names") && !s.has("absent_names")) return emptyList()
        return listOfNotNull(CaseworkWords.presentLine(s.optJSONArray("present_names").strings()), CaseworkWords.absentLine(s.optJSONArray("absent_names").strings()))
    }

    /** The server's sentence for each field it refused (`errors`), to tie to that field. */
    fun fieldErrors(e: ApiException): Map<String, String> {
        val o = e.reply?.optJSONObject("errors") ?: return emptyMap()
        return o.keys().asSequence().filter { !o.isNull(it) }.associateWith { o.optString(it) }.filterValues { it.isNotBlank() }
    }

    /** A reply's `warning` (an AI draft that still uses he or she after one more try): one sentence, shown and said with the draft. */
    fun warning(r: JSONObject?): String? = r?.str("warning")?.trim()?.ifEmpty { null }

    /** A draft's own words with the reply's warning after them. */
    fun withWarning(said: String?, r: JSONObject?): String? = listOfNotNull(said?.ifBlank { null }, warning(r)).joinToString(" ").ifEmpty { null }

    /** 4.49.1: how the server's warning about a draft's wording begins (ai_gendered_warning). */
    const val WARNING_START = "The draft still uses "

    /**
     * 4.49.1: the warning of "Format with AI". Its reply has no `warning` of its own: the server puts
     * the warning at the end of its one sentence (`message`), so it is taken from there (from
     * [WARNING_START] to the end) to be shown with the sections. A server that sends `warning` is believed first.
     */
    fun formatWarning(message: String?, r: JSONObject?): String? {
        warning(r)?.let { return it }
        val at = message?.indexOf(WARNING_START) ?: -1
        return if (at < 0) null else message!!.substring(at).trim().ifEmpty { null }
    }

    /**
     * 4.49.1: what is said for a result whose sentence may already end with the warning: the warning
     * is added only when the sentence does not hold it, so it is heard once.
     */
    fun said(sentence: String, r: JSONObject?): String {
        val w = warning(r) ?: return sentence
        return if (sentence.contains(w)) sentence else "$sentence $w"
    }
}

/**
 * 4.49.0: the casework screens' own words, the same on the iPhone, the Mac and the phone. Where the
 * server sends a label, a message, an empty text or a question, that is shown; a word here is then
 * only what stands in for a missing value.
 */
object CaseworkWords {
    /* The "Show more" pattern. */
    fun showMore(noun: String): String = "Show more $noun"
    fun added(n: Int): String = if (n <= 0) "No more to show." else "$n more shown."
    /** A list's heading with how many are listed: "Hours logged (200 of 412)" while more remain, "Hours logged (412)" when all are. */
    fun counted(heading: String, shown: Int, total: Int): String = if (total > shown) "$heading ($shown of $total)" else "$heading ($total)"

    /* 1. Closed sessions. */
    const val CLOSED = "Closed sessions"
    const val FILTERS = "Filters"
    const val ALL_CLIENTS = "All clients"
    const val ALL_OFFICES = "All offices"
    const val ALL_STATUSES = "All statuses"
    const val MINE = "Sessions I taught"
    const val APPLY = "Apply filters"
    const val CLEAR = "Clear filters"
    const val NO_CLOSED = "No closed sessions yet."
    fun closedCount(n: Int): String = if (n == 1) "1 closed session." else "$n closed sessions."
    const val WRITE_NOW = "Write it now"
    fun writeNow(client: String, start: String): String = "$WRITE_NOW: the case note for $client, $start"
    const val OPEN_TRACK = "Open the track"
    fun openTrack(client: String, track: String): String = "$OPEN_TRACK for $client: $track"
    fun openClient(client: String): String = "Open the client record for $client"

    /**
     * A closed session's row, one stop: "CLIENT, STATUS, START to END", then the parts there are.
     * [whenText], [checkedIn]: the session's times as this phone shows them.
     */
    fun closedRow(s: ClosedSession, whenText: String, checkedIn: String?): List<String> = listOfNotNull(
        listOf(s.client, s.status, whenText).filter { it.isNotBlank() }.joinToString(", "),
        listOfNotNull(
            s.clientTime?.let { "client's time $it" }, s.instructor?.let { "with $it" }, s.trackTitle,
            s.location ?: if (s.remote) "Remote" else null, checkedIn?.let { "checked in at $it" },
            if (s.notePending) "Note not written yet" else null,
        ).joinToString(", ").ifEmpty { null },
        s.notes?.let { "Session notes: $it" },
    )

    /* 16. Several ended sessions at once (the server's words; these stand in for a missing one). */
    const val CLOSE_TITLE = "Record several as no-show or cancelled"
    const val CLOSE_SESSIONS = "Sessions"
    const val CLOSE_TO = "Record them as"
    const val CLOSE_BUTTON = "Record the chosen sessions"
    const val CLOSE_CONFIRM = "Record the chosen sessions? Each client's counselor is emailed about a no-show."
    const val CLOSE_NONE = "Nothing was recorded: choose at least one session."

    /* 2. Homework practice. */
    const val PRACTICE_ALL = "Practice updates and feedback"
    const val PRACTICE = "Practice updates"
    fun practiceFor(title: String): String = if (title.isBlank()) PRACTICE else "$PRACTICE: $title"
    const val PRACTICE_EMPTY = "No practice updates for this client yet."
    const val FEEDBACK_LABEL = "Feedback for the client"
    const val NO_FEEDBACK = "No feedback yet"
    const val SAVE_FEEDBACK = "Save feedback"
    const val UPDATE_FEEDBACK = "Update feedback"
    const val FEEDBACK_NEEDED = "Write the feedback first."
    fun feedbackButton(u: PracticeUpdate, reported: String): String =
        (if (u.staffFeedback == null) "Give feedback on " else "Update feedback on ") + "${u.homeworkTitle}, reported $reported"
    /** A practice update's row, one stop. [reported], [feedbackAt]: its times as this phone shows them. */
    fun practiceRow(u: PracticeUpdate, reported: String, feedbackAt: String?): List<String> = listOfNotNull(
        listOf(u.homeworkTitle, u.line).filter { it.isNotBlank() }.joinToString(", "), "reported $reported", u.notes.ifBlank { null },
        if (u.staffFeedback == null) NO_FEEDBACK else "Feedback: ${u.staffFeedback}" +
            (listOfNotNull(u.feedbackBy, feedbackAt).joinToString(", ").ifEmpty { null }?.let { " by $it" } ?: ""),
    )

    /* 3. A homework draft from a note. */
    fun draftHomework(subject: String): String = "Draft homework from this note: $subject"
    const val DRAFTING_HOMEWORK = "Drafting homework from the note…"
    const val AI_DRAFT = "AI draft"

    /* 4. The documentation review. */
    fun recordWhy(client: String, subject: String): String = "Record why this note is acceptable: $client, $subject"
    const val REVIEW_TITLE = "Record review"
    const val REVIEW_BOX = "Why is this flag acceptable?"
    const val REVIEW_NEEDED = "Explain why the note is acceptable (up to 1000 characters)."

    /* 5. A new referral. */
    const val ADD_REFERRAL = "Add a referral"
    const val ADD_REFERRAL_BUTTON = "Add referral"
    const val REFERRAL_NAME = "Name"
    const val REFERRAL_REASON = "Reason"
    const val REFERRAL_NAME_NEEDED = "Who is the referral for?"

    /* 6. A draft invoice from a track. */
    const val INVOICE = "Invoice"
    const val GENERATE_INVOICE = "Generate invoice"
    const val INVOICE_READING = "Reading what can be invoiced…"
    const val INVOICE_RETRY = "Try again: read what can be invoiced"

    /* 7. Client requests. */
    fun publishCopy(client: String, type: String): String = "Publish a copy to the portal for $client, $type request"
    const val CLOSE_SEVERAL = "Close several requests at once"
    const val OPEN_REQUESTS = "Open requests"
    const val SET_THEM_TO = "Set them to"
    val CLOSE_TO_CHOICES = listOf("Done" to "Done", "Declined" to "Declined")
    const val CLOSE_REQUESTS_BUTTON = "Close the chosen requests"
    const val CLOSE_REQUESTS_NONE = "Tick at least one open request."

    /* 8 to 10. Nouns of the lists read a page at a time, and the headings that gain a count. */
    const val NOUN_CLOSED = "closed sessions"
    const val NOUN_PRACTICE = "practice updates"
    const val NOUN_NOTES = "notes"
    const val NOUN_HOURS = "hours"
    const val NOUN_HISTORY = "history"
    const val NOUN_SERVICE = "service history"
    const val NOUN_SESSIONS = "sessions"
    const val NOUN_REFERRALS = "referrals"
    const val NOUN_INCIDENTS = "incidents"
    const val NOUN_DEVICE_REQUESTS = "device requests"
    const val TRACK_NOTES = "Case notes for this track"
    const val HOURS_LOGGED = "Hours logged"
    const val PROGRESS_HISTORY = "Progress history"
    const val SERVICE_HISTORY = "Service history"

    /* 9. A note's earlier versions. */
    fun versionsButton(n: Int, subject: String): String = "${Casework.versionsLabel(n)}: $subject"
    const val NO_VERSIONS = "No earlier versions."

    /* 11. Who was at a Pre-ETS session (the website's words). */
    fun presentLine(names: List<String>): String = if (names.isEmpty()) "Present: nobody." else "Present: ${names.joinToString(", ")}."
    fun absentLine(names: List<String>): String? = if (names.isEmpty()) null else "Absent: ${names.joinToString(", ")}."

    /* 12. Log hours. */
    const val SESSION_SUBJECT = "Session note subject"

    /* 13. AI quality. */
    const val AI_QUALITY = "AI quality"
    const val AI_QUALITY_HINT = "Rate AI results"
    const val LAST_30 = "Last 30 days"
    const val STAFF_FEEDBACK = "Staff feedback"
    const val NO_STAFF_FEEDBACK = "No staff feedback yet."
    fun aiRequests(n: Int): String = "AI requests ($n)"
    const val NO_AI_REQUESTS = "No AI requests yet."
    const val NOT_RATED = "Not rated yet"
    fun rateButton(r: AiRequest): String = if (r.rating == null) "Rate AI request #${r.id}" else "Change the rating of AI request #${r.id}"
    fun aiRequestTitle(id: Int): String = "AI request #$id"
    const val CHOOSE_RATING = "Choose a rating"
    const val RATING_LABEL = "Rating"
    const val COMMENT_LABEL = "Feedback (no client information)"
    const val RATING_NEEDED = "Rating: choose Helpful, Incorrect, Missing information or Accessibility issue."
    /** An AI request's row, one stop: its title, its detail, then how it was rated. */
    fun aiRow(r: AiRequest): List<String> = listOfNotNull(
        r.title.ifBlank { null }, r.detail.ifBlank { null },
        if (r.rating == null) NOT_RATED else "Rated ${r.rating}" + (r.comment.trim().ifEmpty { null }?.let { ". Feedback: $it" } ?: ""),
    )

    /* 14. A work entry's signature. */
    fun viewSignature(entry: String): String = "View signature: $entry"
    const val SIGNATURE = "Signature"
    const val DONE = "Done"
    const val SIGNATURE_UNREADABLE = "The signature could not be shown. Try again."
}
