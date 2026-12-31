package org.casemanagement.app.ui

import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.unit.dp
import androidx.navigation.NavHostController
import org.casemanagement.app.Api
import org.casemanagement.app.ApiException
import org.casemanagement.app.Goal
import org.casemanagement.app.GoalTemplate
import org.casemanagement.app.TrackNotes
import org.casemanagement.app.WorkLog
import org.casemanagement.app.countLabel
import org.casemanagement.app.dialogKey
import org.casemanagement.app.listTotal
import org.casemanagement.app.mergeReloadedMap
import org.casemanagement.app.openedValues
import org.casemanagement.app.strings
import org.casemanagement.app.parseGoalProgress
import org.casemanagement.app.parseGoalTemplates
import org.casemanagement.app.parseGoals
import org.casemanagement.app.parseTrackNotes
import org.casemanagement.app.parseTracks
import org.casemanagement.app.parseWorkLogs
import kotlinx.coroutines.launch
import org.casemanagement.app.objects
import org.casemanagement.app.str
import org.json.JSONObject
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale
import java.util.UUID

/** Everything the track screen reads; the lists that could not be read are null (said on the screen). */
private class TrackData(
    val goals: List<Goal>, val expenses: List<JSONObject>, val amend: JSONObject, val active: Boolean,
    val logs: List<WorkLog>?, val notes: TrackNotes?, val logsTotal: Int = logs?.size ?: 0,
    /** 4.45.0: the track as the client's record lists it (service, authorization number, status, rate); null when it could not be read. */
    val row: JSONObject? = null,
    /** 4.49.0: whether the server has more hours entries than this first page ("Show more hours"). */
    val logsMore: Boolean = false,
)

/**
 * A training track: its authorization (hours used, when it runs out), goals with their progress
 * and history, case notes filed on it, the hours logged (correct or delete one not yet billed),
 * expenses, Log hours and the emailed progress report (4.26.0, as the iPhone app). Progress and
 * expenses are kept offline as in the iPhone app.
 */
@Composable
fun TrackScreen(api: Api, nav: NavHostController, clientId: Int, trackId: Int) {
    val state = rememberLoaded(trackId) {
        val q = mapOf("track_id" to trackId.toString())
        val goals = parseGoals(api.call("goals", q))
        val expenses = api.call("expenses", q).optJSONArray("expenses").objects()
        val amend = try { api.call("amendment", mapOf("track" to trackId.toString())) } catch (e: ApiException) { JSONObject() }
        // Only active tracks take hours; the tracks list holds exactly those.
        val active = try { parseTracks(api.call("tracks")).any { it.id == trackId } } catch (e: ApiException) { true }
        val logsReply = try { api.call("work_logs", q) } catch (e: ApiException) { if (e.status == 401) throw e; null }
        val logs = logsReply?.let { parseWorkLogs(it) }
        val notes = try { parseTrackNotes(api.call("track_notes", q)) } catch (e: ApiException) { if (e.status == 401) throw e; null }
        // 4.29.0: the server's total, so a cut list says "latest N of M".
        // 4.45.0: the header's service, authorization number, status and rate, from the client's record (as the iPhone app).
        val row = try { api.call("client", mapOf("id" to clientId.toString())).optJSONArray("tracks").objects().firstOrNull { it.optInt("id") == trackId } }
            catch (e: ApiException) { if (e.status == 401) throw e; null }
        TrackData(goals, expenses, amend, active, logs, notes, listTotal(logsReply, logs?.size ?: 0), row,
            logsMore = logsReply != null && org.casemanagement.app.Paging.info(logsReply, logs?.size ?: 0).more)
    }
    // 4.45.0: a goal's status changed in one step, asked about first (it rewrites the recorded percent).
    var statusGoalId by rememberSaveable { mutableIntStateOf(0) }
    var statusTo by rememberSaveable { mutableStateOf("") }
    var statusBusy by remember { mutableStateOf(false) }
    // 4.29.0: each dialog's opener is the item's id, kept across rotation, so the dialog comes back
    // for the same item (with what was typed) and never hands its fields to another item.
    var goalForId by rememberSaveable { mutableIntStateOf(0) }
    var progressForId by rememberSaveable { mutableIntStateOf(0) }
    var addingGoal by rememberSaveable { mutableStateOf(false) }
    var addingExpense by rememberSaveable { mutableStateOf(false) }
    var deletingExpenseId by rememberSaveable { mutableIntStateOf(0) }
    var logForId by rememberSaveable { mutableIntStateOf(0) }
    var correctingId by rememberSaveable { mutableIntStateOf(0) }
    var deletingLogId by rememberSaveable { mutableIntStateOf(0) }
    val data = state.data
    val goalFor = data?.goals?.firstOrNull { it.id == goalForId }
    val progressFor = data?.goals?.firstOrNull { it.id == progressForId }
    // 4.49.0: the hours and the notes are read a page at a time ("Show more hours", "Show more notes"); an entry or a
    // note that "Show more" added is found here too.
    val paged = caseworkOffered(api)
    val logRows = remember(data) { data?.logs?.let { MoreRows(it, pagedOn(api, org.casemanagement.app.PageInfo(data.logsTotal, data.logsMore))) { l -> l.id } } }
    val noteRows = remember(data) { data?.notes?.let { MoreRows(it.notes, pagedOn(api, org.casemanagement.app.PageInfo(it.total, it.total > it.notes.size))) { n -> n.id } } }
    val logFor = logRows?.rows?.firstOrNull { it.id == logForId }
    val correcting = logRows?.rows?.firstOrNull { it.id == correctingId }
    val deletingLog = logRows?.rows?.firstOrNull { it.id == deletingLogId }
    // 4.49.0: a work entry's signature on screen (its id), the note a homework draft is being made from, and the draft.
    var signatureFor by rememberSaveable { mutableIntStateOf(0) }
    var draftingFrom by remember { mutableIntStateOf(0) }
    var homeworkDraft by remember { mutableStateOf<org.casemanagement.app.HomeworkDraft?>(null) }
    val deletingExpense = data?.expenses?.firstOrNull { it.optInt("id") == deletingExpenseId }
    var openNotes by remember { mutableStateOf(setOf<Int>()) }
    var notice by remember { mutableStateOf<String?>(null) }
    var error by remember { mutableStateOf<String?>(null) }
    val scope = rememberCoroutineScope()

    Show(state, "the track") { t ->
        val a = t.amend
        val title = a.str("title") ?: "Training track"
        Page {
            Heading((a.str("client")?.let { "$it: " } ?: "") + title, large = true)
            ScreenTitle((a.str("client")?.let { "$it: " } ?: "") + title)
            NoticeText(notice)
            ErrorText(error)
            // 4.45.0: the track's service, authorization number, status and rate, as the iPhone app's header.
            t.row?.let { row ->
                Heading("Authorization")
                row.str("service_type")?.let { ListRow(listOf("Service: $it")) }
                row.str("auth_number")?.let { ListRow(listOf("Authorization number: $it")) }
                row.str("status")?.let { ListRow(listOf("Status: $it")) }
                if (row.has("hourly_rate") && !row.isNull("hourly_rate")) row.optString("hourly_rate").toDoubleOrNull()?.let { ListRow(listOf(rateLine(it))) }
            }
            if (a.has("authorized")) {
                // The bar is for the eye; the row under it says the same in words, so the bar is not a stop of its own.
                if (a.optDouble("authorized", 0.0) > 0) androidx.compose.material3.LinearProgressIndicator(
                    progress = { (a.optDouble("pct", 0.0) / 100.0).coerceIn(0.0, 1.0).toFloat() },
                    modifier = Modifier.fillMaxWidth().padding(top = 8.dp).height(8.dp).clearAndSetSemantics { })
                ListRow(listOf("${hoursText(a.optDouble("worked", 0.0))} of ${hoursText(a.optDouble("authorized", 0.0))} hours used (${a.optInt("pct")}%), ${hoursText(a.optDouble("remaining", 0.0))} left"))
                a.str("expiration")?.let { ListRow(listOf((if (a.optBoolean("expired")) "Ended " else "Ends ") + dayText(it))) }
                a.str("run_out")?.let { ListRow(listOf("At the recent pace the ${if (a.optString("run_out_basis") == "funds") "funds" else "hours"} run out around " + dayText(it))) }
                // 4.37.0 (S12): the amendment letter, its request and the reply, as the iPhone app.
                ListRow(listOf(AMENDMENT_ROW), action = "open it", onClick = { nav.navigate("amendment/$clientId/$trackId") })
            }
            if (t.active) PrimaryButton("Log hours") { nav.navigate("hours/$clientId/$trackId") }
            else Text("This track is not active, so hours cannot be logged on it.")
            // Sending the report needs the reports permission, as on the website.
            if (api.can("reports")) SecondaryButton("Email the progress report to the VR counselor") { nav.navigate("report/$clientId/$trackId") }
            // 4.49.0: the website's progress report page for this track (edit, download, email), in the app.
            if (pagesOffered(api) && api.can("reports")) PageOpenButton(nav, org.casemanagement.app.PageRules.TRACK_REPORT, "report", mapOf("track" to trackId.toString()))
            SecondaryButton("Edit the track") { nav.navigate("trackEdit/$clientId/$trackId") }
            // 4.45.0: the voice assistant opened from a track knows the client and the track ("log an hour on this track").
            if (api.aiHas("voice") && api.can("clients")) SecondaryButton("Voice assistant") {
                nav.navigate(VoiceRules.route(clientId, a.str("client") ?: "", trackId, title) { android.net.Uri.encode(it) })
            }

            Heading("SMART goals (${t.goals.size})")
            if (t.goals.isEmpty()) Text("No goals yet.")
            t.goals.forEachIndexed { i, g ->
                ListRow(listOfNotNull("Goal ${i + 1} of ${t.goals.size}: " + g.specificGoal, g.measurableMetric.ifEmpty { null }?.let { "Measured by: $it" },
                    g.targetDate?.let { "Target: " + dayText(it) }, "${g.progressPct} percent, ${g.status}"),
                    action = "record progress or see its history", onClick = { goalForId = g.id })
            }
            SecondaryButton("Add a goal") { addingGoal = true }

            val notes = t.notes
            val noteList = noteRows?.rows
            // 4.49.0: with "Show more notes" the heading says how many are listed of how many there are.
            Heading(when {
                notes == null || noteRows == null || noteList == null -> org.casemanagement.app.CaseworkWords.TRACK_NOTES
                paged -> org.casemanagement.app.CaseworkWords.counted(org.casemanagement.app.CaseworkWords.TRACK_NOTES, noteList.size, noteRows.total)
                notes.total > notes.notes.size -> "Case notes for this track (latest ${notes.notes.size} of ${notes.total})"
                else -> "Case notes for this track (${notes.notes.size})"
            })
            when {
                notes == null -> Text("The notes could not be loaded. Choose Refresh at the end of the page to try again.")
                notes.notes.isEmpty() -> Text("No notes on this track yet.")
            }
            val noteAt = noteRows?.let { newRowModifier(it) }
            // 4.49.0: a homework draft from a note, with the clients permission, when the AI feature is on and the track takes work.
            val canDraftHomework = paged && api.can("clients") && api.aiHas("homework_draft") && t.active
            Announce(if (draftingFrom != 0) org.casemanagement.app.CaseworkWords.DRAFTING_HOMEWORK else null, key = draftingFrom)
            noteList?.forEachIndexed { i, n ->
                val open = n.id in openNotes
                ListRow(listOf(n.subject, n.noteType + ", " + whenText(n.createdAt) + (n.author?.let { ", by $it" } ?: "")),
                    action = if (open) "close the note" else "read the note", state = if (open) "expanded" else "collapsed",
                    modifier = noteAt?.invoke(i, clickable = true) ?: Modifier,
                    onClick = { openNotes = if (open) openNotes - n.id else openNotes + n.id })
                if (open) {
                    Text(n.body)
                    // 4.45.0: as on the client's record and the iPhone app: an editable note can be edited here, a locked one takes an addendum.
                    if (n.canEdit) SecondaryButton("Edit note: ${n.subject}") { nav.navigate("note/$clientId/edit/${n.id}") }
                    else if (n.locked) SecondaryButton("Add addendum to ${n.subject}") { nav.navigate("note/$clientId/addendum/${n.id}") }
                    // 4.49.0: the note as it was before each edit.
                    if (paged && n.versions > 0) SecondaryButton(org.casemanagement.app.CaseworkWords.versionsButton(n.versions, n.subject)) { nav.navigate("noteVersions/${n.id}") }
                    // 4.49.0: the Assign homework form, filled from an AI draft of this note; nothing is saved until Assign.
                    if (canDraftHomework) SecondaryButton(if (draftingFrom == n.id) BUSY_WAIT else org.casemanagement.app.CaseworkWords.draftHomework(n.subject)) {
                        if (draftingFrom != 0) return@SecondaryButton
                        draftingFrom = n.id; error = null; notice = null
                        scope.launch {
                            try { homeworkDraft = org.casemanagement.app.Casework.homeworkDraft(api.call("ai_homework_draft", body = org.casemanagement.app.Casework.homeworkDraftBody(trackId, n.id))) }
                            catch (e: ApiException) { error = e.message } finally { draftingFrom = 0 }
                        }
                    }
                }
            }
            if (noteRows != null && paged) ShowMore(noteRows, org.casemanagement.app.CaseworkWords.NOUN_NOTES) { shown ->
                // track_notes pages with notes_offset, 50 at a time; its count of all notes is notes_total.
                parseTrackNotes(api.call("track_notes", org.casemanagement.app.Paging.next(mapOf("track_id" to trackId.toString()), shown, offsetKey = "notes_offset")))
                    .let { it.notes to org.casemanagement.app.PageInfo(it.total, it.total > shown + it.notes.size) }
            }
            else if (notes != null && notes.total > notes.notes.size) Text("The older notes are on the website's track page.")
            SecondaryButton("Add a note on this track") { nav.navigate("trackNote/$clientId/$trackId") }

            val logs = logRows?.rows
            Heading(when {
                logRows == null -> org.casemanagement.app.CaseworkWords.HOURS_LOGGED
                paged -> org.casemanagement.app.CaseworkWords.counted(org.casemanagement.app.CaseworkWords.HOURS_LOGGED, logRows.rows.size, logRows.total)
                else -> countLabel("Hours logged", logRows.rows.size, t.logsTotal)
            })
            when {
                logs == null -> Text("The hours logged could not be loaded.")
                logs.isEmpty() -> Text("No hours logged on this track.")
                !paged && t.logsTotal > logs.size -> Text("The older entries are on the website's track page.")
            }
            val logAt = logRows?.let { newRowModifier(it) }
            logs?.forEachIndexed { i, l ->
                ListRow(listOf(workLogSummary(l), l.description), action = if (l.isBilled) null else "correct or delete it",
                    modifier = logAt?.invoke(i, clickable = !l.isBilled) ?: Modifier,
                    onClick = if (l.isBilled) null else ({ logForId = l.id }))
                // 4.49.0: the signature drawn when the entry was signed.
                if (paged && l.hasSignature && api.can("clients")) SecondaryButton(org.casemanagement.app.CaseworkWords.viewSignature(workLogSummary(l))) { signatureFor = l.id }
            }
            if (logRows != null) ShowMore(logRows, org.casemanagement.app.CaseworkWords.NOUN_HOURS) { shown ->
                api.call("work_logs", org.casemanagement.app.Paging.next(mapOf("track_id" to trackId.toString()), shown)).let { r ->
                    parseWorkLogs(r).let { page -> page to org.casemanagement.app.Paging.info(r, shown + page.size) }
                }
            }
            // 4.49.0: what is unbilled on the track, and a draft invoice from it for those who may bill.
            if (paged && api.can("clients")) TrackInvoiceSection(api, nav, trackId, state.key, onMessage = { notice = it; error = null }, onError = { notice = null; error = it })

            Heading("Billable expenses (${t.expenses.size})")
            if (t.expenses.isEmpty()) Text("No expenses logged on this track.")
            t.expenses.forEach { e ->
                val billed = e.optBoolean("is_billed")
                ListRow(listOf("$" + String.format(Locale.US, "%,.2f", e.optDouble("amount", 0.0)) + ", " + e.optString("description"),
                    dayText(e.str("expense_date")) + if (billed) ", on an invoice" else ", not yet billed"),
                    action = if (billed) null else "delete it", onClick = if (billed) null else ({ deletingExpenseId = e.optInt("id") }))
            }
            SecondaryButton("Add an expense") { addingExpense = true }
            // 4.45.0: this track's practice quizzes (ClientQuizzes.kt); Refresh reads them again too.
            PracticeQuizzesSection(api, nav, clientId, trackId, clientName = a.str("client"), reload = state.key)
            SecondaryButton("Refresh") { state.reload() }
        }
    }

    goalFor?.let { g ->
        AlertDialog(
            onDismissRequest = { goalForId = 0 },
            title = { Text(g.specificGoal, modifier = Modifier.semantics { heading() }) },
            text = {
                // Scrolls (4.29.0), so a long goal at a large text size never hides the buttons.
                Column(Modifier.verticalScroll(rememberScrollState())) {
                    Text("${g.progressPct} percent, ${g.status}.")
                    TextButton(onClick = { goalForId = 0; progressForId = g.id }) { Text("Record progress") }
                    TextButton(onClick = { goalForId = 0; nav.navigate("goal/${g.id}/" + android.net.Uri.encode(g.specificGoal.ifEmpty { "-" })) }) { Text("Progress history") }
                    // 4.45.0: the status changed in one step (asked about first), as the iPhone app's status picker.
                    GOAL_STATUSES.filter { it != g.status }.forEach { st ->
                        TextButton(enabled = !statusBusy, onClick = { goalForId = 0; statusTo = st; statusGoalId = g.id }) { Text(if (st == "Achieved") "Mark achieved" else "Mark $st") }
                    }
                }
            },
            confirmButton = { TextButton(onClick = { goalForId = 0 }) { Text("Close") } },
        )
    }
    data?.goals?.firstOrNull { it.id == statusGoalId }?.let { g ->
        val short = shortGoal(data.goals.indexOf(g) + 1, data.goals.size, g.specificGoal)
        val opens = goalStatusOpensProgress(g.status, statusTo)
        Confirm(goalStatusQuestion(short, g.status, statusTo, g.progressPct), "", if (opens) "Record progress" else if (statusTo == "Achieved") "Mark achieved" else "Mark $statusTo", {
            if (opens) { progressForId = g.id; return@Confirm }
            if (statusBusy) return@Confirm
            statusBusy = true; error = null; notice = null
            val to = statusTo
            scope.launch {
                try { api.call("update_goal", body = goalStatusBody(g.id, to)); notice = goalStatusSaved(to); state.reload() }
                catch (e: ApiException) { error = e.message } finally { statusBusy = false }
            }
        }, { statusGoalId = 0 }, no = "Keep ${g.status}")
    }
    logFor?.let { l ->
        AlertDialog(
            onDismissRequest = { logForId = 0 },
            title = { Text(workLogSummary(l), modifier = Modifier.semantics { heading() }) },
            text = {
                Column(Modifier.verticalScroll(rememberScrollState())) {
                    Text(l.description)
                    TextButton(onClick = { logForId = 0; correctingId = l.id }) { Text("Correct hours or miles") }
                    TextButton(onClick = { logForId = 0; deletingLogId = l.id }) { Text("Delete the entry") }
                }
            },
            confirmButton = { TextButton(onClick = { logForId = 0 }) { Text("Close") } },
        )
    }
    deletingLog?.let { l ->
        Confirm("Delete the entry?", workLogSummary(l) + ". It moves to the trash, where an administrator can restore it for 30 days.", "Delete entry", {
            error = null; notice = null
            scope.launch {
                try { notice = api.call("delete_log", body = JSONObject().put("id", l.id)).optString("message").ifEmpty { "Entry deleted." }; state.reload() }
                catch (e: ApiException) { error = e.message }
            }
        }, { deletingLogId = 0 })
    }
    deletingExpense?.let { e ->
        val what = "$" + String.format(Locale.US, "%,.2f", e.optDouble("amount", 0.0)) + " on " + dayText(e.str("expense_date"))
        Confirm("Delete the expense?", "$what, ${e.optString("description")}. It moves to the trash, where an administrator can restore it for 30 days.", "Delete expense", {
            error = null; notice = null
            scope.launch {
                try { api.call("delete_expense", body = JSONObject().put("id", e.optInt("id"))); notice = "Expense of $what moved to the trash." }
                catch (x: ApiException) { error = x.message }
                state.reload()
            }
        }, { deletingExpenseId = 0 })
    }
    // 4.49.0: the Assign homework form, opened for this track with the draft in it.
    homeworkDraft?.let { d ->
        AssignHomeworkDialog(api, clientId, onDone = { m -> homeworkDraft = null; notice = m }, onCancel = { homeworkDraft = null }, draft = d, draftTrack = trackId)
    }
    if (signatureFor != 0) SignatureDialog(api, signatureFor) { signatureFor = 0 }
    // Keyed by the item (4.29.0): fields kept across rotation belong to that item only.
    correcting?.let { l -> key(dialogKey("correct", l.id)) { CorrectLogDialog(api, l, onDone = { m -> correctingId = 0; notice = m; state.reload() }, onCancel = { correctingId = 0 }) } }
    progressFor?.let { g -> key(dialogKey("progress", g.id)) { ProgressDialog(api, g, onDone = { m -> progressForId = 0; notice = m; state.reload() }, onCancel = { progressForId = 0 }) } }
    if (addingGoal) AddGoalDialog(api, trackId, onDone = { m -> addingGoal = false; notice = m; state.reload() }, onCancel = { addingGoal = false })
    if (addingExpense) ExpenseDialog(api, trackId, onDone = { m -> addingExpense = false; notice = m; state.reload() }, onCancel = { addingExpense = false })
}

/** An hours entry as it is read out: its day, hours, miles and whether it is billed. */
fun workLogSummary(l: WorkLog): String =
    dayText(l.workDate) + ": " + hoursText(l.hours) + (if (l.hours == 1.0) " hour" else " hours") +
        (if (l.mileage > 0) ", " + hoursText(l.mileage) + " miles" else "") + if (l.isBilled) ", on an invoice" else ", not yet billed"

/** A goal's progress, newest first (goal_progress). */
@Composable
fun GoalHistoryScreen(api: Api, goalId: Int, goalText: String) {
    val query = mapOf("goal" to goalId.toString())
    val state = rememberLoaded(goalId) { api.call("goal_progress", query).let { r -> parseGoalProgress(r).let { Triple(it, listTotal(r, it.size), org.casemanagement.app.Paging.info(r, it.size)) } } }
    val paged = caseworkOffered(api)
    Page {
        Heading("Goal: $goalText", large = true)
        Show(state, "the history") { (list, total, info) ->
            // 4.49.0: the history is read a page at a time ("Show more history"); the entries carry no id, so one is told from another by what it says.
            val more = remember(list) { MoreRows(list, pagedOn(api, info)) { it.hashCode() } }
            val rowAt = newRowModifier(more)
            // 4.29.0: a cut list says so ("latest N of M").
            Announce(if (total > list.size) "Latest ${list.size} of $total progress entries." else "${list.size} progress ${if (list.size == 1) "entry" else "entries"}.", key = list.size)
            if (paged) Heading(org.casemanagement.app.CaseworkWords.counted(org.casemanagement.app.CaseworkWords.PROGRESS_HISTORY, more.rows.size, more.total))
            if (list.isEmpty()) Text("No progress recorded yet.")
            if (!paged && total > list.size) Text("Showing the latest ${list.size} of $total entries. The older ones are on the website.")
            more.rows.forEachIndexed { i, h ->
                ListRow(listOfNotNull("${h.progressPct}%, ${h.status}", whenText(h.createdAt) + (h.byName?.let { ", by $it" } ?: ""), h.note), modifier = rowAt(i))
            }
            ShowMore(more, org.casemanagement.app.CaseworkWords.NOUN_HISTORY) { shown ->
                api.call("goal_progress", org.casemanagement.app.Paging.next(query, shown)).let { r -> parseGoalProgress(r).let { it to org.casemanagement.app.Paging.info(r, shown + it.size) } }
            }
        }
    }
}

/** Correct an unbilled entry's hours and miles, with a reason (correct_log). */
@Composable
private fun CorrectLogDialog(api: Api, l: WorkLog, onDone: (String) -> Unit, onCancel: () -> Unit) {
    var hours by rememberSaveable { mutableStateOf(hoursText(l.hours)) }
    var miles by rememberSaveable { mutableStateOf(hoursText(l.mileage)) }
    var reason by rememberSaveable { mutableStateOf("") }
    var error by remember { mutableStateOf<String?>(null) }
    var hoursError by remember { mutableStateOf<String?>(null) }
    var milesError by remember { mutableStateOf<String?>(null) }
    var busy by remember { mutableStateOf(false) }
    val scope = rememberCoroutineScope()
    FormDialog("Correct the entry of " + dayText(l.workDate), "Save", busy, onSave = {
        if (busy) return@FormDialog
        // 4.29.0: each error on its own field, as well as in the summary.
        // 4.45.0: read as Log hours reads them, within the server's limits (0 to 24 hours, 0 to 1000 miles), as the iPhone app.
        val (h, m, bad) = correctLogCheck(hours, miles)
        hoursError = bad["hours"]; milesError = bad["miles"]
        if (h == null || m == null) { error = errorSummary(listOf(hoursError, milesError)); return@FormDialog }
        scope.launchSave({ busy = it }, { error = it }) {
            val r = api.call("correct_log", body = JSONObject().put("id", l.id).put("hours", h).put("mileage", m).put("reason", reason.trim()))
            onDone(r.optString("message").ifEmpty { "Entry corrected." })
        }
    }, onCancel = onCancel) {
        Field("Hours", hours, { hours = it }, keyboard = KeyboardType.Decimal, error = hoursError, required = true)
        Field("Miles", miles, { miles = it }, keyboard = KeyboardType.Decimal, error = milesError)
        Field("Reason for the correction", reason, { reason = it })
        ErrorText(error)
    }
}

/** 4.34.0: an AI draft goes below what was typed, never in its place. */
fun appendDraftBelow(current: String, draft: String): String {
    val d = draft.trim()
    if (d.isEmpty()) return current
    return if (current.isBlank()) d else current.trimEnd() + "\n\n" + d
}

/**
 * 4.34.0: the report's choices and text as send_report, report_preview and the AI drafts take
 * them. [period] counts only when there is a last report; [signature] and the rest only for sending.
 * An empty [recipient] is left out (the server sends to the counselor on file).
 */
fun reportPayload(trackId: Int, kind: String, period: Boolean, lastReport: String?, intro: String? = null, barriers: String? = null,
                  recommendations: String? = null, signature: String? = null, recipient: String? = null,
                  ccSelf: Boolean? = null, sharePortal: Boolean? = null): JSONObject {
    val b = JSONObject().put("track_id", trackId).put("report_kind", if (kind == "final") "final" else "progress")
        .put("period", if (period && lastReport != null) 1 else 0)
    intro?.let { b.put("intro", it.trim()) }
    barriers?.let { b.put("barriers", it.trim()) }
    recommendations?.let { b.put("recommendations", it.trim()) }
    signature?.let { b.put("signature", it.trim()) }
    recipient?.trim()?.takeIf { it.isNotEmpty() }?.let { b.put("recipient", it) }
    ccSelf?.let { b.put("cc_self", if (it) 1 else 0) }
    sharePortal?.let { b.put("share_portal", if (it) 1 else 0) }
    return b
}

/** 4.34.0: send_report's refusals on their fields: the signature, or who it goes to. */
fun reportFieldErrors(message: String?): Map<String, String> {
    val m = message ?: return emptyMap()
    return when {
        m.contains("to sign the report") -> mapOf("signature" to m)
        m.contains("valid recipient") || m.contains("counselor email") -> mapOf("recipient" to m)
        else -> emptyMap()
    }
}

/** 4.34.0: what send_report's reply says, in one confirmation. */
fun reportSentMessage(r: JSONObject): String {
    val to = r.str("sent_to")
    val what = r.str("report_subject")?.let { "“$it”" } ?: "The report"
    return listOfNotNull(
        if (to == null) "$what was signed and emailed." else "$what was signed and emailed to $to.",
        if (r.optBoolean("copied")) "A copy was sent to you." else null,
        when { !r.has("portal_shared") || r.isNull("portal_shared") -> null; r.optBoolean("portal_shared") -> "A copy is in the client's portal."; else -> "The copy could not be put in the client's portal." },
        r.str("release_warning"),
    ).joinToString(" ")
}

/**
 * The progress or final report emailed to the VR counselor (send_report), as the website's report
 * page (4.34.0): the recipient, a personal message and barriers and recommendations (each with an
 * AI draft, appended below what was typed), the period since the last report, a copy to the sender
 * and to the client's portal, a preview, and the typed signature.
 */
@Composable
fun SendReportScreen(api: Api, nav: NavHostController, clientId: Int, trackId: Int) = FormScreen("this report") { SendReportScreenForm(api, nav, clientId, trackId) }

/** 4.45.0: inside FormScreen (above), so Back with something typed or chosen asks before discarding it. */
@Composable
private fun SendReportScreenForm(api: Api, nav: NavHostController, clientId: Int, trackId: Int) {
    val form = rememberLoaded(trackId) {
        try { api.call("report_form", mapOf("track_id" to trackId.toString())) } catch (e: ApiException) {
            // An older server has no report_form: the report goes to the counselor on file, shown when it can be read.
            if (e.status == 404 || e.status == 400) JSONObject().put("_older", true).also { o ->
                try { api.call("client", mapOf("id" to clientId.toString())).optJSONObject("client")?.str("counselor_email")?.let { o.put("recipient", it) } } catch (x: ApiException) { }
            } else throw e
        }
    }
    Show(form, "the report form") { f -> SendReportForm(api, nav, trackId, f) }
}

@Composable
private fun SendReportForm(api: Api, nav: NavHostController, trackId: Int, f: JSONObject) {
    val lastReport = f.str("last_report_at")
    val myEmail = f.str("my_email")
    var recipient by rememberSaveable { mutableStateOf(f.str("recipient") ?: "") }
    var intro by rememberSaveable { mutableStateOf("") }
    var kind by rememberSaveable { mutableStateOf("progress") }
    var period by rememberSaveable { mutableStateOf(lastReport != null) }
    var barriers by rememberSaveable { mutableStateOf("") }
    var recommendations by rememberSaveable { mutableStateOf("") }
    var ccSelf by rememberSaveable { mutableStateOf(true) }
    var sharePortal by rememberSaveable { mutableStateOf(false) }
    var signature by rememberSaveable { mutableStateOf("") }
    var idem by rememberSaveable { mutableStateOf("") }
    var preview by remember { mutableStateOf<String?>(null) }
    var notice by remember { mutableStateOf<String?>(null) }
    var error by remember { mutableStateOf<String?>(null) }
    var fieldErrors by remember { mutableStateOf<Map<String, String>>(emptyMap()) }
    var busy by remember { mutableStateOf(false) }
    var aiBusy by remember { mutableStateOf(false) }
    // 4.49.1: the server's warning with a drafted message, or with drafted barriers and recommendations (the draft
    // still uses he or she): shown just above the box the draft went into, and said once with the result.
    var introWarning by rememberSaveable { mutableStateOf<String?>(null) }
    var sectionsWarning by rememberSaveable { mutableStateOf<String?>(null) }
    var previewing by remember { mutableStateOf(false) }
    var presses by remember { mutableIntStateOf(0) }
    val scope = rememberCoroutineScope()
    HoldBackWhileSaving(busy)
    // Send to is required, except from an older server that could not name the counselor (it sends to the one on file).
    val recipientRequired = !(f.optBoolean("_older") && f.str("recipient") == null)
    fun choices(b: JSONObject): JSONObject = reportPayload(trackId, kind, period, lastReport).let { p -> p.keys().forEach { k -> b.put(k, p.get(k)) }; b }
    fun reportBody(i: String, br: String, rc: String) = JSONObject().put("intro", i.trim()).put("barriers", br.trim()).put("recommendations", rc.trim())
    fun draft(b: JSONObject, apply: (JSONObject) -> Unit) {
        if (aiBusy) return
        aiBusy = true; error = null; notice = null
        scope.launch {
            try { apply(api.call("ai_draft", body = choices(b))) } catch (e: ApiException) { error = e.message } finally { aiBusy = false }
        }
    }
    Page {
        Heading(if (kind == "final") "Email the final report" else "Email the progress report", large = true)
        NoticeText(notice)
        Field("Send to", recipient, { recipient = it }, keyboard = KeyboardType.Email, required = recipientRequired,
            hint = if (recipientRequired) null else "optional; left empty, it goes to the counselor on file", error = fieldErrors["recipient"])
        if (f.has("counselor_verified") && !f.optBoolean("counselor_verified")) Text("The counselor's email address has not been confirmed yet. Check it before sending.")
        Choice("Report", kind, listOf("progress" to "Progress report", "final" to "Final report (closing: adds skill levels, devices and the closure)")) { kind = it }
        if (lastReport != null) Tick("Cover only the period since the last report (${dayText(lastReport)}); totals stay for the whole authorization", period) { period = it }
        introWarning?.let { Text(it) }
        Field("Personal message", intro, { intro = it }, hint = "optional", singleLine = false, minLines = 3)
        if (api.aiHas("draft")) SecondaryButton(if (aiBusy) "Drafting… this can take up to a minute" else "Draft the personal message with AI") {
            draft(JSONObject().put("type", "report_intro").put("text", intro)) { r ->
                intro = appendDraftBelow(intro, r.optString("text"))
                introWarning = org.casemanagement.app.Casework.warning(r)
                notice = listOfNotNull("Message drafted below what you wrote. Review it before sending.",
                    if (r.optBoolean("truncated")) "Incomplete: the AI stopped before finishing, so check the end of the draft." else null, r.str("placeholder_warning"),
                    introWarning).joinToString(" ")
            }
        }
        sectionsWarning?.let { Text(it) }
        Field("Barriers", barriers, { barriers = it }, hint = "optional", singleLine = false, minLines = 3)
        Field("Recommendations", recommendations, { recommendations = it }, hint = "optional", singleLine = false, minLines = 3)
        if (api.aiHas("draft")) SecondaryButton(if (aiBusy) "Drafting… this can take up to a minute" else "Draft barriers and recommendations with AI") {
            draft(JSONObject().put("type", "report_sections").put("barriers", barriers).put("recommendations", recommendations)) { r ->
                barriers = appendDraftBelow(barriers, r.optString("barriers"))
                recommendations = appendDraftBelow(recommendations, r.optString("recommendations"))
                sectionsWarning = org.casemanagement.app.Casework.warning(r)
                notice = org.casemanagement.app.Casework.withWarning("Barriers and recommendations drafted below what you wrote. Review them before sending." +
                    if (r.optBoolean("truncated")) " Incomplete: the AI stopped before finishing, so check the end of the draft." else "", r)
            }
        }
        Announce(if (aiBusy) "Working… This can take up to a minute." else null, key = aiBusy)
        if (myEmail != null) Tick("Send a copy to me ($myEmail)", ccSelf) { ccSelf = it }
        if (f.optBoolean("can_share_portal")) Tick("Also put a copy in the client's portal", sharePortal) { sharePortal = it }
        SecondaryButton(if (previewing) "Making the preview…" else "Preview the report") {
            if (previewing) return@SecondaryButton
            previewing = true; error = null
            scope.launch {
                try {
                    preview = api.call("report_preview", body = choices(reportBody(intro, barriers, recommendations))).optString("text")
                } catch (e: ApiException) { error = e.message } finally { previewing = false }
            }
        }
        preview?.let { p ->
            Heading("Preview")
            Text(p)
            SecondaryButton("Close the preview") { preview = null }
        }
        Field("Signature: type your full name", signature, { signature = it }, hint = api.userName, required = true, error = fieldErrors["signature"])
        Text("The signature and the time are included on the report and recorded on the client's file.")
        ErrorText(error, focusKey = presses)
        PrimaryButton("Sign and send", busy = busy, missing = stillNeeded(missingNames("Send to" to (recipientRequired && recipient.isBlank()), "Signature" to signature.isBlank()))) {
            presses++
            if (busy) return@PrimaryButton
            fieldErrors = emptyMap()
            scope.launchSave({ busy = it }, { error = it }) {
                val b = reportPayload(trackId, kind, period, lastReport, intro, barriers, recommendations, signature, recipient,
                    ccSelf = ccSelf && myEmail != null, sharePortal = sharePortal)
                // 4.28.0: the server emails before it answers, so a retry after a lost reply carries the same key and emails once (see sendOnce).
                val r = try { api.callOnce("send_report", b, idem, { idem = it }, "the report") } catch (e: ApiException) {
                    fieldErrors = reportFieldErrors(e.message)
                    throw e
                }
                Flash.pending = reportSentMessage(r)
                nav.popBackStack()
            }
        }
    }
}

/** A new SMART goal on the track, typed or started from one of the organisation's templates. */
@Composable
private fun AddGoalDialog(api: Api, trackId: Int, onDone: (String) -> Unit, onCancel: () -> Unit) {
    var specific by rememberSaveable { mutableStateOf("") }
    var metric by rememberSaveable { mutableStateOf("") }
    var focus by rememberSaveable { mutableStateOf("") }
    var target by rememberSaveable { mutableStateOf("") }
    var picking by remember { mutableStateOf(false) }
    var notice by remember { mutableStateOf<String?>(null) }
    var idem by rememberSaveable { mutableStateOf("") }
    var error by remember { mutableStateOf<String?>(null) }
    var specificError by remember { mutableStateOf<String?>(null) }
    var metricError by remember { mutableStateOf<String?>(null) }
    var targetError by remember { mutableStateOf<String?>(null) }
    var busy by remember { mutableStateOf(false) }
    val scope = rememberCoroutineScope()
    if (picking) {
        GoalTemplatePicker(api, onPick = { t ->
            specific = t.specificGoal; metric = t.measurableMetric; focus = t.focusArea ?: ""
            picking = false; notice = "Template filled in. Review the goal before adding it."
        }, onCancel = { picking = false })
        return
    }
    FormDialog("Add a goal", "Add", busy, onSave = {
        if (busy) return@FormDialog
        // 4.29.0: each error on its own field, as well as in the summary.
        specificError = if (specific.isBlank()) "Specific objective: say what the client will be able to do." else null
        metricError = if (metric.isBlank()) "Measurable criteria: say how progress on this goal is measured." else null
        targetError = if (target.isNotBlank() && !Regex("^\\d{4}-\\d{2}-\\d{2}$").matches(target.trim())) "Target date: enter a date such as ${showDate(today())}, or leave it empty." else null
        val first = errorSummary(listOf(specificError, metricError, targetError))
        when {
            first != null -> error = first
            else -> scope.launchSave({ busy = it }, { error = it }) {
                api.callOnce("add_goal", JSONObject().put("track_id", trackId).put("specific_goal", specific.trim())
                    .put("measurable_metric", metric.trim()).put("focus_area", focus.trim()).put("target_date", target.trim()), idem, { idem = it }, "the goal")
                onDone("Goal added.")
            }
        }
    }, onCancel = onCancel) {
        NoticeText(notice)
        SecondaryButton("Start from a template") { picking = true }
        Field("Specific objective", specific, { specific = it }, required = true, singleLine = false, minLines = 2, error = specificError)
        Field("Measurable criteria", metric, { metric = it }, required = true, singleLine = false, minLines = 2, error = metricError)
        Field("Focus area", focus, { focus = it }, hint = "optional")
        DateField("Target date", target, { target = it }, extra = EMPTY_FOR_NONE, error = targetError)
        ErrorText(error)
    }
}

/** The organisation's goal templates, searched by area and words as on the website, 50 at a time. */
@Composable
private fun GoalTemplatePicker(api: Api, onPick: (GoalTemplate) -> Unit, onCancel: () -> Unit) {
    var q by remember { mutableStateOf("") }
    var search by remember { mutableStateOf("") }
    var area by remember { mutableStateOf("") }
    var areas by remember { mutableStateOf<List<String>>(emptyList()) }
    val state = rememberLoaded(search, area) {
        val p = buildMap { if (search.isNotEmpty()) put("q", search); if (area.isNotEmpty()) put("category", area) }
        parseGoalTemplates(api.call("goal_templates", p))
    }
    androidx.compose.runtime.LaunchedEffect(state.data) { state.data?.categories?.takeIf { it.isNotEmpty() }?.let { areas = it } }
    AlertDialog(
        onDismissRequest = onCancel,
        title = { Text("Goal templates", modifier = Modifier.semantics { heading() }) },
        text = {
            Column(Modifier.verticalScroll(rememberScrollState())) {
                if (areas.isNotEmpty()) Choice("Area", area, listOf("" to "All areas") + areas.map { it to it }) { area = it }
                Field("Tool, task or keyword", q, { q = it })
                SecondaryButton("Search") { search = q.trim() }
                if (state.loading) Text("Loading templates…")
                ErrorText(state.error, takeFocus = false)
                state.data?.let { r ->
                    Announce(if (r.templates.isEmpty()) "No templates match." else "${r.templates.size}${if (r.more) " or more" else ""} templates.", key = r)
                    Heading("Matching templates (${r.templates.size}${if (r.more) "+" else ""})")
                    if (r.templates.isEmpty()) Text("No templates match. Try other words or another area.")
                    r.templates.forEach { t -> ListRow(listOf(t.specificGoal, t.measurableMetric, t.category), action = "use this template", onClick = { onPick(t) }) }
                    if (r.more) Text("Showing the first 50 matches. Add words or choose an area to narrow them.")
                }
            }
        },
        confirmButton = { TextButton(onClick = onCancel) { Text("Back to the goal") } },
    )
}

@Composable
internal fun ProgressDialog(api: Api, g: Goal, onDone: (String) -> Unit, onCancel: () -> Unit) {
    val oldStatus = g.status
    val oldPct = g.progressPct
    var status by rememberSaveable { mutableStateOf(oldStatus) }
    var pct by rememberSaveable { mutableStateOf(oldPct.toString()) }
    var pctEntered by rememberSaveable { mutableStateOf(false) }
    var note by rememberSaveable { mutableStateOf("") }
    var error by remember { mutableStateOf<String?>(null) }
    var pctError by remember { mutableStateOf<String?>(null) }
    var busy by remember { mutableStateOf(false) }
    val idem = rememberSaveable { UUID.randomUUID().toString() }
    val scope = rememberCoroutineScope()
    AlertDialog(
        // 4.29.0: not closed while saving (Back or a tap outside), so the entry is never left half-sent.
        onDismissRequest = { if (!busy) onCancel() },
        title = { Text("Progress: " + g.specificGoal, modifier = Modifier.semantics { heading() }) },
        text = {
            Column(Modifier.verticalScroll(rememberScrollState())) {
                Choice("Status", status, listOf("Not Started", "In Progress", "Achieved").map { it to it }) { status = it; if (it == "Achieved") pct = "100" }
                Field("Percent done", pct, { pct = it.filter { c -> c.isDigit() }.take(3); pctEntered = true }, hint = "0 to 100", keyboard = KeyboardType.Number, error = pctError)
                Field("Note", note, { note = it }, hint = "optional", singleLine = false, minLines = 2)
                ErrorText(error)
            }
        },
        confirmButton = {
            TextButton(enabled = !busy, onClick = {
                val p = pct.toIntOrNull()
                pctError = if (p == null || p !in 0..100) "Enter the percent done as a whole number from 0 to 100." else null
                if (p == null || pctError != null) { error = pctError; return@TextButton }
                scope.launchSave({ busy = it }, { error = it }) {
                    val b = JSONObject().put("id", g.id).put("status", status).put("progress_pct", p).put("note", note.trim()).put("idem_key", idem)
                    // Reopening at 100 only when the person typed 100 themselves (the server asks otherwise).
                    if (oldStatus == "Achieved" && status != "Achieved" && p == 100 && pctEntered) b.put("reopen_confirmed", 1)
                    val recordedAt = SimpleDateFormat("yyyy-MM-dd'T'HH:mm:ssXXX", Locale.US).format(Date())
                    val s = saveOrQueue(api, "update_goal", b, "Goal progress: " + g.specificGoal.take(40), "Progress recorded.") { q ->
                        // Kept offline: what the goal said when this was written, so it never undoes newer progress.
                        q.put("expected_status", oldStatus).put("expected_pct", oldPct.toString()).put("recorded_at", recordedAt)
                    }
                    onDone(s.reply?.str("message") ?: s.message)
                }
            }) { Text(if (busy) "Saving…" else "Save") }
        },
        dismissButton = { TextButton(enabled = !busy, onClick = onCancel) { Text("Cancel") } },
    )
}

@Composable
private fun ExpenseDialog(api: Api, trackId: Int, onDone: (String) -> Unit, onCancel: () -> Unit) {
    var date by rememberSaveable { mutableStateOf(today()) }
    var description by rememberSaveable { mutableStateOf("") }
    var amount by rememberSaveable { mutableStateOf("") }
    var error by remember { mutableStateOf<String?>(null) }
    var dateError by remember { mutableStateOf<String?>(null) }
    var amountError by remember { mutableStateOf<String?>(null) }
    var descriptionError by remember { mutableStateOf<String?>(null) }
    var busy by remember { mutableStateOf(false) }
    var presses by remember { androidx.compose.runtime.mutableIntStateOf(0) }
    val idem = rememberSaveable { UUID.randomUUID().toString() }
    val scope = rememberCoroutineScope()
    // 4.45.0: the server's authorization problem with this expense, with the tick that logs it anyway (offered only
    // after a server named one it lets staff answer; withdrawn when the date changes), as the iPhone app.
    var authIssue by rememberSaveable { mutableStateOf<String?>(null) }
    var authAck by rememberSaveable { mutableStateOf(false) }
    AlertDialog(
        onDismissRequest = { if (!busy) onCancel() }, discardWhat = "this expense", busy = busy,
        title = { Text("Add an expense", modifier = Modifier.semantics { heading() }) },
        text = {
            Column(Modifier.verticalScroll(rememberScrollState())) {
                DateField("Date", date, { if (it != date) { authIssue = null; authAck = false }; date = it }, required = true, error = dateError)
                Field("What it was for", description, { description = it }, required = true, error = descriptionError)
                Field("Amount in dollars", amount, { amount = it }, hint = "such as 24.50", keyboard = KeyboardType.Decimal, error = amountError, required = true)
                ErrorText(error, focusKey = presses)
                authIssue?.let { issue ->
                    Text(issue)
                    Tick(LOG_ANYWAY_LABEL, authAck) { authAck = it }
                }
            }
        },
        confirmButton = {
            val dates = LocalTypedEntries.current
            TextButton(enabled = !busy, onClick = {
                presses++
                // 4.49.0: a comma only groups thousands ("1,250.00"), taken out before it is sent; "12,50" is refused (TypedNumber).
                val typed = amount.trim().removePrefix("$").trim()
                val a = plainNumber(typed) ?: typed
                descriptionError = if (description.isBlank()) "Say what the expense was for." else null
                dateError = if (!Regex("^\\d{4}-\\d{2}-\\d{2}$").matches(date.trim())) "Date: enter a date such as ${showDate(today())}." else null
                amountError = commaProblem(typed, "Amount in dollars") ?: if (!Regex("^\\d{1,7}(\\.\\d{1,2})?$").matches(a) || (a.toDoubleOrNull() ?: 0.0) <= 0) "Enter the amount in dollars, such as 24.50." else null
                // 4.43.0: a date box holding text it could not read is named first.
                errorSummary(listOf(dates.summary(), dateError, descriptionError, amountError))?.let { dates.showAll(); error = it; return@TextButton }
                scope.launchSave({ busy = it }, { error = it }) {
                    val b = JSONObject().put("track_id", trackId).put("date", date.trim()).put("description", description.trim()).put("amount", a).put("idem_key", idem)
                    // Only once the person ticked it, in answer to the server's authorization problem.
                    withAuthorizationAck(b, authIssue, authAck)
                    val saved = try { saveOrQueue(api, "add_expense", b, "Expense: $" + a + " " + description.trim().take(30), "Expense added.") }
                    catch (e: ApiException) {
                        val problem = authorizationIssue(e.message) ?: throw e
                        authIssue = problem; authAck = false
                        throw ApiException(logAnywayHelp(problem, "this expense", "Add"), e.status, e.network, e.reply)
                    }
                    onDone(saved.message)
                }
            }) { Text(if (busy) "Saving…" else "Add") }
        },
        dismissButton = { TextButton(enabled = !busy, onClick = onCancel) { Text("Cancel") } },
    )
}

/** The track fields the edit form sends, and the form's own defaults for each. */
internal val TRACK_FORM_KEYS = listOf("title", "service_type", "status", "report_cadence", "auth_number", "funding_agency", "authorized_hours",
    "hourly_rate", "mileage_rate", "start_date", "expiration_date", "billing_mode", "authorized_amount", "bundle_id", "rsa_category")

/**
 * 4.34.0: a new track's starting values from save_track's choices, as the website's form starts
 * them (track_edit.php): who pays and the rate from `defaults`, the RSA category the service type
 * starts with (`rsa_defaults`), and a mileage rate of 0.
 */
fun trackFormDefaults(f: JSONObject): Map<String, String> {
    val service = f.optJSONArray("service_types")?.optString(0) ?: ""
    val d = f.optJSONObject("defaults")
    return mapOf(
        "service_type" to service, "status" to "Active", "report_cadence" to "monthly", "mileage_rate" to "0",
        "billing_mode" to (d?.str("billing_mode") ?: "vr"), "hourly_rate" to (d?.str("hourly_rate") ?: ""),
        "rsa_category" to (f.optJSONObject("rsa_defaults")?.str(service) ?: ""),
    )
}

/** 4.34.0: the RSA category a service type starts with, or null when the server does not say (an older one). */
fun rsaDefaultFor(f: JSONObject, serviceType: String): String? = f.optJSONObject("rsa_defaults")?.str(serviceType)

/**
 * What the form opened with (4.29.0), with when the track was read (updated_at), kept across process
 * death: sent as orig and loaded_at, so the server refuses a save over someone else's newer change.
 */
private fun trackOpened(f: JSONObject): JSONObject {
    val t = f.optJSONObject("track")
    val defaults = if (t == null) trackFormDefaults(f) else mapOf("billing_mode" to "vr")
    return JSONObject().also { o ->
        TRACK_FORM_KEYS.forEach { k -> o.put(k, t?.let { tr -> if (k == "bundle_id") tr.optInt(k).takeIf { it > 0 }?.toString() else tr.str(k) } ?: defaults[k] ?: "") }
        t?.str("updated_at")?.let { o.put("updated_at", it) }
    }
}

/** The track's details (title, status, authorization, rates, dates, report schedule), as on the website. */
@Composable
fun TrackEditScreen(api: Api, nav: NavHostController, clientId: Int, trackId: Int, amendRequest: Int = 0, reasonPrefill: String = "", authId: Int = 0) {
    // 4.38.0 (T6): a new track started from an authorization email: the server's prefill and heading,
    // taken once from the holder and then kept across rotation and process death with the form.
    var authJson by rememberSaveable(authId) { mutableStateOf(if (authId > 0 && trackId == 0) AuthPrefill.take(authId) ?: "" else "") }
    val auth = remember(authJson) { try { if (authJson.isEmpty()) null else JSONObject(authJson) } catch (e: Exception) { null } }
    val state = rememberLoaded(trackId) {
        api.call("save_track", if (trackId > 0) mapOf("id" to trackId.toString()) else mapOf("client_id" to clientId.toString()))
    }
    Show(state, "the track form") { f ->
        // 4.45.0: what was changed here and not saved is kept on this phone (only the changed fields, each with what
        // it was), and put back when the form opens again, as the iPhone app. Not over an authorization email's prefill.
        val draft = rememberDraft(api, trackDraftKey(trackId, clientId), use = auth == null)
        val restore = remember(draft) { trackDraftRestore(draft.initial, trackOpened(f).let { o -> TRACK_FORM_KEYS.associateWith { k -> o.optString(k) } }) }
        val values = rememberSaveable(trackId) {
            val filled = prefillToTrackForm(auth?.optJSONObject("prefill"))
            mutableStateOf(trackOpened(f).let { o -> TRACK_FORM_KEYS.map { it to (filled[it] ?: restore.first[it] ?: o.optString(it)) } })
        }
        val map = values.value.toMap()
        fun v(k: String) = map[k] ?: ""
        fun set(k: String, x: String) { values.value = (map + (k to x)).toList() }
        // 4.37.0 (S13): an approved amendment starts with the website's reason.
        var reason by rememberSaveable { mutableStateOf(restore.first["amendment_reason"] ?: reasonPrefill) }
        // 4.29.0: what the form opened with, sent as orig and loaded_at (see trackOpened).
        var baseJson by rememberSaveable(trackId) { mutableStateOf(trackOpened(f).toString()) }
        val base = remember(baseJson) { try { JSONObject(baseJson) } catch (e: Exception) { JSONObject() } }
        var conflict by rememberSaveable { mutableStateOf(false) }
        var reloading by remember { mutableStateOf(false) }
        // Restored changes are said; when someone else has since changed one of those fields it is named, as an error to check.
        var notice by remember { mutableStateOf<String?>(if (restore.first.isNotEmpty() && restore.second.isEmpty()) TRACK_RESTORED else null) }
        // 4.28.0: a new track is added once even when a reply was lost (see sendOnce).
        var newKey by rememberSaveable { mutableStateOf("") }
        var error by remember { mutableStateOf<String?>(if (restore.first.isNotEmpty() && restore.second.isNotEmpty()) trackRestoredMessage(restore.second) else null) }
        val edits = LocalFormEdits.current
        LaunchedEffect(Unit) { if (restore.first.isNotEmpty()) edits?.dirty = true }
        var fieldErrors by remember { mutableStateOf<Map<String, String>>(emptyMap()) }
        var busy by remember { mutableStateOf(false) }
        val scope = rememberCoroutineScope()
        val cadences = f.optJSONArray("cadences").objects().map { it.optString("value") to it.optString("label") }
        val draftFields = trackDraftFields(map, TRACK_FORM_KEYS.associateWith { base.optString(it) }, reason, reasonPrefill)
        draft.Keep(draftFields, changed = draftFields.isNotEmpty())
        DiscardDraftOnBack(draft, "what you typed in the track's details", busy)
        // Read again after a conflict: what was changed here stays; everything else takes the saved values.
        LaunchedEffect(f) {
            if (!reloading) return@LaunchedEffect
            reloading = false
            val now = trackOpened(f)
            values.value = mergeReloadedMap(map, TRACK_FORM_KEYS.associateWith { base.optString(it) }, TRACK_FORM_KEYS.associateWith { now.optString(it) })
                .filterKeys { it in TRACK_FORM_KEYS }.let { m -> TRACK_FORM_KEYS.map { it to (m[it] ?: "") } }
            baseJson = now.toString()
            conflict = false; error = null
            notice = "Read again. The other changes are now shown, and what you changed here is kept. Check the form, then save again."
        }
        // A reload that failed leaves Reload usable again.
        LaunchedEffect(state.loading, state.error) { if (reloading && !state.loading && state.error != null) reloading = false }
        Page {
            Heading(if (trackId > 0) "Edit the track" else auth?.str("heading") ?: ("New track for " + f.optString("client_name")), large = true)
            NoticeText(notice)
            val modes = f.optJSONArray("billing_modes").objects().map { it.optString("value") to it.optString("label") }
            val mode = v("billing_mode").ifEmpty { "vr" }
            val isVr = mode == "vr"
            Field("Title", v("title"), { set("title", it) }, error = fieldErrors["title"], required = true)
            Choice("Service type", v("service_type"), f.optJSONArray("service_types").let { a -> List(a?.length() ?: 0) { a!!.optString(it) } }.map { it to it }, error = fieldErrors["service_type"], required = true) { st ->
                // 4.34.0: the RSA category moves with the service type, as on the website.
                values.value = (map + ("service_type" to st) + ("rsa_category" to (rsaDefaultFor(f, st) ?: ""))).toList()
            }
            val rsa = f.optJSONArray("rsa_categories").strings()
            val bundles = f.optJSONArray("bundles").objects()
            if (bundles.isNotEmpty()) Choice("Service bundle", v("bundle_id"), listOf("" to "No bundle: single RSA category") + bundles.map { it.optInt("id").toString() to it.optString("name") }, error = fieldErrors["bundle_id"]) { set("bundle_id", it) }
            // 4.45.0: the chosen bundle's categories are shown (and when it is no longer offered); the single
            // category is chosen only when there is no bundle, as the website and the iPhone app.
            val chosenBundle = bundles.firstOrNull { it.optInt("id").toString() == v("bundle_id") && it.optInt("id") > 0 }
            if (chosenBundle != null) {
                val cats = chosenBundle.optJSONArray("categories").strings()
                if (cats.isNotEmpty()) Text(chosenBundle.optString("name") + ": " + cats.joinToString(", "))
                if (chosenBundle.has("available") && !chosenBundle.optBoolean("available", true)) Text(BUNDLE_NOT_OFFERED)
            } else if (rsa.isNotEmpty()) Choice(if (bundles.isNotEmpty()) "Single RSA service category" else "RSA service category", v("rsa_category"), listOf("" to "The service type's usual category") + rsa.map { it to it }, error = fieldErrors["rsa_category"]) { set("rsa_category", it) }
            Choice("Status", v("status"), f.optJSONArray("statuses").let { a -> List(a?.length() ?: 0) { a!!.optString(it) } }.map { it to it }, error = fieldErrors["status"]) { set("status", it) }
            Choice("Automatic progress reports", v("report_cadence"), cadences, error = fieldErrors["report_cadence"]) { set("report_cadence", it) }
            // 4.34.0: who pays, as the website's form; Private pay starts at the personal rate.
            if (modes.isNotEmpty()) Choice("Who pays", mode, modes, error = fieldErrors["billing_mode"], required = true) { m ->
                var next = map + ("billing_mode" to m)
                if (m == "private" && v("hourly_rate").isBlank()) f.str("private_rate")?.let { next = next + ("hourly_rate" to it) }
                values.value = next.toList()
            }
            Heading("Authorization")
            Field("Authorization number", v("auth_number"), { set("auth_number", it) }, error = fieldErrors["auth_number"], required = isVr)
            Field("Funding agency", v("funding_agency"), { set("funding_agency", it) }, error = fieldErrors["funding_agency"], required = isVr)
            Field("Authorized hours", v("authorized_hours"), { set("authorized_hours", it) }, keyboard = KeyboardType.Decimal, error = fieldErrors["authorized_hours"], required = isVr)
            if (modes.isNotEmpty() && isVr) Field("Authorized dollar amount", v("authorized_amount"), { set("authorized_amount", it) }, hint = "optional, such as 4,500",
                keyboard = KeyboardType.Decimal, error = fieldErrors["authorized_amount"])
            if (mode != "none") Field("Hourly billing rate in dollars", v("hourly_rate"), { set("hourly_rate", it) }, keyboard = KeyboardType.Decimal, error = fieldErrors["hourly_rate"], required = true)
            Field("Mileage rate in dollars a mile", v("mileage_rate"), { set("mileage_rate", it) }, hint = "0 when travel is not billable", keyboard = KeyboardType.Decimal, error = fieldErrors["mileage_rate"])
            DateField("Start date", v("start_date"), { set("start_date", it) }, extra = EMPTY_FOR_NONE, error = fieldErrors["start_date"])
            DateField("End date", v("expiration_date"), { set("expiration_date", it) }, extra = EMPTY_FOR_NONE, error = fieldErrors["expiration_date"])
            // 4.45.0: what a new rate does is said with the reason (in its label: no stop of its own), as the iPhone app.
            if (trackId > 0) Field("Why it changed", reason, { reason = it }, hint = "kept as the amendment reason, optional. $NEW_RATE_HELP", error = fieldErrors["amendment_reason"])
            ErrorText(error)
            if (conflict) SecondaryButton("Reload, keeping my changes") { if (!reloading) { reloading = true; notice = null; state.reload() } }
            PrimaryButton("Save", busy = busy, missing = stillNeeded(missingNames("Title" to v("title").isBlank()))) {
                if (busy) return@PrimaryButton
                notice = null
                // 4.45.0: the numbers are checked here against the server's limits, each problem on its field (as the iPhone app).
                val (numbers, badNumbers) = trackNumbers(v("authorized_hours"), if (mode == "none") "0" else v("hourly_rate"), if (isVr) v("authorized_amount") else "", v("mileage_rate"))
                if (badNumbers.isNotEmpty()) { fieldErrors = badNumbers; error = errorSummary(badNumbers.values); return@PrimaryButton }
                scope.launchSave({ busy = it }, { error = it }) {
                    fieldErrors = emptyMap()
                    val b = JSONObject()
                    TRACK_FORM_KEYS.forEach { k -> b.put(k, numbers[k] ?: v(k).trim()) }
                    b.put("bundle_id", v("bundle_id").toIntOrNull() ?: 0)
                    // An older server sends no billing modes: who pays and the dollar amount are left as they are.
                    if (f.optJSONArray("billing_modes") == null) { b.remove("billing_mode"); b.remove("authorized_amount") }
                    else if (v("billing_mode") != "vr") b.put("authorized_amount", "")
                    if (v("billing_mode") == "none") b.put("hourly_rate", "0")
                    // Blank: the server gives the service type's usual category.
                    if (v("rsa_category").isEmpty()) b.remove("rsa_category")
                    if (trackId > 0) {
                        b.put("orig", openedValues(b, base))
                        base.str("updated_at")?.let { b.put("loaded_at", it) }
                        b.put("id", trackId).put("amendment_reason", reason.trim())
                        if (amendRequest > 0) b.put("amend_request", amendRequest)
                    } else {
                        b.put("client_id", clientId)
                        // 4.38.0 (T6): the email it came from, marked "Track created" by the server.
                        if (auth != null && authId > 0) b.put("incoming_auth", authId)
                    }
                    try {
                        // 4.45.0: the draft goes with the save itself, in the scope that outlives this screen (Saving.kt, finishTogether);
                        // a new track's retry key is kept with its draft, so the same track saved again later is added once.
                        val saved = api.writeAndSettle("Training track: " + v("title").trim().take(40), said = { it.optString("message").ifEmpty { "Track saved." } }, settled = { draft.clear() }) {
                            if (trackId > 0) api.call("save_track", body = b)
                            else api.callOnce("save_track", b, newKey.ifEmpty { draft.retryKey }, { newKey = it; draft.keepRetryKey(it) }, "the new track")
                        }
                        Flash.pending = saved.optString("message").ifEmpty { "Track saved." }
                        if (auth != null) authJson = ""
                        nav.popBackStack()
                    } catch (e: ApiException) {
                        // Someone else saved it since it was opened (4.29.0): the message names what changed; Reload is offered.
                        if (e.status == 409 && e.reply?.optBoolean("conflict") == true) {
                            conflict = true
                            val changed = e.reply.optJSONArray("changed").strings()
                            error = (e.message ?: "Someone else changed this track since you opened it.") +
                                (if (changed.isNotEmpty() && changed.none { (e.message ?: "").contains(it) }) " Changed: " + changed.joinToString(", ") + "." else "") +
                                " Press Reload, keeping my changes, to see them."
                            return@launchSave
                        }
                        // Field errors come back by name: each on its field, and all of them in the summary.
                        val errs = e.reply?.optJSONObject("errors")
                        fieldErrors = errs?.keys()?.asSequence()?.associateWith { errs.optString(it) } ?: emptyMap()
                        error = errorSummary(fieldErrors.values) ?: e.message
                    }
                }
            }
        }
    }
}
