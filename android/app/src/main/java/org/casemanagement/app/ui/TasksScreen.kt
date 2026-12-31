package org.casemanagement.app.ui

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
import androidx.compose.runtime.key
import androidx.compose.ui.Modifier
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.navigation.NavHostController
import kotlinx.coroutines.launch
import org.casemanagement.app.Api
import org.casemanagement.app.ApiException
import org.casemanagement.app.objects
import org.casemanagement.app.str
import org.casemanagement.app.TaskItem
import org.casemanagement.app.dueWords
import org.casemanagement.app.openClientChoices
import org.casemanagement.app.parseDocuments
import org.casemanagement.app.parseMessageThread
import org.casemanagement.app.parseMessageThreads
import org.casemanagement.app.parseNotifications
import org.casemanagement.app.parseReferrals
import org.casemanagement.app.parseTasks
import org.casemanagement.app.sendOnce
import org.json.JSONObject
import java.util.UUID

/**
 * Your open tasks, soonest first; complete one (kept offline when there is no signal), add, edit or
 * delete one, filter by words and due date, or complete several at once (4.36.0, as the website).
 */
@Composable
fun TasksScreen(api: Api, nav: NavHostController, due0: String = "any") {
    var show by rememberSaveable { mutableStateOf("open") }
    var q by rememberSaveable { mutableStateOf("") }
    var due by rememberSaveable { mutableStateOf(due0) }
    var qApplied by rememberSaveable { mutableStateOf("") }
    var dueApplied by rememberSaveable { mutableStateOf(due0) }
    var applied by rememberSaveable { androidx.compose.runtime.mutableIntStateOf(0) }
    var announced by rememberSaveable { androidx.compose.runtime.mutableIntStateOf(0) }
    val state = rememberLoaded(show, qApplied, dueApplied) { api.call("tasks", tasksQuery(show, qApplied, dueApplied)) }
    var chosenId by rememberSaveable { androidx.compose.runtime.mutableIntStateOf(0) }
    // -1: no form; 0: a new task; otherwise the task being edited.
    var editingId by rememberSaveable { androidx.compose.runtime.mutableIntStateOf(-1) }
    var deletingId by rememberSaveable { androidx.compose.runtime.mutableIntStateOf(0) }
    var notice by remember { mutableStateOf<String?>(null) }
    var error by remember { mutableStateOf<String?>(null) }
    // Tasks with a change waiting to send from this phone, and whether it reopens them.
    val queued: Map<Int, Boolean> = remember(api.pendingSync) {
        api.ownQueued().filter { it.optString("action") == "complete_task" }.mapNotNull { q ->
            try { org.json.JSONObject(q.optString("body")).let { b -> b.optInt("id") to b.optBoolean("reopen") } } catch (e: Exception) { null }
        }.toMap()
    }
    val scope = rememberCoroutineScope()
    val filtered = qApplied.isNotBlank() || dueApplied != "any"

    Page {
        NoticeText(notice)
        ErrorText(error)
        PrimaryButton("Add a task") { editingId = 0 }
        Choice("Show", show, listOf("open" to "Open tasks", "all" to "All tasks, including done")) { show = it }
        Field("Search task titles and details", q, { q = it })
        Choice("Filter: due date", due, dueChoices()) { due = it }
        PrimaryButton("Apply filters") { qApplied = q.trim(); dueApplied = due; applied++ }
        if (filtered || q.isNotBlank() || due != "any") SecondaryButton("Clear filters") { q = ""; due = "any"; qApplied = ""; dueApplied = "any"; applied++ }
        Show(state, "tasks") { r ->
            val tasks = parseTasks(r)
            // Said once per Apply or Clear (not again after a rotation).
            val view = androidx.compose.ui.platform.LocalView.current
            val k = if (applied > 0 && !state.loading) applied else 0
            androidx.compose.runtime.LaunchedEffect(k) {
                if (k > 0 && k != announced) { announced = k; announce(view, tasksAppliedText(tasks.size, dueApplied, filtered)) }
            }
            Heading("${if (show == "open") "Open tasks" else "All tasks"} (${tasks.size})")
            if (r.optBoolean("truncated")) Text(TASKS_CUT_TEXT)
            if (tasks.isEmpty()) Text(tasksEmptyText(filtered))
            if (tasks.count { it.open } >= 2) SecondaryButton("Complete several tasks at once") {
                // The open tasks shown here: the same search and due filter.
                nav.navigate("tasksBulk?q=" + routeArg(qApplied) + "&due=" + routeArg(dueApplied))
            }
            // 4.45.0: grouped as the iPhone app groups them (Overdue, Today, Upcoming, No due date, then Done), each with its count.
            taskGroups(tasks, show == "all").forEach { (group, inGroup) ->
              Heading(groupHeading(group, inGroup.size))
              inGroup.forEach { t ->
                val id = t.id
                val status = queued[id]?.let { reopen -> if (reopen) "Reopened, waiting to send" else "Done, waiting to send" } ?: t.status
                ListRow(listOf(t.title, listOfNotNull(status, org.casemanagement.app.doneTaskDueText(t) { d -> dayText(d) }, t.clientName, t.assignedName?.let { "for $it" },
                    if (t.automatic) "automatic" else null).joinToString(", ")),
                    action = "see what you can do", onClick = if (id in queued) null else ({ chosenId = id }))
              }
            }
            val canDelete = r.optBoolean("can_delete")
            tasks.firstOrNull { chosenId > 0 && it.id == chosenId }?.let { t ->
                TaskActionsDialog(t, canDelete, onClose = { chosenId = 0 }, onDone = {
                    chosenId = 0; error = null
                    val open = t.open
                    scope.launch {
                        try {
                            val body = JSONObject().put("id", t.id).put("idem_key", UUID.randomUUID().toString())
                            if (!open) body.put("reopen", true)
                            val s = saveOrQueue(api, "complete_task", body, (if (open) "Task done: " else "Reopen task: ") + t.title.take(40),
                                if (open) "Task completed." else "Task reopened.")
                            notice = s.message
                            if (s.reply != null) state.reload()
                        } catch (e: ApiException) { error = e.message }
                    }
                }, onEdit = { chosenId = 0; editingId = t.id }, onClient = { chosenId = 0; nav.navigate("client/${t.clientId}") },
                    onReferral = { chosenId = 0; nav.navigate("referral/${t.referralId}") }, onDelete = { chosenId = 0; deletingId = t.id })
            }
            tasks.firstOrNull { deletingId > 0 && it.id == deletingId }?.let { t ->
                Confirm(deleteConfirmTitle(t.title), "This cannot be undone.", "Delete", {
                    scope.launch {
                        error = null; notice = null
                        try { notice = api.call("delete_task", body = JSONObject().put("id", t.id)).optString("message").ifEmpty { "Task deleted." } }
                        catch (e: ApiException) { error = e.message }
                        state.reload()
                    }
                }, { deletingId = 0 }, no = "Keep it")
            }
            val editing = if (editingId == 0) null else tasks.firstOrNull { it.id == editingId }
            if (editingId == 0 || editing != null) key(org.casemanagement.app.dialogKey("task", editingId)) {
                TaskFormDialog(api, r, editing, onDone = { m -> editingId = -1; notice = m; state.reload() }, onCancel = { editingId = -1 })
            }
        }
    }
}

/** What can be done with one task: done or reopen, edit, open its client or referral, delete. */
@Composable
private fun TaskActionsDialog(t: TaskItem, canDelete: Boolean, onClose: () -> Unit, onDone: () -> Unit, onEdit: () -> Unit,
                              onClient: () -> Unit, onReferral: () -> Unit, onDelete: () -> Unit) {
    val actions = taskActions(t, canDelete)
    AlertDialog(
        onDismissRequest = onClose,
        title = { Text(t.title, modifier = Modifier.semantics { heading() }) },
        text = {
            Column(Modifier.verticalScroll(rememberScrollState())) {
                t.details?.let { Text(it) }
                TextButton(onClick = onDone) { Text(if (t.open) "Mark as done" else "Reopen") }
                if ("edit" in actions) TextButton(onClick = onEdit) { Text("Edit task") }
                if ("client" in actions) TextButton(onClick = onClient) { Text("Open " + (t.clientName ?: "the client")) }
                if ("referral" in actions) TextButton(onClick = onReferral) { Text("Open referral") }
                if ("delete" in actions) TextButton(onClick = onDelete) { Text("Delete this task") }
            }
        },
        confirmButton = { TextButton(onClick = onClose) { Text("Close") } },
    )
}

/** Alerts, newest first; each opens its page, and marking read can be undone for 15 minutes (4.36.0). */
@Composable
fun AlertsScreen(api: Api, nav: NavHostController) {
    val state = rememberLoaded(api.userId) { parseNotifications(api.call("notifications")) }
    val context = androidx.compose.ui.platform.LocalContext.current
    var notice by remember { mutableStateOf<String?>(null) }
    var error by remember { mutableStateOf<String?>(null) }
    var undoIds by rememberSaveable { mutableStateOf("") }
    var undoStamp by rememberSaveable { mutableStateOf("") }
    var undoCount by rememberSaveable { androidx.compose.runtime.mutableIntStateOf(0) }
    var undoAt by rememberSaveable { mutableStateOf(0L) }
    var opening by remember { mutableStateOf(false) }
    val scope = rememberCoroutineScope()
    androidx.compose.runtime.LaunchedEffect(undoAt) {
        if (undoAt > 0) {
            val left = 15 * 60 * 1000L - (System.currentTimeMillis() - undoAt)
            if (left > 0) kotlinx.coroutines.delay(left)
            undoAt = 0
        }
    }
    Show(state, "alerts") { r ->
        val list = r.items
        Page {
            NoticeText(notice)
            ErrorText(error)
            if (undoCount > 0 && undoStillOffered(undoAt, System.currentTimeMillis())) SecondaryButton(undoLabel(undoCount)) {
                scope.launch {
                    error = null
                    try {
                        notice = api.call("mark_notifications_unread", body = JSONObject().put("ids", undoIds).put("stamp", undoStamp)).optString("message")
                    } catch (e: ApiException) { error = e.message }
                    undoAt = 0; undoCount = 0
                    state.reload()
                }
            }
            val unread = r.unread
            // 4.34.0: only the alerts listed here are marked (the website's rule); older ones then list.
            val listedUnread = list.count { it.unread }
            if (unread > listedUnread && listedUnread > 0) Text("Showing the newest $listedUnread of $unread unread alerts. Mark these as read to list the older ones.")
            if (unread > 0) PrimaryButton(if (listedUnread > 0) org.casemanagement.app.markReadLabel(listedUnread, unread) else "Mark all as read") {
                scope.launch {
                    try {
                        val ids = org.casemanagement.app.markReadIds(list)
                        val b = if (ids.isEmpty()) JSONObject().put("all", true) else JSONObject().put("ids", ids)
                        val res = api.call("mark_notifications_read", body = b)
                        notice = res.optString("message").ifEmpty { "Marked as read." }
                        res.optJSONObject("undo")?.let { u ->
                            undoIds = u.optString("ids"); undoStamp = u.optString("stamp"); undoCount = u.optInt("count"); undoAt = System.currentTimeMillis()
                        }
                        state.reload()
                    }
                    catch (e: ApiException) { error = e.message }
                }
            }
            Heading("Alerts (${list.size})")
            if (list.isEmpty()) Text("No alerts.")
            // 4.45.0: one alert is marked read without opening it (undone with the same button as Mark all).
            val markOne: (org.casemanagement.app.AlertItem) -> Unit = { n ->
                if (!opening) {
                    opening = true
                    scope.launch {
                        try {
                            error = null
                            val res = api.call("mark_notifications_read", body = JSONObject().put("ids", n.id.toString()))
                            notice = res.optString("message").ifEmpty { ALERT_MARKED_READ }
                            res.optJSONObject("undo")?.takeIf { it.optInt("count") > 0 }?.let { u ->
                                undoIds = u.optString("ids"); undoStamp = u.optString("stamp"); undoCount = u.optInt("count"); undoAt = System.currentTimeMillis()
                            }
                            state.reload()
                        } catch (e: ApiException) { error = e.message } finally { opening = false }
                    }
                }
            }
            list.forEach { n ->
                val link = n.link
                ListRow(listOf((if (n.unread) "Unread: " else "") + n.message, whenText(n.createdAt)), action = if (link != null) "open it" else null,
                    onClick = if (link == null) null else ({
                        // One tap at a time: a double tap opens it once.
                        if (!opening) {
                            opening = true
                            scope.launch {
                                try {
                                    error = null
                                    // Opening an unread alert marks it read first, as the website's link does; a failure is not in the way.
                                    if (n.unread) try { api.call("mark_notifications_read", body = JSONObject().put("ids", n.id.toString())) } catch (e: ApiException) { }
                                    val route = try { alertRoute(link) { api.can(it) } } catch (e: Exception) { null }
                                    if (route != null) nav.navigate(route)
                                    else if (!openSitePage(api, context, alertSitePath(link))) error = "No browser on this phone can open the website."
                                } finally { opening = false }
                            }
                        }
                    }))
                if (n.unread) SecondaryButton(markOneReadLabel(n.message)) { markOne(n) }
            }
        }
    }
}

/** Referrals, open first, as on the website's Referrals page. */
@Composable
fun ReferralsScreen(api: Api, nav: NavHostController) {
    var status by rememberSaveable { mutableStateOf("open") }
    // 4.37.0 (S19): the website's Status and Show filters, and each referral's contact date.
    var who by rememberSaveable { mutableStateOf("all") }
    val state = rememberLoaded(status, who) { api.call("referrals", referralsQuery(status, who)) }
    // 4.49.0: a referral added here (name and an optional reason), and the list read a page at a time.
    val casework = caseworkOffered(api)
    var adding by rememberSaveable { mutableStateOf(false) }
    var notice by remember { mutableStateOf<String?>(null) }
    // 4.45.0: a self-referral says so, with its fee, in place of an agency.
    fun rows(r: JSONObject) = parseReferrals(r).zip(r.optJSONArray("referrals").objects().map { selfReferralLine(it) })
    Page {
        NoticeText(notice)
        if (casework && api.can("referrals")) PrimaryButton(org.casemanagement.app.CaseworkWords.ADD_REFERRAL) { notice = null; adding = true }
        Choice("Status", status, REFERRAL_STATUSES) { status = it }
        Choice("Show", who, REFERRAL_WHO) { who = it }
        Show(state, "referrals") { r ->
            val list = parseReferrals(r)
            val total = r.optInt("total", list.size)
            val more = remember(r) { MoreRows(rows(r), pagedOn(api, org.casemanagement.app.Paging.info(r, list.size))) { it.first.id } }
            val rowAt = newRowModifier(more)
            Announce(referralsCountText(status, list.size), key = "$status|$who|${list.size}")
            Heading(referralsHeadingText(r.str("heading"), status, list.size))
            // With "Show more referrals" the older ones are a press away, so the sentence about narrowing is not shown.
            if (!casework) referralsCutText(list.size, total)?.let { Text(it) }
            if (list.isEmpty()) Text("No referrals.")
            more.rows.forEachIndexed { i, (x, self) ->
                ListRow(listOfNotNull(x.clientName, x.status + ", " + whenText(x.createdAt),
                    listOfNotNull(x.reason, self ?: x.counselorAgency, x.assignedName?.let { "assigned to $it" } ?: "unassigned").joinToString(", "), x.contactText),
                    modifier = rowAt(i, clickable = true), onClick = { nav.navigate("referral/${x.id}") })
            }
            ShowMore(more, org.casemanagement.app.CaseworkWords.NOUN_REFERRALS) { shown ->
                api.call("referrals", org.casemanagement.app.Paging.next(referralsQuery(status, who), shown)).let { page -> rows(page).let { it to org.casemanagement.app.Paging.info(page, shown + it.size) } }
            }
        }
    }
    if (adding) AddReferralDialog(api, onDone = { m -> adding = false; notice = m; state.reload() }, onCancel = { adding = false })
}

fun openConversationLabel(name: String): String = "Open the conversation with $name"
fun conversationTitle(name: String): String = "Conversation with $name"
fun textTooTitle(name: String): String = "Send this as a text message to $name too?"
const val TEXT_TOO_TEXT = "The message goes to the client portal and to their phone as a text. A text cannot be taken back once it is sent."

/** Conversations with clients (and their counselors) through the client portal. */
@Composable
fun MessagesScreen(api: Api, nav: NavHostController) {
    val state = rememberLoaded(api.userId) { api.call("message_threads") }
    val clients = rememberLoaded(api.userId) { openClientChoices(api.call("client_choices")) }
    var startWith by rememberSaveable { mutableStateOf("") }
    Show(state, "messages") { raw ->
        val list = parseMessageThreads(raw)
        val totals = org.casemanagement.app.parseThreadTotals(raw)
        Page {
            // A new conversation: any client's thread opens from here.
            val choices = clients.data ?: emptyList()
            // 4.45.0 (3.2.5): choosing a client only chooses; the button opens the conversation.
            if (choices.isNotEmpty()) {
                Choice("Start a conversation with", startWith, listOf("" to "Choose a client") + choices.map { it.id.toString() to it.name }) { id -> startWith = id }
                val who = choices.firstOrNull { it.id.toString() == startWith }?.name
                if (who != null) SecondaryButton(openConversationLabel(who)) { nav.navigate("thread/$startWith") }
            }
            Heading("Conversations (${list.size})")
            // 4.36.0: unread first, then the newest, with the last message, as the website.
            totals?.let { (total, unreadTotal) ->
                Text(unreadTotalText(unreadTotal))
                threadsCutText(list.size, total)?.let { Text(it) }
            }
            if (list.isEmpty()) Text("No messages.")
            list.forEach { t ->
                val unread = org.casemanagement.app.threadUnreadWords(t)
                ListRow(listOfNotNull(t.clientName, threadPreview(t.lastSenderLabel, t.lastBody), (if (unread.isNotEmpty()) "$unread, " else "") + "last " + whenText(t.lastAt)),
                    onClick = { nav.navigate("thread/${t.clientId}?channel=" + org.casemanagement.app.startChannel(t.unreadClient, t.unreadCounselor)) })
            }
        }
    }
}

/** A file going with a reply: one of the client's documents, or a new one from the phone. */
private sealed class Attachment {
    abstract val name: String
    data class Doc(val id: Int, override val name: String) : Attachment()
    data class NewFile(val uri: android.net.Uri, override val name: String) : Attachment()
}

@Composable
fun ThreadScreen(api: Api, clientId: Int, startOn: String = "client") {
    val context = androidx.compose.ui.platform.LocalContext.current
    var channel by rememberSaveable { mutableStateOf(if (startOn == "counselor") "counselor" else "client") }
    val state = rememberLoaded(clientId, channel) { api.learn425(clientId); api.call("message_thread", mapOf("client_id" to clientId.toString(), "channel" to channel)) }
    // 4.45.0: each conversation's unsent reply is its own, and is kept on this phone as it is typed
    // (the iPhone's "message-<client>-<channel>"), so closing the app or a forced sign-in does not lose it.
    val draftClient = rememberDraft(api, messageDraftKey(clientId, "client"))
    val draftCounselor = rememberDraft(api, messageDraftKey(clientId, "counselor"))
    var textClient by rememberSaveable { mutableStateOf(draftClient["body"]) }
    var textCounselor by rememberSaveable { mutableStateOf(draftCounselor["body"]) }
    draftClient.Keep(mapOf("body" to textClient))
    draftCounselor.Keep(mapOf("body" to textCounselor))
    val text = if (channel == "counselor") textCounselor else textClient
    val setText: (String) -> Unit = { if (channel == "counselor") textCounselor = it else textClient = it }
    // Said for the conversation the screen opened on, when its reply was put back.
    val restoredOn = remember { if ((if (channel == "counselor") draftCounselor else draftClient).restored) channel else null }
    var busy by remember { mutableStateOf(false) }
    var opening by remember { mutableStateOf(false) }
    var error by remember { mutableStateOf<String?>(null) }
    var notice by remember { mutableStateOf<String?>(null) }
    var byText by rememberSaveable { mutableStateOf(false) }
    var attach by remember { mutableStateOf<Attachment?>(null) }
    var choosingDoc by remember { mutableStateOf(false) }
    var askText by remember { mutableStateOf(false) }
    var textConfirmed by remember { mutableStateOf(false) }
    // One key per message as it is (4.28.0: channel, text, text-message choice and attachment), so a send
    // retried after a lost reply is posted (and texted) once, and an edited one is a new message (see sendOnce).
    var sendKey by rememberSaveable { mutableStateOf("") }
    val scope = rememberCoroutineScope()
    // 4.45.0: a new file is a photo taken now, one from the photo library, or a file, as on the iPhone.
    val attachNew: (android.net.Uri, String) -> Unit = { uri, name ->
        val ext = name.substringAfterLast('.', "")
        if (!messageFileAllowed(ext, android.os.Build.VERSION.SDK_INT)) { deleteTakenPhoto(api, uri); error = ATTACH_TYPE_REFUSED }
        else { attach = Attachment.NewFile(uri, name); error = null; notice = attachedText(name, channel, state.data?.let { parseMessageThread(it).clientName } ?: "the client") }
    }
    val pick = androidx.activity.compose.rememberLauncherForActivityResult(androidx.activity.result.contract.ActivityResultContracts.OpenDocument()) { uri ->
        if (uri != null) attachNew(uri, pickedName(context, uri))
    }
    val photos = rememberPhotoSource(api, onPicked = attachNew, onError = { error = it })
    Show(state, "the conversation") { raw ->
        val r = parseMessageThread(raw)
        ScreenTitle(conversationTitle(r.clientName))
        Page {
            Heading(r.clientName, large = true)
            // 4.34.0: the counselor is always offered, as on the iPhone.
            Choice("With", channel, org.casemanagement.app.threadChannelOptions(r.counselorName)) { channel = it }
            if (channel == "counselor" && r.counselorName.isNullOrBlank()) Text("No counselor on file for this client.")
            r.messages.forEach { m ->
                val file = m.fileLabel
                ListRow(listOfNotNull(m.who + ", " + whenText(m.createdAt) + (if (m.byText) ", by text" else ""), m.body, file),
                    action = if (file != null) "open the file" else null,
                    onClick = if (file == null) null else ({
                        if (!opening) {
                            opening = true; error = null
                            scope.launch {
                                try { openDocument(api, context, m.documentId ?: 0)?.let { error = it } } catch (e: ApiException) { error = e.message } finally { opening = false }
                            }
                        }
                    }))
            }
            NoticeText(notice)
            if (restoredOn == channel) DraftRestoredNotice(if (channel == "counselor") draftCounselor else draftClient, messageRestoredText(channel, r.clientName))
            // 4.36.0: said before typing, as the website: the counselor portal does not show this client yet.
            if (channel == "counselor" && r.counselorUnconfirmed) r.counselorUnconfirmedText?.let { Text(it) }
            Field("Your message", text, setText, hint = if (attach != null) "optional with a file" else null, singleLine = false, minLines = 3, required = attach == null)
            val a = attach
            // Files with messages need a 4.25.0 server (an older one would drop the file unsaid).
            if (a == null && api.server425 == true) {
                SecondaryButton("Choose one of their documents") { choosingDoc = true }
                // The camera is the phone's own camera app, opened only by this button; the photo is sent, not kept here.
                if (photos.hasCamera) SecondaryButton(TAKE_PHOTO_LABEL) { photos.take() }
                SecondaryButton(PHOTO_LIBRARY_LABEL) { photos.library() }
                SecondaryButton(CHOOSE_FILE_LABEL) { pick.launch(arrayOf("*/*")) }
            } else if (a != null) {
                Text("Attached: ${a.name}. It is shared with " + (if (channel == "client") "the client" else "the counselor") + " when you send.")
                SecondaryButton("Remove the attachment") { attach = null; deleteTakenPhotos(api); notice = "Attachment removed." }
            }
            // Texts (4.17.0): offered when the client agreed to them; otherwise why not.
            val textable = channel == "client" && r.textEnabled
            if (textable && r.textBlocked == null) Tick("Also send it as a text message", byText) { byText = it }
            else if (textable) Text("Not by text: " + r.textBlocked)
            ErrorText(error)
            // 4.45.0 (3.3.6): a text message cannot be unsent, so sending one too asks first, naming the client.
            val send: () -> Unit = send@{
                if (busy) return@send
                if (byText && channel == "client" && r.textBlocked == null && !textConfirmed) { askText = true; return@send }
                textConfirmed = false
                // 4.45.0: the conversation it is sent on is fixed here: changing "With" while it sends no longer empties the other box.
                val sentOn = channel
                val sentDraft = if (sentOn == "counselor") draftCounselor else draftClient
                scope.launchSave({ busy = it }, { error = it }) {
                    val body = JSONObject().put("client_id", clientId).put("channel", sentOn).put("body", text.trim())
                        .put("by_text", byText && sentOn == "client" && r.textBlocked == null)
                    val at = attach
                    // The retry key is kept with the reply's draft too, so the same message sent again after the screen was left is posted once.
                    val key = sendKey.ifEmpty { sentDraft.retryKey }
                    val keep: (String) -> Unit = { sendKey = it; sentDraft.keepRetryKey(it) }
                    val print = "post_message|" + body.toString() + "|" + when (at) {
                        null -> ""
                        is Attachment.Doc -> "doc:${at.id}"
                        is Attachment.NewFile -> "file:${at.uri}:${at.name}"
                    }
                    // 4.45.0: the send, and the removal of the reply's draft, finish together in the scope that outlives this screen
                    // (Saving.kt, finishTogether): a message sent while the screen is left is not offered again as an unsent draft.
                    val res = api.writeAndSettle("Message to " + (if (sentOn == "counselor") "the counselor" else r.clientName), said = { "Sent." }, settled = { sentDraft.clear() }) { when (at) {
                        null -> sendOnce(key, keep, print, "the message") { k -> api.call("post_message", body = body.put("idem_key", k)) }
                        is Attachment.Doc -> sendOnce(key, keep, print, "the message") { k -> api.call("post_message", body = body.put("document_id", at.id).put("idem_key", k)) }
                        is Attachment.NewFile -> {
                            val tmp = java.io.File(api.docsFolder, "message.tmp")   // emptied at sign-out and a wipe (4.27.0)
                            try {
                                checkCopied(copyPicked(context, at.uri, tmp))
                                // A HEIC photo goes as JPEG, which the website takes and every computer opens.
                                val heic = isHeic(at.name.substringAfterLast('.', ""))
                                if (heic) heicToJpeg(tmp)
                                val short = shortName(if (heic) at.name.substringBeforeLast('.') + ".jpg" else at.name)
                                sendOnce(key, keep, print + ":" + tmp.length(), "the message with “$short”") { k ->
                                    api.postWithFile("post_message", body.put("filename", short).put("idem_key", k), "file_b64", tmp, "The message was not sent.")
                                }
                            } finally { tmp.delete() }
                        }
                    } }
                    // The reply sent is no longer a draft; what is typed next is kept again.
                    if (sentOn == "counselor") textCounselor = "" else textClient = ""
                    sentDraft.reopen()
                    byText = false
                    attach = null
                    deleteTakenPhotos(api)
                    sendKey = ""
                    // A repeat the server recognised (an earlier try whose reply was lost) is said as such.
                    notice = sentMessage(!res.optBoolean("repeat"), res.str("warning"), res.optBoolean("noticed"))
                    state.reload()
                }
            }
            if (askText) Confirm(textTooTitle(r.clientName), TEXT_TOO_TEXT, "Send both", { textConfirmed = true; send() }, { askText = false }, no = "Do not send yet")
            PrimaryButton("Send", busy = busy, missing = if (text.isBlank() && attach == null) "Still needed: a message or a file." else null) { send() }
        }
    }
    if (choosingDoc) {
        val docs = rememberLoaded(clientId) { parseDocuments(api.call("documents", mapOf("client_id" to clientId.toString()))) }
        AlertDialog(
            onDismissRequest = { choosingDoc = false },
            title = { Text("Choose one of their documents", modifier = Modifier.semantics { heading() }) },
            text = {
                Column(Modifier.verticalScroll(rememberScrollState())) {
                    if (docs.loading) Text("Loading documents…")
                    ErrorText(docs.error, takeFocus = false)
                    val list = docs.data ?: emptyList()
                    if (!docs.loading && list.isEmpty() && docs.error == null) Text("This client has no documents yet. Take a photo or choose a file instead.")
                    list.forEach { d ->
                        val name = d.title
                        ListRow(listOf(name, d.category + ", " + whenText(d.createdAt)), action = "attach it", onClick = {
                            attach = Attachment.Doc(d.id, name); choosingDoc = false; error = null; notice = "$name attached."
                        })
                    }
                }
            },
            confirmButton = { TextButton(onClick = { choosingDoc = false }) { Text("Cancel") } },
        )
    }
}
