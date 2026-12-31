package org.casemanagement.app.ui

import androidx.compose.foundation.ExperimentalFoundationApi
import androidx.compose.foundation.Image
import androidx.compose.foundation.focusable
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.relocation.BringIntoViewRequester
import androidx.compose.foundation.relocation.bringIntoViewRequester
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateListOf
import androidx.compose.runtime.mutableStateMapOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.graphics.asImageBitmap
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.navigation.NavHostController
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import org.casemanagement.app.AiQuality
import org.casemanagement.app.AiRequest
import org.casemanagement.app.Api
import org.casemanagement.app.ApiException
import org.casemanagement.app.Casework
import org.casemanagement.app.CaseworkWords
import org.casemanagement.app.CloseChoices
import org.casemanagement.app.ClosedFilters
import org.casemanagement.app.ClosedSession
import org.casemanagement.app.ClosedSessions
import org.casemanagement.app.InvoicePreview
import org.casemanagement.app.PageInfo
import org.casemanagement.app.Paging
import org.casemanagement.app.PracticeUpdate
import org.casemanagement.app.PracticeUpdates
import org.casemanagement.app.dialogKey
import org.casemanagement.app.idsFromText
import org.casemanagement.app.idsToText
import org.casemanagement.app.parseClients
import org.casemanagement.app.parseNoteToWrite
import org.casemanagement.app.objects
import org.casemanagement.app.str
import org.json.JSONObject

/*
 * 4.49.0: the daily casework the website had and the apps did not, as the app's own screens on the
 * server's new actions (Casework449.kt holds what is asked, sent and read, and the words). Each
 * is offered on a 4.49 server only, with the permission its action needs. Nothing here is kept to
 * send later: a change is sent once, and with no answer what was typed stays on the screen.
 */

/** Whether the server has the 4.49 casework actions (an unknown version counts as new enough: the server answers either way). */
fun caseworkOffered(api: Api): Boolean = serverAtLeast(api.serverVersion, Casework.SERVER)

/* ---------- A list read a page at a time: "Show more" ---------- */

/**
 * The rows of a list that is read a page at a time: the first page, and what "Show more" added.
 * A row already listed is never listed twice. [more] is false on a server older than 4.49 (the
 * screen then keeps the sentence it had about older rows).
 */
class MoreRows<T>(first: List<T>, info: PageInfo, private val id: (T) -> Int) {
    val rows = mutableStateListOf<T>().apply { addAll(first) }
    var total by mutableIntStateOf(maxOf(info.total, first.size))
        private set
    var more by mutableStateOf(info.more)
        private set
    var busy by mutableStateOf(false)
    var error by mutableStateOf<String?>(null)
    var fails by mutableIntStateOf(0)
    /** The place of the first row the last page added: it takes focus. -1 when it added none. */
    var firstNew by mutableIntStateOf(-1)
        private set
    /** Said once after a page: "30 more shown." or "No more to show." */
    var said by mutableStateOf<String?>(null)
        private set
    var adds by mutableIntStateOf(0)
        private set

    fun add(page: List<T>, info: PageInfo) {
        val fresh = Paging.fresh(rows, page, id)
        firstNew = if (fresh.isEmpty()) -1 else rows.size
        rows.addAll(fresh)
        total = maxOf(info.total, rows.size)
        // A page that brought nothing new ends it: the button never asks for the same rows again.
        more = info.more && fresh.isNotEmpty()
        said = CaseworkWords.added(fresh.size)
        adds++
    }

    /** A row changed on the server (feedback saved on it): shown in its place. */
    fun replace(row: T) {
        val at = rows.indexOfFirst { id(it) == id(row) }
        if (at >= 0) rows[at] = row
    }
}

/** The paging of a first page, for [MoreRows]: no "Show more" on a server that does not page the list. */
fun pagedOn(api: Api, info: PageInfo): PageInfo = if (caseworkOffered(api)) info else info.copy(more = false)

/**
 * The modifier of row [i] of a list with "Show more": the first row of the page just added takes
 * focus (so it is read next) and is scrolled into view. A row that is a button ([clickable]) is a
 * focus stop already; any other row becomes one only while it is the first new row.
 */
@OptIn(ExperimentalFoundationApi::class)
class NewRow(private val at: Int, private val focus: FocusRequester, private val bring: BringIntoViewRequester) {
    @Composable
    operator fun invoke(i: Int, clickable: Boolean = false): Modifier = when {
        i != at -> Modifier
        clickable -> Modifier.bringIntoViewRequester(bring).focusRequester(focus)
        else -> Modifier.bringIntoViewRequester(bring).focusRequester(focus).focusRing().focusable()
    }
}

@OptIn(ExperimentalFoundationApi::class)
@Composable
fun <T> newRowModifier(m: MoreRows<T>): NewRow {
    val focus = remember(m) { FocusRequester() }
    val bring = remember(m) { BringIntoViewRequester() }
    LaunchedEffect(m, m.adds) {
        if (m.adds == 0 || m.firstNew < 0) return@LaunchedEffect
        delay(300)
        try { bring.bringIntoView(); focus.requestFocus(); ScreenFocus.claim() } catch (e: IllegalStateException) { /* not placed yet */ }
    }
    return NewRow(m.firstNew, focus, bring)
}

/**
 * "Show more NOUN" at the end of its list, only while the server says there is more. What came is
 * said once ("30 more shown."); a failure is shown under the button and the rows listed stay.
 * [fetch] reads the page after the [shown] rows already listed.
 */
@Composable
fun <T> ShowMore(m: MoreRows<T>, noun: String, fetch: suspend (shown: Int) -> Pair<List<T>, PageInfo>) {
    val scope = rememberCoroutineScope()
    Announce(m.said, key = m.adds)
    if (m.more) SecondaryButton(if (m.busy) BUSY_WAIT else CaseworkWords.showMore(noun)) {
        if (m.busy) return@SecondaryButton
        m.busy = true; m.error = null
        scope.launch {
            try { val (page, info) = fetch(m.rows.size); m.add(page, info) }
            catch (e: ApiException) { m.error = e.message; m.fails++ }
            finally { m.busy = false }
        }
    }
    ErrorText(m.error, focusKey = m.fails)
}

/** What a button that is waiting for the server reads. */
const val BUSY_WAIT = "Please wait…"

/* ---------- 1. Closed sessions ---------- */

/**
 * A closed session's times as this phone shows them, the day and the month in full as everywhere in
 * the app: its start ("Monday, December 28, 2026, 10:00 AM"), and its start to its end
 * ("Monday, December 28, 2026, 10:00 AM to 11:00 AM"). The year is said: the list goes back years.
 */
fun closedWhen(startAt: String?, endAt: String?, phoneZone: java.util.TimeZone = java.util.TimeZone.getDefault(), siteZone: String = serverZoneId): Pair<String, String> {
    fun format(pattern: String) = java.text.SimpleDateFormat(pattern, java.util.Locale.US).apply { timeZone = phoneZone }
    val start = parseServer(startAt, phoneZone, siteZone) ?: return (startAt ?: "") to (startAt ?: "")
    val startText = format(CLOSED_WHEN_FORMAT).format(start)
    val end = parseServer(endAt, phoneZone, siteZone) ?: return startText to startText
    val sameDay = format("yyyy-MM-dd").let { it.format(start) == it.format(end) }
    return startText to (startText + " to " + format(if (sameDay) "h:mm a" else CLOSED_WHEN_FORMAT).format(end))
}

const val CLOSED_WHEN_FORMAT = "EEEE, MMMM d, yyyy, h:mm a"

/**
 * "Closed sessions", from the Schedule screen: the sessions that were completed, missed or
 * cancelled, newest first, with the website list's filters and "Show more closed sessions".
 */
@Composable
fun ClosedSessionsScreen(api: Api, nav: NavHostController) {
    val scope = rememberCoroutineScope()
    var client by rememberSaveable { mutableStateOf("") }
    var office by rememberSaveable { mutableStateOf("") }
    var status by rememberSaveable { mutableStateOf("") }
    var from by rememberSaveable { mutableStateOf("") }
    var to by rememberSaveable { mutableStateOf("") }
    var mine by rememberSaveable { mutableStateOf(false) }
    // The filters the list on screen was read with.
    var applied by rememberSaveable(stateSaver = StringMapSaver) { mutableStateOf(emptyMap<String, String>()) }
    var data by remember { mutableStateOf<ClosedSessions?>(null) }
    var loading by remember { mutableStateOf(false) }
    var loadError by remember { mutableStateOf<String?>(null) }
    var error by remember { mutableStateOf<String?>(null) }
    var presses by remember { mutableIntStateOf(0) }
    var fieldErrors by remember { mutableStateOf(emptyMap<String, String>()) }
    var said by remember { mutableStateOf<String?>(null) }
    var saidKey by remember { mutableIntStateOf(0) }
    val clients = rememberLoaded(api.userId) { try { parseClients(api.call("client_choices")) } catch (e: ApiException) { if (e.status == 401) throw e; emptyList() } }

    fun load(q: Map<String, String>, say: Boolean) {
        if (loading) return
        loading = true; error = null; fieldErrors = emptyMap(); loadError = null
        scope.launch {
            try {
                val r = Casework.closedSessions(api.call("closed_sessions", q))
                data = r; applied = q
                // After Apply or Clear, said once: how many there are, or the server's sentence for none.
                if (say) { said = if (r.sessions.isEmpty()) r.emptyText.ifEmpty { CaseworkWords.NO_CLOSED } else CaseworkWords.closedCount(r.page.total); saidKey++ }
            } catch (e: ApiException) {
                // A refused filter: the server's sentence, tied to its field; the list on screen stays.
                if (data == null) loadError = e.message else { error = e.message; fieldErrors = Casework.fieldErrors(e); presses++ }
            } finally { loading = false }
        }
    }
    LaunchedEffect(Unit) { if (data == null) load(applied, false) }

    val d = data
    Page {
        Heading(CaseworkWords.FILTERS)
        Choice("Client", client, listOf("" to CaseworkWords.ALL_CLIENTS) + (clients.data ?: emptyList()).map { it.id.toString() to it.name }, error = fieldErrors["client_id"]) { client = it }
        if (d != null && d.offices.isNotEmpty()) Choice("Office", office, listOf("" to CaseworkWords.ALL_OFFICES) + d.offices, error = fieldErrors["office_id"]) { office = it }
        Choice("Status", status, listOf("" to CaseworkWords.ALL_STATUSES) + (d?.statuses ?: emptyList()).map { it to it }, error = fieldErrors["status"]) { status = it }
        DateField("From", from, { from = it }, error = fieldErrors["from"])
        DateField("To", to, { to = it }, error = fieldErrors["to"])
        Tick(CaseworkWords.MINE, mine) { mine = it }
        // A date box holding text it could not read stops Apply, named here; every other refusal is the server's.
        val dates = LocalTypedEntries.current
        PrimaryButton(CaseworkWords.APPLY, busy = loading && d != null) {
            val unread = dates.summary()
            if (unread != null) { error = unread; fieldErrors = emptyMap(); presses++; dates.showAll(); return@PrimaryButton }
            load(ClosedFilters(client, office, status, from, to, mine).query(), say = true)
        }
        if (d?.filtered == true) SecondaryButton(CaseworkWords.CLEAR) {
            client = ""; office = ""; status = ""; from = ""; to = ""; mine = false
            load(emptyMap(), say = true)
        }
        ErrorText(error, focusKey = presses)
        Announce(said, key = saidKey)
        when {
            d != null -> ClosedList(api, nav, d, applied)
            loadError != null -> {
                ErrorText(loadError, takeFocus = false)
                SecondaryButton("Try again") { load(applied, false) }
            }
            else -> Loading(CaseworkWords.NOUN_CLOSED)
        }
    }
}

@Composable
private fun ClosedList(api: Api, nav: NavHostController, d: ClosedSessions, query: Map<String, String>) {
    val more = remember(d) { MoreRows(d.sessions, pagedOn(api, d.page)) { it.id } }
    val rowAt = newRowModifier(more)
    Heading(CaseworkWords.counted(CaseworkWords.CLOSED, more.rows.size, more.total))
    if (more.rows.isEmpty()) Text(d.emptyText.ifEmpty { CaseworkWords.NO_CLOSED })
    more.rows.forEachIndexed { i, s ->
        val (start, range) = closedWhen(s.startAt, s.endAt)
        // One stop for the session; then what can be opened from it, each button naming the session.
        ListRow(CaseworkWords.closedRow(s, range, s.checkedInAt?.let { timeText(it) }), modifier = rowAt(i))
        ClosedSessionButtons(api, nav, s, start)
    }
    ShowMore(more, CaseworkWords.NOUN_CLOSED) { shown ->
        Casework.closedSessions(api.call("closed_sessions", Paging.next(query, shown)), shown).let { it.sessions to it.page }
    }
}

@Composable
private fun ClosedSessionButtons(api: Api, nav: NavHostController, s: ClosedSession, start: String) {
    val clientsOk = api.can("clients")
    // The case note for the session, in the app's own note editor, as "Notes not written yet" opens it.
    if (s.canWriteNote && clientsOk) SecondaryButton(CaseworkWords.writeNow(s.client, start)) {
        parseNoteToWrite(JSONObject().put("session_id", s.id).put("client_id", s.clientId).put("client_name", s.client).put("track_id", s.trackId ?: 0).put("start_at", s.startAt ?: ""))
            ?.let { nav.navigate(it.route) }
    }
    // The track's screen, where the session's hours entry is listed.
    val track = s.trackId
    if (s.workLogId != null && track != null && clientsOk) SecondaryButton(CaseworkWords.openTrack(s.client, s.trackTitle ?: "")) { nav.navigate("track/${s.clientId}/$track") }
    if (clientsOk && s.clientId > 0) SecondaryButton(CaseworkWords.openClient(s.client)) { nav.navigate("client/${s.clientId}") }
}

/* ---------- 16. Several ended sessions recorded at once ---------- */

/**
 * "Record several as no-show or cancelled", from the Schedule screen (offered only when the server
 * says so): the ended sessions as ticks, what to record them as, and the server's question before
 * anything is sent. [onDone]: the server's sentence, then each session it skipped and why.
 */
@Composable
fun CloseSeveralDialog(api: Api, first: CloseChoices, onDone: (String) -> Unit, onCancel: () -> Unit) {
    var choices by remember { mutableStateOf(first) }
    var chosenText by rememberSaveable { mutableStateOf("") }
    val chosen = idsFromText(chosenText).filter { id -> choices.sessions.any { it.id == id } }.toSet()
    var to by rememberSaveable { mutableStateOf(first.toDefault.ifEmpty { first.toChoices.firstOrNull()?.first ?: "No Show" }) }
    var busy by remember { mutableStateOf(false) }
    var error by remember { mutableStateOf<String?>(null) }
    var groupError by remember { mutableStateOf<String?>(null) }
    var toError by remember { mutableStateOf<String?>(null) }
    var presses by remember { mutableIntStateOf(0) }
    var asking by remember { mutableStateOf(false) }
    val scope = rememberCoroutineScope()
    val button = choices.button.ifEmpty { CaseworkWords.CLOSE_BUTTON }
    FormDialog(choices.title.ifEmpty { CaseworkWords.CLOSE_TITLE }, button, busy, onSave = {
        if (busy) return@FormDialog
        presses++
        toError = null
        groupError = if (chosen.isEmpty()) CaseworkWords.CLOSE_NONE else null
        error = groupError
        if (error == null) asking = true
    }, onCancel = onCancel) {
        Heading(choices.sessionsLabel.ifEmpty { CaseworkWords.CLOSE_SESSIONS })
        choices.sessions.forEach { c ->
            Tick(c.label, c.id in chosen, error = groupError, showError = false) { on -> chosenText = idsToText(if (on) chosen + c.id else chosen - c.id) }
        }
        Choice(choices.toLabel.ifEmpty { CaseworkWords.CLOSE_TO }, to, choices.toChoices, error = toError) { to = it }
        ErrorText(error, focusKey = presses)
    }
    if (asking) Confirm(choices.confirm.ifEmpty { CaseworkWords.CLOSE_CONFIRM }, "", button, {
        if (busy) return@Confirm
        scope.launchSave({ busy = it }, { error = it; presses++ }) {
            try {
                onDone(Casework.closeResult(api.call("close_sessions", body = Casework.closeBody(chosen, to))).said)
            } catch (e: ApiException) {
                val none = Casework.closeRefusal(e)
                if (none == null) {
                    val refused = Casework.fieldErrors(e)
                    toError = refused["to"]; groupError = refused["session_ids"]
                    throw e
                }
                // Nothing was recorded: the server's sentence and each session it skipped; the choices are read again.
                try { choices = Casework.closeChoices(api.call("close_sessions_choices")) } catch (x: ApiException) { if (x.status == 401) throw x }
                chosenText = ""
                throw ApiException(none.said, e.status, reply = e.reply)
            }
        }
    }, { asking = false })
}

/* ---------- 2. Homework practice updates and staff feedback ---------- */

/** "Practice updates": what the client reported on their homework ([homeworkId] 0: all of the client's), with staff feedback on each. */
@Composable
fun PracticeScreen(api: Api, clientId: Int, homeworkId: Int) {
    val query = Casework.practiceQuery(clientId, homeworkId)
    val state = rememberLoaded(clientId, homeworkId) { Casework.practiceUpdates(api.call("homework_practice", query)) }
    var notice by remember { mutableStateOf<String?>(null) }
    var feedbackFor by rememberSaveable { mutableIntStateOf(0) }
    Show(state, CaseworkWords.NOUN_PRACTICE) { p ->
        if (homeworkId > 0) ScreenTitle(CaseworkWords.practiceFor(p.homeworkTitle.orEmpty()))
        val more = remember(p) { MoreRows(p.updates, pagedOn(api, p.page)) { it.id } }
        val rowAt = newRowModifier(more)
        Page {
            if (p.note.isNotBlank()) Text(p.note)
            NoticeText(notice)
            Heading(CaseworkWords.counted(CaseworkWords.PRACTICE, more.rows.size, more.total))
            if (more.rows.isEmpty()) Text(p.emptyText.ifEmpty { CaseworkWords.PRACTICE_EMPTY })
            more.rows.forEachIndexed { i, u ->
                val reported = whenText(u.createdAt)
                ListRow(CaseworkWords.practiceRow(u, reported, u.feedbackAt?.let { whenText(it) }), modifier = rowAt(i))
                SecondaryButton(CaseworkWords.feedbackButton(u, reported)) { notice = null; feedbackFor = u.id }
            }
            ShowMore(more, CaseworkWords.NOUN_PRACTICE) { shown ->
                Casework.practiceUpdates(api.call("homework_practice", Paging.next(query, shown)), shown).let { it.updates to it.page }
            }
        }
        more.rows.firstOrNull { feedbackFor != 0 && it.id == feedbackFor }?.let { u ->
            key(dialogKey("practice-feedback", u.id)) {
                FeedbackDialog(api, p, u, onDone = { message, update -> feedbackFor = 0; notice = message; update?.let { more.replace(it) } }, onCancel = { feedbackFor = 0 })
            }
        }
    }
}

@Composable
private fun FeedbackDialog(api: Api, p: PracticeUpdates, u: PracticeUpdate, onDone: (String, PracticeUpdate?) -> Unit, onCancel: () -> Unit) {
    var text by rememberSaveable { mutableStateOf(u.staffFeedback ?: "") }
    var busy by remember { mutableStateOf(false) }
    var error by remember { mutableStateOf<String?>(null) }
    var boxError by remember { mutableStateOf<String?>(null) }
    var presses by remember { mutableIntStateOf(0) }
    val scope = rememberCoroutineScope()
    val label = p.feedbackLabel.ifEmpty { CaseworkWords.FEEDBACK_LABEL }
    FormDialog(label, if (u.staffFeedback == null) CaseworkWords.SAVE_FEEDBACK else CaseworkWords.UPDATE_FEEDBACK, busy, onSave = {
        if (busy) return@FormDialog
        presses++
        boxError = if (text.isBlank()) CaseworkWords.FEEDBACK_NEEDED else null
        error = boxError
        if (error != null) return@FormDialog
        scope.launchSave({ busy = it }, { error = it; presses++ }) {
            try {
                val r = api.call("homework_feedback", body = Casework.feedbackBody(u.id, text))
                onDone(r.str("message") ?: "Feedback saved. The client sees it in their portal.", r.optJSONObject("update")?.let { Casework.practiceUpdate(it) }?.takeIf { it.id == u.id })
            } catch (e: ApiException) { boxError = Casework.fieldErrors(e)["feedback"]; throw e }
        }
    }, onCancel = onCancel) {
        Text(listOf(u.homeworkTitle, u.line, "reported " + whenText(u.createdAt)).filter { it.isNotBlank() }.joinToString(", "))
        // The box takes no more than the server does.
        Field(label, text, { text = it.take(p.feedbackMax) }, singleLine = false, minLines = 3, required = true, error = boxError)
        ErrorText(error, focusKey = presses)
    }
}

/* ---------- 6. A draft invoice from a track ---------- */

/**
 * The track screen's "Invoice" group: the server's sentence on what is unbilled, and (only when the
 * server says this person may) its button to create a draft invoice, asked about first in its words.
 * [onMessage], [onError]: the track screen's confirmation line and its error summary.
 */
@Composable
fun TrackInvoiceSection(api: Api, nav: NavHostController, trackId: Int, reload: Any?, onMessage: (String) -> Unit, onError: (String) -> Unit) {
    val state = rememberLoaded(trackId, reload) { Casework.invoicePreview(api.call("invoice_preview", mapOf("track_id" to trackId.toString()))) }
    var asking by remember { mutableStateOf(false) }
    var busy by remember { mutableStateOf(false) }
    // One key for this invoice: a retry after no answer creates it once.
    var idem by rememberSaveable { mutableStateOf("") }
    val scope = rememberCoroutineScope()
    Heading(CaseworkWords.INVOICE)
    val p: InvoicePreview? = state.data
    when {
        p != null -> {
            if (p.summary.isNotBlank()) Text(p.summary)
            if (p.canGenerate) SecondaryButton(if (busy) BUSY_WAIT else p.button) { if (!busy) asking = true }
        }
        state.error != null -> {
            Text(state.error.orEmpty())
            SecondaryButton(CaseworkWords.INVOICE_RETRY) { state.reload() }
        }
        else -> Text(CaseworkWords.INVOICE_READING)
    }
    if (asking && p != null) Confirm(p.confirm.ifEmpty { p.button }, "", CaseworkWords.GENERATE_INVOICE, {
        if (busy) return@Confirm
        busy = true
        scope.launch {
            try {
                val r = api.callOnce("generate_invoice", JSONObject().put("track_id", trackId), idem, { idem = it }, "the invoice")
                idem = ""
                onMessage(r.str("message") ?: "Draft invoice created.")
                state.reload()
                // The new invoice opens in the app's own invoice screen.
                r.optInt("id").takeIf { it > 0 && api.can("billing") }?.let { nav.navigate("invoiceDocument/$it") }
            } catch (e: ApiException) { onError(e.message ?: "The invoice was not created.") } finally { busy = false }
        }
    }, { asking = false })
}

/* ---------- 9. A note's earlier versions ---------- */

@Composable
fun NoteVersionsScreen(api: Api, noteId: Int) {
    val state = rememberLoaded(noteId) { Casework.noteVersions(api.call("note_versions", mapOf("note_id" to noteId.toString()))) }
    Show(state, "earlier versions") { v ->
        ScreenTitle(v.heading)
        Page {
            // The note as it is now.
            Text(listOfNotNull(v.subject.ifBlank { null }, v.createdAt?.let { "written " + whenText(it) }).joinToString(", "))
            if (v.versions.isEmpty()) Text(CaseworkWords.NO_VERSIONS)
            v.versions.forEach { x ->
                Heading(x.subject.ifBlank { v.subject })
                ListRow(listOf(x.line, x.body).filter { it.isNotBlank() })
            }
        }
    }
}

/* ---------- 13. AI quality ---------- */

/** "AI quality": the person's AI requests (everyone's for an administrator), each with its rating and a way to give one. */
@Composable
fun AiQualityScreen(api: Api) {
    val state = rememberLoaded(api.userId) { Casework.aiQuality(api.call("ai_quality")) }
    var notice by remember { mutableStateOf<String?>(null) }
    var ratingFor by rememberSaveable { mutableIntStateOf(0) }
    // A rating saved in this visit shows on its row at once (the list is not read again, so focus stays where it was).
    val rated = remember { mutableStateMapOf<Int, Pair<String, String>>() }
    Show(state, "AI requests") { q ->
        val requests = q.requests.map { r -> rated[r.id]?.let { r.copy(rating = it.first, comment = it.second) } ?: r }
        Page {
            if (q.intro.isNotBlank()) Text(q.intro)
            NoticeText(notice)
            if (q.isAdmin) {
                Heading(CaseworkWords.LAST_30)
                q.summary.forEach { ListRow(listOf(it)) }
                Heading(CaseworkWords.STAFF_FEEDBACK)
                if (q.staffFeedback.isEmpty()) Text(CaseworkWords.NO_STAFF_FEEDBACK)
                q.staffFeedback.forEach { ListRow(listOf(it)) }
            }
            Heading(CaseworkWords.aiRequests(requests.size))
            if (requests.isEmpty()) Text(CaseworkWords.NO_AI_REQUESTS)
            requests.forEach { r ->
                ListRow(CaseworkWords.aiRow(r))
                SecondaryButton(CaseworkWords.rateButton(r)) { notice = null; ratingFor = r.id }
            }
        }
        requests.firstOrNull { ratingFor != 0 && it.id == ratingFor }?.let { r ->
            key(dialogKey("ai-rating", r.id)) {
                RatingDialog(api, q, r, onDone = { message, rating, comment -> ratingFor = 0; rated[r.id] = rating to comment; notice = message }, onCancel = { ratingFor = 0 })
            }
        }
    }
}

@Composable
private fun RatingDialog(api: Api, q: AiQuality, r: AiRequest, onDone: (String, String, String) -> Unit, onCancel: () -> Unit) {
    var rating by rememberSaveable { mutableStateOf(r.rating?.takeIf { it in q.ratings } ?: "") }
    var comment by rememberSaveable { mutableStateOf(r.comment) }
    var busy by remember { mutableStateOf(false) }
    var error by remember { mutableStateOf<String?>(null) }
    var ratingError by remember { mutableStateOf<String?>(null) }
    var commentError by remember { mutableStateOf<String?>(null) }
    var presses by remember { mutableIntStateOf(0) }
    val scope = rememberCoroutineScope()
    FormDialog(CaseworkWords.aiRequestTitle(r.id), q.button.ifEmpty { CaseworkWords.SAVE_FEEDBACK }, busy, onSave = {
        if (busy) return@FormDialog
        presses++
        commentError = null
        ratingError = if (rating.isEmpty()) CaseworkWords.RATING_NEEDED else null
        error = ratingError
        if (error != null) return@FormDialog
        scope.launchSave({ busy = it }, { error = it; presses++ }) {
            try {
                val reply = api.call("ai_quality_rate", body = Casework.rateBody(r.id, rating, comment))
                onDone(reply.str("message") ?: "Feedback saved for AI request #${r.id}.", rating, comment.trim())
            } catch (e: ApiException) {
                val refused = Casework.fieldErrors(e)
                ratingError = refused["rating"]; commentError = refused["comment"]
                throw e
            }
        }
    }, onCancel = onCancel) {
        if (r.title.isNotBlank()) Text(r.title)
        if (r.detail.isNotBlank()) Text(r.detail)
        Choice(q.ratingLabel.ifEmpty { CaseworkWords.RATING_LABEL }, rating, listOf("" to CaseworkWords.CHOOSE_RATING) + q.ratings.map { it to it }, error = ratingError, required = true) { rating = it }
        // The box takes no more than the server does.
        Field(q.commentLabel.ifEmpty { CaseworkWords.COMMENT_LABEL }, comment, { comment = it.take(q.commentMax) }, singleLine = false, minLines = 3, error = commentError)
        ErrorText(error, focusKey = presses)
    }
}

/* ---------- 14. A work entry's signature ---------- */

/**
 * "Signature": the picture drawn when a work entry was signed, with the server's sentence above it
 * and its description as the picture's name. Held in memory only while this is open: it is never
 * written to the phone or kept in an offline copy, and the dialog closes when the app locks.
 */
@Composable
fun SignatureDialog(api: Api, logId: Int, onClose: () -> Unit) {
    val state = rememberLoaded(logId) {
        Casework.signature(api.call("work_log_signature", mapOf("id" to logId.toString()))) ?: throw ApiException(CaseworkWords.SIGNATURE_UNREADABLE)
    }
    val locked = LocalAppLocked.current
    LaunchedEffect(locked) { if (locked) onClose() }
    AlertDialog(
        onDismissRequest = onClose,
        title = { Text(CaseworkWords.SIGNATURE, modifier = Modifier.semantics { heading() }) },
        text = {
            Column(Modifier.verticalScroll(rememberScrollState())) {
                val s = state.data
                when {
                    s != null -> {
                        if (s.text.isNotBlank()) Text(s.text)
                        val picture = remember(s) { try { android.graphics.BitmapFactory.decodeByteArray(s.image, 0, s.image.size) } catch (e: Exception) { null } }
                        if (picture != null) Image(picture.asImageBitmap(), contentDescription = s.alt.ifBlank { s.text }, modifier = Modifier.fillMaxWidth())
                        else ErrorText(CaseworkWords.SIGNATURE_UNREADABLE)
                    }
                    state.error != null -> ErrorText(state.error)
                    else -> Loading("the signature")
                }
            }
        },
        confirmButton = { TextButton(onClick = onClose) { Text(CaseworkWords.DONE) } },
    )
}

/* ---------- 5. A new referral ---------- */

/** "Add a referral" on the Referrals screen: a name and an optional reason, sent once with its key. */
@Composable
fun AddReferralDialog(api: Api, onDone: (String) -> Unit, onCancel: () -> Unit) {
    var name by rememberSaveable { mutableStateOf("") }
    var reason by rememberSaveable { mutableStateOf("") }
    // One key for the life of the form, kept after no answer: a retry adds the referral once.
    var idem by rememberSaveable { mutableStateOf("") }
    var busy by remember { mutableStateOf(false) }
    var error by remember { mutableStateOf<String?>(null) }
    var nameError by remember { mutableStateOf<String?>(null) }
    var reasonError by remember { mutableStateOf<String?>(null) }
    var presses by remember { mutableIntStateOf(0) }
    val scope = rememberCoroutineScope()
    FormDialog(CaseworkWords.ADD_REFERRAL, CaseworkWords.ADD_REFERRAL_BUTTON, busy, onSave = {
        if (busy) return@FormDialog
        presses++
        reasonError = null
        nameError = if (name.isBlank()) CaseworkWords.REFERRAL_NAME_NEEDED else null
        error = nameError
        if (error != null) return@FormDialog
        scope.launchSave({ busy = it }, { error = it; presses++ }) {
            try {
                val r = api.callOnce("add_referral", Casework.referralBody(name, reason), idem, { idem = it }, "the referral")
                onDone(r.str("message") ?: "Referral created for ${name.trim()}.")
            } catch (e: ApiException) {
                val refused = Casework.fieldErrors(e)
                nameError = refused["name"]; reasonError = refused["reason"]
                throw e
            }
        }
    }, onCancel = onCancel) {
        // Each box takes no more than the server does.
        Field(CaseworkWords.REFERRAL_NAME, name, { name = it.take(Casework.REFERRAL_NAME_MAX) }, required = true, error = nameError)
        Field(CaseworkWords.REFERRAL_REASON, reason, { reason = it.take(Casework.REFERRAL_REASON_MAX) }, hint = "optional", error = reasonError)
        ErrorText(error, focusKey = presses)
    }
}

/* ---------- 7. Several client requests closed at once ---------- */

/**
 * "Close several requests at once": the open requests the server marks as closable together, as
 * ticks, set to Done or Declined. [reload] reads the list behind the dialog again.
 */
@Composable
fun CloseRequestsDialog(api: Api, requests: List<JSONObject>, reload: () -> Unit, onDone: (String) -> Unit, onCancel: () -> Unit) {
    val open = Casework.bulkClosable(requests)
    var chosenText by rememberSaveable { mutableStateOf("") }
    val chosen = idsFromText(chosenText).filter { id -> open.any { it.optInt("id") == id } }.toSet()
    var to by rememberSaveable { mutableStateOf("Done") }
    var busy by remember { mutableStateOf(false) }
    var error by remember { mutableStateOf<String?>(null) }
    var groupError by remember { mutableStateOf<String?>(null) }
    var toError by remember { mutableStateOf<String?>(null) }
    var presses by remember { mutableIntStateOf(0) }
    val scope = rememberCoroutineScope()
    FormDialog(CaseworkWords.CLOSE_SEVERAL, CaseworkWords.CLOSE_REQUESTS_BUTTON, busy, onSave = {
        if (busy) return@FormDialog
        presses++
        toError = null
        groupError = if (chosen.isEmpty()) CaseworkWords.CLOSE_REQUESTS_NONE else null
        error = groupError
        if (error != null) return@FormDialog
        scope.launchSave({ busy = it }, { error = it; presses++ }) {
            try {
                val r = api.call("portal_requests_close", body = Casework.requestsCloseBody(chosen, to))
                onDone(r.str("message") ?: "Requests set to $to.")
            } catch (e: ApiException) {
                val refused = Casework.fieldErrors(e)
                toError = refused["to"]; groupError = refused["request_ids"]
                // The chosen requests are no longer open: the list is read again behind this.
                if (e.status == 409) { chosenText = ""; reload() }
                throw e
            }
        }
    }, onCancel = onCancel) {
        Heading(CaseworkWords.OPEN_REQUESTS)
        open.forEach { q ->
            val label = listOfNotNull(q.str("client_name"), q.str("type_label") ?: q.str("type"), q.str("created_at")?.let { dayText(it) }).joinToString(", ")
            Tick(label, q.optInt("id") in chosen, error = groupError, showError = false) { on -> chosenText = idsToText(if (on) chosen + q.optInt("id") else chosen - q.optInt("id")) }
        }
        Choice(CaseworkWords.SET_THEM_TO, to, CaseworkWords.CLOSE_TO_CHOICES, error = toError) { to = it }
        ErrorText(error, focusKey = presses)
    }
}

/* ---------- 4. Documentation review: why a flagged note is acceptable ---------- */

/**
 * "Record review": why the flag on a note of the documentation review is acceptable. [item]: the
 * note as the list has it now (its fingerprint is the note text the review is recorded against).
 * [onDone]: the server's sentence and the list read again. [onStale]: the note was edited since the
 * list was read: the server's sentence and the list as it is now; when the note is still on it this
 * stays open with what was typed, and takes the note's new fingerprint from [item].
 */
@Composable
fun ReviewAckDialog(api: Api, item: JSONObject, onDone: (String, List<JSONObject>?) -> Unit, onStale: (String, List<JSONObject>) -> Unit, onCancel: () -> Unit) {
    var text by rememberSaveable { mutableStateOf("") }
    var busy by remember { mutableStateOf(false) }
    var error by remember { mutableStateOf<String?>(null) }
    var boxError by remember { mutableStateOf<String?>(null) }
    var presses by remember { mutableIntStateOf(0) }
    val scope = rememberCoroutineScope()
    val noteId = item.optInt("note_id")
    suspend fun list(): List<JSONObject>? = try { api.call("doc_review").optJSONArray("items").objects() } catch (e: ApiException) { if (e.status == 401) throw e; null }
    FormDialog(CaseworkWords.REVIEW_TITLE, CaseworkWords.REVIEW_TITLE, busy, onSave = {
        if (busy) return@FormDialog
        presses++
        boxError = if (text.isBlank()) CaseworkWords.REVIEW_NEEDED else null
        error = boxError
        if (error != null) return@FormDialog
        scope.launchSave({ busy = it }, { error = it; presses++ }) {
            try {
                val r = api.call("doc_review_ack", body = Casework.reviewAckBody(noteId, item.optString("fingerprint"), text))
                onDone(r.str("message") ?: "Review recorded.", list())
            } catch (e: ApiException) {
                if (Casework.reviewStale(e)) {
                    val message = e.message ?: "This note was edited after the page was opened, so the review was not recorded. Read the note text again, then record the review."
                    list()?.let { onStale(message, it) }
                    throw e
                }
                boxError = Casework.fieldErrors(e)["rationale"]
                throw e
            }
        }
    }, onCancel = onCancel) {
        Text(item.optString("client_name") + ", " + (item.str("subject") ?: "Case note"))
        item.str("flagged_for")?.let { Text("Flagged for $it") }
        // The box takes no more than the server does.
        Field(CaseworkWords.REVIEW_BOX, text, { text = it.take(Casework.RATIONALE_MAX) }, singleLine = false, minLines = 3, required = true, error = boxError)
        ErrorText(error, focusKey = presses)
    }
}
