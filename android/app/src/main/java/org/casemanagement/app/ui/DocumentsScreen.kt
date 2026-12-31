package org.casemanagement.app.ui

import android.content.Intent
import android.webkit.MimeTypeMap
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.core.content.FileProvider
import kotlinx.coroutines.launch
import org.casemanagement.app.Api
import org.casemanagement.app.ApiException
import org.casemanagement.app.DocumentItem
import org.casemanagement.app.HomeworkItem
import org.casemanagement.app.parseDocuments
import org.casemanagement.app.parseHomework
import org.casemanagement.app.parseTracks
import org.casemanagement.app.sharedWords
import org.casemanagement.app.str
import org.json.JSONObject

/**
 * A client's documents (opened in another app) and homework (complete it, or assign new).
 * 4.45.0: and the client's practice quizzes, after the homework ([nav] opens one).
 */
@Composable
fun DocumentsScreen(api: Api, clientId: Int, nav: androidx.navigation.NavHostController? = null) {
    val context = LocalContext.current
    val state = rememberLoaded(clientId) {
        api.learn425(clientId)
        val docs = parseDocuments(api.call("documents", mapOf("client_id" to clientId.toString())))
        val hw = parseHomework(api.call("homework", mapOf("client_id" to clientId.toString())).also { HomeworkTracks.note(it) })
        docs to hw
    }
    var notice by remember { mutableStateOf<String?>(null) }
    var error by remember { mutableStateOf<String?>(null) }
    var busy by remember { mutableStateOf(false) }
    var completing by remember { mutableStateOf<HomeworkItem?>(null) }
    // 4.35.0: an assigned item's choices (complete it or edit it), and the one being edited (kept across rotation).
    var hwChosen by remember { mutableStateOf<HomeworkItem?>(null) }
    var editingId by rememberSaveable { androidx.compose.runtime.mutableIntStateOf(0) }
    var assigning by rememberSaveable { mutableStateOf(false) }
    var uploading by rememberSaveable { mutableStateOf(false) }
    var chosen by remember { mutableStateOf<DocumentItem?>(null) }
    // 4.37.0 (S16): the document being moved to the trash, by its number.
    var trashingId by rememberSaveable { androidx.compose.runtime.mutableIntStateOf(0) }
    var trashPresses by remember { androidx.compose.runtime.mutableIntStateOf(0) }
    val scope = rememberCoroutineScope()
    fun share(d: DocumentItem, with: String, on: Boolean) {
        chosen = null; error = null; notice = null
        scope.launch {
            try {
                api.call("share_document", body = JSONObject().put("client_id", clientId).put("document_id", d.id).put("with", with).put("on", on))
                val title = d.title
                notice = when {
                    with == "portal" && on -> "$title is shared with the client. It shows in their portal."
                    with == "portal" -> "$title is no longer shared with the client."
                    on -> "$title is shared with the counselor. It shows in the counselor portal."
                    else -> "$title is no longer shared with the counselor."
                }
                state.reload()
            } catch (e: ApiException) { error = e.message }
        }
    }
    Show(state, "documents and homework") { (docs, hw) ->
        Page {
            NoticeText(notice)
            ErrorText(error, focusKey = trashPresses)
            Heading("Documents (${docs.size})")
            if (api.can("clients")) SecondaryButton("Upload a document") { uploading = true }
            if (docs.isEmpty()) Text("No documents.")
            docs.forEach { d ->
                ListRow(listOf(d.title, d.category + ", " + whenText(d.createdAt), sharedWords(d)),
                    action = if (api.server425 == true) "open it or share it" else "open it", onClick = {
                        // Sharing needs a 4.25.0 server; on an older one the row opens the document as before.
                        if (api.server425 == true) chosen = d
                        else if (!busy) {
                            error = null; busy = true
                            scope.launch { try { openDocument(api, context, d.id)?.let { error = it } } catch (e: ApiException) { error = e.message } finally { busy = false } }
                        }
                    })
                // 4.37.0 (S16): its own visible button, outside the row.
                if (d.canDelete && api.can("clients")) SecondaryButton(deleteButtonLabel(d.title)) { trashingId = d.id }
            }
            val queued = api.ownQueued().filter { it.optString("action") == "complete_homework" }.map { try { JSONObject(it.optString("body")).optInt("id") } catch (e: Exception) { 0 } }.toSet()
            Heading("Homework (${hw.size})")
            if (hw.isEmpty()) Text("No homework.")
            val practice = nav != null && caseworkOffered(api) && api.can("clients")
            hw.forEach { h ->
                val waiting = h.id in queued
                val status = if (waiting) "Completed, waiting to send" else h.status
                // 4.45.0: the day the client reported it done (it stays Assigned until staff verify), and a
                // completed item can still be edited, as in the iPhone app.
                val open = h.status == "Assigned" && !waiting
                ListRow(listOf(h.title, listOfNotNull(status, clientReportText(h.status, h.clientReportedAt), h.dueDate?.let { "due " + dayText(it) }, h.trackTitle).joinToString(", "), h.instructions ?: ""),
                    action = homeworkRowAction(api.can("clients"), open),
                    onClick = when {
                        open -> ({ if (api.can("clients")) hwChosen = h else completing = h })
                        api.can("clients") && !waiting -> ({ editingId = h.id })
                        else -> null
                    })
                // 4.49.0: what the client reported on this assignment, and staff feedback on it.
                if (practice) SecondaryButton(org.casemanagement.app.CaseworkWords.practiceFor(h.title)) { nav?.navigate("practice/$clientId/${h.id}") }
            }
            if (practice) ListRow(listOf(org.casemanagement.app.CaseworkWords.PRACTICE_ALL), action = "open it", onClick = { nav?.navigate("practice/$clientId/0") })
            if (api.can("clients")) SecondaryButton("Assign homework") { assigning = true }
            // 4.45.0: practice quizzes on every track of the client, where the homework is (ClientQuizzes.kt).
            if (nav != null) PracticeQuizzesSection(api, nav, clientId)
        }
    }
    completing?.let { h ->
        Confirm("Mark “${h.title}” completed?", "It disappears from the client portal.", "Mark completed", {
            scope.launch {
                try { notice = saveOrQueue(api, "complete_homework", JSONObject().put("id", h.id), "Homework done: " + h.title.take(40), "Homework marked completed.").message; state.reload() }
                catch (e: ApiException) { error = e.message }
            }
        }, { completing = null })
    }
    hwChosen?.let { h ->
        AlertDialog(
            onDismissRequest = { hwChosen = null },
            title = { Text(h.title, modifier = Modifier.semantics { heading() }) },
            text = {
                Column {
                    TextButton(onClick = { hwChosen = null; completing = h }) { Text("Mark it completed") }
                    TextButton(onClick = { hwChosen = null; editingId = h.id }) { Text("Edit homework: ${h.title}") }
                }
            },
            confirmButton = { TextButton(onClick = { hwChosen = null }) { Text("Close") } },
        )
    }
    state.data?.second?.firstOrNull { editingId != 0 && it.id == editingId }?.let { h ->
        androidx.compose.runtime.key(org.casemanagement.app.dialogKey("homework-edit", editingId)) {
            EditHomeworkDialog(api, clientId, h, onDone = { m -> editingId = 0; notice = m; state.reload() }, onCancel = { editingId = 0 })
        }
    }
    chosen?.let { d ->
        val portal = d.portalShared
        val counselor = d.counselorShared
        // A Resource, or a file the client sent, is always in their portal.
        val portalFixed = d.portalFixed
        AlertDialog(
            onDismissRequest = { chosen = null },
            title = { Text(d.title, modifier = Modifier.semantics { heading() }) },
            text = {
                Column {
                    Text(sharedWords(d) + ".")
                    TextButton(onClick = {
                        chosen = null
                        if (busy) return@TextButton
                        error = null; busy = true
                        scope.launch {
                            try { openDocument(api, context, d.id)?.let { error = it } } catch (e: ApiException) { error = e.message } finally { busy = false }
                        }
                    }) { Text("Open it") }
                    if (api.can("clients")) {
                        if (!portalFixed) TextButton(onClick = { share(d, "portal", !portal) }) { Text(if (portal) "Stop sharing with the client" else "Share with the client") }
                        TextButton(onClick = { share(d, "counselor", !counselor) }) { Text(if (counselor) "Stop sharing with the counselor" else "Share with the counselor") }
                    }
                }
            },
            confirmButton = { TextButton(onClick = { chosen = null }) { Text("Close") } },
        )
    }
    state.data?.first?.firstOrNull { trashingId != 0 && it.id == trashingId }?.let { d ->
        Confirm(trashConfirmTitle(d.title), DOCUMENT_TRASH_TEXT, "Move to trash", {
            error = null; notice = null
            scope.launch {
                try { notice = api.call("delete_document", body = JSONObject().put("id", d.id)).optString("message").ifEmpty { "Document moved to the trash — an administrator can restore it for 30 days." }; state.reload() }
                catch (e: ApiException) { trashPresses++; error = e.message }
            }
        }, { trashingId = 0 }, no = "Keep it")
    }
        if (uploading) UploadDocumentDialog(api, clientId, onDone = { m -> uploading = false; notice = m; state.reload() }, onCancel = { uploading = false })
    if (assigning) AssignHomeworkDialog(api, clientId, onDone = { m -> assigning = false; notice = m; state.reload() }, onCancel = { assigning = false })
}

/**
 * Downloads a client's document and opens it in another app (through the app's FileProvider).
 * Returns why it could not be opened, or null.
 */
suspend fun openDocument(api: Api, context: android.content.Context, id: Int): String? = openDownloaded(context, api.download(id, api.docsFolder))

/**
 * Offers a downloaded file ([f], in the app's own temporary folder) to another app to open.
 * 4.49.0: a file a website page sent is offered the very same way as a client's document.
 * Returns why it could not be opened, or null.
 */
fun openDownloaded(context: android.content.Context, f: java.io.File): String? {
    val uri = try { FileProvider.getUriForFile(context, context.packageName + ".files", f) } catch (e: IllegalArgumentException) { return "The file could not be offered to another app." }
    val type = MimeTypeMap.getSingleton().getMimeTypeFromExtension(f.extension.lowercase()) ?: "application/octet-stream"
    val i = Intent(Intent.ACTION_VIEW).setDataAndType(uri, type).addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
    return if (!openLink(context, Intent.createChooser(i, "Open with"))) "No app on this phone can open this kind of file." else null
}

/**
 * 4.49.0: [draft]: a homework draft from a note of track [draftTrack] ("Draft homework from this note" on the
 * track screen): the form opens for that track with the title, the instructions and the due date filled from it,
 * and says where they came from. Nothing is saved until Assign, as before.
 */
@Composable
internal fun AssignHomeworkDialog(api: Api, clientId: Int, onDone: (String) -> Unit, onCancel: () -> Unit, draft: org.casemanagement.app.HomeworkDraft? = null, draftTrack: Int = 0) {
    val tracks = rememberLoaded(clientId) { parseTracks(api.call("tracks")).filter { it.clientId == clientId } }
    var track by rememberSaveable { mutableStateOf(if (draft != null && draftTrack > 0) draftTrack.toString() else "") }
    var title by rememberSaveable { mutableStateOf(draft?.title ?: "") }
    var instructions by rememberSaveable { mutableStateOf(draft?.instructions ?: "") }
    var due by rememberSaveable { mutableStateOf(draft?.dueDate ?: "") }
    // Said once as the form opens: the server's sentence about the draft, then its warning when it has one.
    Announce(draft?.said?.ifBlank { null }, key = draft)
    var idem by rememberSaveable { mutableStateOf("") }
    var error by remember { mutableStateOf<String?>(null) }
    var dueError by remember { mutableStateOf<String?>(null) }
    var trackError by remember { mutableStateOf<String?>(null) }
    var titleError by remember { mutableStateOf<String?>(null) }
    var busy by remember { mutableStateOf(false) }
    var presses by remember { androidx.compose.runtime.mutableIntStateOf(0) }
    val scope = rememberCoroutineScope()
    AlertDialog(
        onDismissRequest = onCancel,
        title = { Text("Assign homework", modifier = Modifier.semantics { heading() }) },
        text = {
            Column(Modifier.verticalScroll(rememberScrollState())) {
                val list = tracks.data ?: emptyList()
                if (draft != null && draft.said.isNotBlank()) {
                    Heading(org.casemanagement.app.CaseworkWords.AI_DRAFT)
                    if (draft.message.isNotBlank()) Text(draft.message)
                    draft.warning?.let { Text(it) }
                }
                if (!tracks.loading && list.isEmpty()) Text("This client has no active training track, so homework cannot be assigned yet.")
                if (list.isNotEmpty()) Choice("Training track", track, listOf("" to "Choose a track") + list.map { it.id.toString() to it.title }, error = trackError, required = true) { track = it }
                Field("Title", title, { title = it }, required = true, error = titleError)
                Field("Instructions", instructions, { instructions = it }, hint = "optional", singleLine = false, minLines = 3)
                // 4.45.0: the AI draft the iPhone app and the website offer here (at_ai_draft, kind homework); staff edit it before assigning.
                HomeworkAiDraft(api, track, title, instructions, 0, busy) { key, text -> if (key == "title") title = text else instructions = text }
                DateField("Due date", due, { due = it }, extra = EMPTY_FOR_NONE, range = DateRange.years(2000, currentYear() + 5), error = dueError)
                ErrorText(error, focusKey = presses)
            }
        },
        confirmButton = {
            val dates = LocalTypedEntries.current
            TextButton(enabled = !busy && (tracks.data ?: emptyList()).isNotEmpty(), onClick = {
                if (busy) return@TextButton
                presses++
                // 4.30.0: every problem at once, each on its field and all in the summary.
                trackError = if (track.isEmpty()) "Choose a training track." else null
                titleError = if (title.isBlank()) "Give the homework a title." else null
                dueError = if (due.isNotBlank() && !realDate(due)) "Due date: must be from 2000 to ${currentYear() + 5}." else null
                // 4.43.0: a date box holding text it could not read is named first.
                errorSummary(listOf(dates.summary(), trackError, titleError, dueError))?.let { dates.showAll(); error = it; return@TextButton }
                scope.launchSave({ busy = it }, { error = it }) {
                    // 4.28.0: a retry after a lost reply assigns it once (see sendOnce).
                    api.callOnce("assign_homework", JSONObject().put("track_id", track.toInt()).put("title", title.trim()).put("instructions", instructions.trim()).put("due_date", due.trim()),
                        idem, { idem = it }, "the homework")
                    onDone("Homework assigned. It shows in the client portal.")
                }
            }) { Text(if (busy) "Saving…" else "Assign") }
        },
        dismissButton = { TextButton(onClick = onCancel) { Text("Cancel") } },
    )
}

/**
 * 4.35.0: edit an assigned homework item (title, instructions, due date), as the website and the
 * iPhone app (at_homework_update with its edit token). Changing the title or instructions clears
 * the client's report that it is done, and the Save question says so.
 */
@Composable
private fun EditHomeworkDialog(api: Api, clientId: Int, h: HomeworkItem, onDone: (String) -> Unit, onCancel: () -> Unit) {
    var title by rememberSaveable { mutableStateOf(h.title) }
    var instructions by rememberSaveable { mutableStateOf(h.instructions ?: "") }
    var due by rememberSaveable { mutableStateOf(h.dueDate?.take(10) ?: "") }
    // The version the form was filled from (replaced by Reload).
    var token by rememberSaveable { mutableStateOf(h.editToken ?: "") }
    var baseTitle by rememberSaveable { mutableStateOf(h.title) }
    var baseInstructions by rememberSaveable { mutableStateOf(h.instructions ?: "") }
    var reported by rememberSaveable { mutableStateOf(h.clientReportedAt != null) }
    var kept by rememberSaveable { mutableStateOf<String?>(null) }
    var stale by remember { mutableStateOf(false) }
    var titleError by remember { mutableStateOf<String?>(null) }
    var dueError by remember { mutableStateOf<String?>(null) }
    var error by remember { mutableStateOf<String?>(null) }
    var asking by remember { mutableStateOf(false) }
    var busy by remember { mutableStateOf(false) }
    var presses by remember { androidx.compose.runtime.mutableIntStateOf(0) }
    val scope = rememberCoroutineScope()
    val textChanged = title.trim() != baseTitle.trim() || instructions.trim() != baseInstructions.trim()
    FormDialog("Edit homework: ${h.title}", "Save", busy, onSave = {
        if (busy) return@FormDialog
        presses++
        titleError = if (title.isBlank()) "Title: give the homework a title." else null
        dueError = if (due.isNotBlank() && !realDate(due)) "Use a valid due date with a four-digit year from 2000 to ${currentYear() + 5}." else null
        error = errorSummary(listOf(titleError, dueError))
        if (error == null) asking = true
    }, onCancel = onCancel) {
        if (reported) Text("The client reported this done. Changing the title or instructions clears that report; changing only the due date keeps it.")
        Field("Title", title, { title = it }, required = true, error = titleError)
        Field("Instructions", instructions, { instructions = it }, hint = "optional", singleLine = false, minLines = 3)
        HomeworkAiDraft(api, HomeworkTracks.of(h.id), title, instructions, h.id, busy) { key, text -> if (key == "title") title = text else instructions = text }
        DateField("Due date", due, { due = it }, extra = EMPTY_FOR_NONE, range = DateRange.years(2000, currentYear() + 5), error = dueError)
        ErrorText(error, focusKey = presses)
        if (stale) SecondaryButton(if (busy) "Reloading…" else "Reload") {
            if (busy) return@SecondaryButton
            busy = true
            scope.launch {
                try {
                    val fresh = parseHomework(api.call("homework", mapOf("client_id" to clientId.toString()))).firstOrNull { it.id == h.id }
                        ?: throw ApiException("This assignment is no longer listed for the client.")
                    kept = listOfNotNull("Title: " + title.trim(), instructions.trim().takeIf { it.isNotEmpty() }?.let { "Instructions: $it" },
                        due.trim().takeIf { it.isNotEmpty() }?.let { "Due date: $it" }).joinToString("\n")
                    title = fresh.title; instructions = fresh.instructions ?: ""; due = fresh.dueDate?.take(10) ?: ""
                    token = fresh.editToken ?: ""; baseTitle = fresh.title; baseInstructions = fresh.instructions ?: ""; reported = fresh.clientReportedAt != null
                    stale = false; error = null
                } catch (e: ApiException) { presses++; error = e.message } finally { busy = false }
            }
        }
        kept?.let { k ->
            Heading("Your text, not saved")
            androidx.compose.foundation.text.selection.SelectionContainer { Text(k) }
        }
    }
    if (asking) Confirm(homeworkEditConfirm(h.title, reported, textChanged), "It shows in the client portal as changed.", "Save the changes", {
        scope.launchSave({ busy = it }, { }) {
            try {
                api.call("at_homework_update", body = homeworkEditBody(h.id, title, instructions, due, token))
                onDone("Homework updated.")
            } catch (e: ApiException) {
                presses++
                when (homeworkEditErrorField(e.message)) {
                    "title" -> titleError = e.message
                    "due" -> dueError = e.message
                    "reload" -> stale = true
                }
                error = e.message
            }
        }
    }, { asking = false })
}

/**
 * 4.45.0: "Work on this with AI" on assigning and editing homework, as the iPhone app's panel:
 * the field to draft (instructions or title), what the AI should do, the draft to review and
 * edit, then "Use this draft" and a way back to the person's own text. Nothing is saved or sent
 * to the client by drafting. Shown only where the server offers AI drafts.
 */
@Composable
private fun HomeworkAiDraft(api: Api, trackId: String, title: String, instructions: String, recordId: Int, formBusy: Boolean, apply: (String, String) -> Unit) {
    if (!api.aiHas("draft")) return
    var field by rememberSaveable { mutableStateOf("instructions") }
    var instruction by rememberSaveable { mutableStateOf("") }
    var draft by rememberSaveable { mutableStateOf("") }
    var draftField by rememberSaveable { mutableStateOf("") }
    var incomplete by rememberSaveable { mutableStateOf(false) }
    // Each field's own text from before a draft went in, and the draft last placed in it (see homeworkDraftKeeps).
    var previous by remember { mutableStateOf<Map<String, String>>(emptyMap()) }
    var applied by remember { mutableStateOf<Map<String, String>>(emptyMap()) }
    var busy by remember { mutableStateOf(false) }
    var error by remember { mutableStateOf<String?>(null) }
    var warning by remember { mutableStateOf<String?>(null) }
    val view = androidx.compose.ui.platform.LocalView.current
    val edits = LocalFormEdits.current
    val scope = rememberCoroutineScope()
    fun current(key: String) = if (key == "title") title else instructions
    Heading(HOMEWORK_AI_HEADING)
    Text(HOMEWORK_AI_HELP)
    Choice("Field to draft", field, HOMEWORK_AI_TARGETS) { field = it }
    Field("What should AI help with?", instruction, { instruction = it }, hint = "optional", singleLine = false)
    Announce(if (busy) AI_DRAFTING_WAIT else null, key = busy)
    SecondaryButton(if (busy) AI_DRAFTING_WAIT else "Draft with AI") {
        if (busy || formBusy) return@SecondaryButton
        val selected = field
        scope.launch {
            busy = true; error = null
            try {
                val res = api.call("at_ai_draft", body = homeworkDraftBody(selected, trackId, title, instructions, instruction, recordId))
                draft = res.optString("text"); draftField = selected; incomplete = flag(res, "truncated")
                // 4.49.0: a draft that still uses he or she comes with the server's warning: shown with it, said once with the result.
                warning = org.casemanagement.app.Casework.warning(res)
                announce(view, org.casemanagement.app.Casework.withWarning(if (incomplete) AT_DRAFT_READY_INCOMPLETE else AT_DRAFT_READY, res))
            } catch (e: ApiException) { error = e.message } finally { busy = false }
        }
    }
    ErrorText(error)
    if (draftField.isNotEmpty()) {
        val target = homeworkDraftTarget(draftField)
        if (incomplete) Text(AT_DRAFT_INCOMPLETE, modifier = Modifier.clearAndSetSemantics { })
        warning?.let { Text(it) }
        Field("AI draft for $target${if (incomplete) " (incomplete)" else ""}: review and edit", draft, { draft = it }, singleLine = false, minLines = 4)
        SecondaryButton("Use this draft for $target") {
            if (busy || formBusy) return@SecondaryButton
            val now = current(draftField)
            if (homeworkDraftKeeps(previous[draftField], applied[draftField], now)) previous = previous + (draftField to now)
            apply(draftField, draft); applied = applied + (draftField to draft); edits?.dirty = true
            announce(view, "Draft placed in $target.")
        }
        previous[draftField]?.let { original ->
            SecondaryButton("Restore previous $target text") {
                if (busy || formBusy) return@SecondaryButton
                apply(draftField, original); previous = previous - draftField; applied = applied - draftField
                announce(view, "Previous $target text restored.")
            }
        }
    }
}
