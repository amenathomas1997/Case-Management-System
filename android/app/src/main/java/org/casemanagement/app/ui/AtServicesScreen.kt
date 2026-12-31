package org.casemanagement.app.ui

import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.platform.LocalView
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.text.input.KeyboardType
import androidx.navigation.NavHostController
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import org.casemanagement.app.Api
import org.casemanagement.app.ApiException
import org.casemanagement.app.objects
import org.casemanagement.app.str
import org.json.JSONObject

/*
 * AT services (trials, setups, funding, repairs, licenses, reuse, resources and the rest): the
 * server describes each kind's fields, so one list, one record page and one form serve them all,
 * as in the iPhone app.
 */

private val CHILD_KIND = mapOf("trial" to "trial_option", "setup" to "outcome", "resource" to "learning", "license" to "license_seat")

/** 4.45.0: the AT service lists' names by kind ("repair" to "Repairs"), as the catalog sent them. */
private val atLabels = androidx.compose.runtime.mutableStateMapOf<String, String>()

fun atAddLabel(list: String?): String = if (list.isNullOrBlank()) "Add a record" else "Add a record to $list"
fun atEditLabel(title: String): String = if (title.isBlank()) "Edit this record" else "Edit “$title”"
fun atAddChildLabel(child: String): String = when (child) {
    "trial_option" -> "Add a device tried"; "outcome" -> "Add an outcome"; "learning" -> "Assign it to a client"; else -> "Add a seat"
}
fun atEditTitle(editing: Boolean, title: String?, list: String?): String = when {
    editing && !title.isNullOrBlank() -> "Edit: $title"
    editing -> "Edit AT service"
    !list.isNullOrBlank() -> "Add to $list"
    else -> "Add an AT service"
}

@Composable
fun AtServicesScreen(api: Api, nav: NavHostController) {
    val state = rememberLoaded(api.userId) { api.call("at_catalog").optJSONArray("modules").objects() }
    Show(state, "AT services") { modules ->
        // 4.45.0: each list's name, kept for its title and its Add button.
        androidx.compose.runtime.SideEffect { modules.forEach { m -> m.str("label")?.let { atLabels[m.optString("id")] = it } } }
        Page {
            // 4.30.0: no heading repeating the title bar's "AT services".
            if (modules.isEmpty()) Text("No AT services are available for your account.")
            modules.filter { it.optString("id") !in CHILD_KIND.values }.forEach { m -> ListRow(listOf(m.optString("label"), m.optString("description")), action = "open the list", onClick = { nav.navigate("at/${m.optString("id")}") }) }
            // 4.38.0 (T14): the website's Service profitability report (read-only, the server's totals).
            // 4.45.0: gated inside as the More row and the iPhone app gate it (an administrator or billing).
            if (atProfitabilityShown { api.can(it) }) ListRow(listOf("Service profitability"), action = "open the report", onClick = { nav.navigate("profitability") })
        }
    }
}

@Composable
fun AtListScreen(api: Api, nav: NavHostController, kind: String) {
    val state = rememberLoaded(kind) { api.call("at_list", mapOf("kind" to kind)) }
    // 4.45.0: the list is searched by title and status, as on the iPhone.
    var q by rememberSaveable { mutableStateOf("") }
    val view = LocalView.current
    Show(state, "records") { r ->
        val records = r.optJSONArray("records").objects()
        val shown = records.filter { atMatches(it.optString("title"), it.optString("status"), q) }
        // The date on a row means different things by kind (a rate's "Effective from", a license's
        // "Renewal date"), so it is named with this kind's own field label.
        val dateLabel = r.optJSONArray("fields").objects().firstOrNull { it.optString("key") == "due_date" }?.str("label")
        // The list filters as it is typed, which TalkBack does not hear: once typing pauses, how many match is said once.
        LaunchedEffect(q) {
            if (q.isBlank()) return@LaunchedEffect
            delay(600)
            announce(view, atMatchCountWords(shown.size))
        }
        // 4.45.0 (2.4.2, 2.4.9): the title names the list, and the button says what it adds to.
        ScreenTitle(atLabels[kind])
        Page {
            r.str("description")?.let { Text(it) }
            // As on the website: a trial option is added from its comparison, which fills in the client and the comparison.
            if (kind == "trial_option") Text(AT_TRIAL_OPTION_HOW)
            // 4.45.0: a learning resource is added only by who manages them (templates or billing), as on the iPhone.
            if (atCanAdd(kind) { api.can(it) }) PrimaryButton(atAddLabel(atLabels[kind])) { nav.navigate("atEdit/$kind/0/0") }
            // 4.37.0 (S22): the website's instructor matching.
            if (kind == "staff_profile" && api.can("schedule")) ListRow(listOf("Find instructor matches"), action = "open it", onClick = { nav.navigate("atMatches") })
            if (records.isNotEmpty()) Field("Find a record", q, { q = it }, hint = "title or status")
            Heading("Records (${shown.size})")
            if (records.isEmpty()) Text("No records yet.")
            else if (shown.isEmpty()) Text("No records match “${q.trim()}”.")
            shown.forEach { rec ->
                ListRow(listOf(rec.optString("title"), atRowLine(rec.optString("status"), rec.optJSONObject("values")?.str("due_date"), dateLabel, rec.str("updated_at"))),
                    action = "open it", onClick = { nav.navigate("atRecord/${rec.optInt("id")}") })
            }
        }
    }
}

@Composable
fun AtRecordScreen(api: Api, nav: NavHostController, id: Int) {
    val state = rememberLoaded(id) { api.call("at_detail", mapOf("id" to id.toString())) }
    var notice by remember { mutableStateOf<String?>(null) }
    var error by remember { mutableStateOf<String?>(null) }
    var issuing by rememberSaveable { mutableStateOf(false) }
    var returning by rememberSaveable { mutableStateOf(false) }
    var preparingShare by remember { mutableStateOf(false) }
    val scope = rememberCoroutineScope()
    val context = androidx.compose.ui.platform.LocalContext.current
    Show(state, "the record") { r ->
        val rec = r.optJSONObject("record") ?: JSONObject()
        val kind = rec.optString("kind")
        val fields = r.optJSONArray("fields").objects()
        val values = rec.optJSONObject("values") ?: JSONObject()
        ScreenTitle(rec.str("title"))
        Page {
            Heading(rec.optString("title"), large = true)
            NoticeText(notice)
            ErrorText(error)
            ListRow(listOf("Status: " + rec.optString("status")))
            // 4.45.0: a date ("Return due", "Expires") is written out, not read as digits and dashes, here and below.
            r.optJSONObject("summary")?.let { s -> s.keys().asSequence().sorted().forEach { k -> ListRow(listOf("$k: " + atShown(s.optString(k)))) } }
            fields.forEach { f ->
                val v = values.optString(f.optString("key"))
                if (v.isNotEmpty()) {
                    val shown = f.optJSONArray("options").objects().firstOrNull { it.optString("value") == v }?.optString("label") ?: (if (f.optString("type") == "date") atShown(v) else v)
                    // 4.45.0: a web address opens in the browser (https only), as on the iPhone.
                    if (f.optString("type") == "url" && v.startsWith("https://")) ListRow(listOf(f.optString("label") + ": " + shown), action = "open the link", onClick = {
                        error = if (openLink(context, android.content.Intent(android.content.Intent.ACTION_VIEW, android.net.Uri.parse(v)))) null else "No app on this phone can open the link."
                    })
                    else ListRow(listOf(f.optString("label") + ": " + shown))
                }
            }
            // 4.45.0: Edit only for who may change it (a learning resource: templates or billing; an instructor
            // profile: its own instructor, an administrator or billing), as on the iPhone.
            if (atCanEdit(kind, rec.optString("status"), values.str("staff_id"), api.userId) { api.can(it) }) SecondaryButton(atEditLabel(rec.optString("title"))) { nav.navigate("atEdit/$kind/$id/0") }
            if ((kind == "repair" || kind == "reuse") && api.can("equipment")) {
                // 4.29.0: each only when it can work, as on the website: return for a linked loan not
                // yet returned, lend when nothing is out.
                val out = values.optString("loan_id").isNotEmpty() && r.optJSONObject("summary")?.optString("Returned") == "Not returned"
                // 4.45.0: and lending only while a repair is open or a reuse item is Ready (the server refuses the rest).
                if (atCanIssue(kind, rec.optString("status"), out)) SecondaryButton("Lend a loaner or the item") { issuing = true }
                if (out) SecondaryButton("Record the return") { returning = true }
            }
            if (kind == "trial") {
                Heading("Comparison report")
                // 4.45.0: handed to the phone's share sheet (email, a document, Copy), as on the iPhone; the
                // server's own report, asked for only now, so it is recorded there only when it is shared.
                SecondaryButton(if (preparingShare) "Preparing the report…" else "Share comparison and recommendation") {
                    if (preparingShare) return@SecondaryButton
                    preparingShare = true; error = null; notice = null
                    scope.launch {
                        // A failure is not an error here: the text built on the phone is shared instead.
                        val rep = try { api.call("at_report", body = JSONObject().put("id", id)) } catch (e: ApiException) { null }
                        val text = rep?.str("text") ?: atComparisonText(rec, r.optJSONArray("children").objects())
                        val send = android.content.Intent(android.content.Intent.ACTION_SEND).setType("text/plain")
                            .putExtra(android.content.Intent.EXTRA_SUBJECT, rep?.str("title") ?: rec.optString("title")).putExtra(android.content.Intent.EXTRA_TEXT, text)
                        if (!openLink(context, android.content.Intent.createChooser(send, "Share the comparison report"))) error = "No app on this phone can share the report."
                        preparingShare = false
                    }
                }
                Announce(if (preparingShare) "Preparing the report…" else null, key = preparingShare)
            }
            CHILD_KIND[kind]?.let { child ->
                val children = r.optJSONArray("children").objects()
                Heading(when (child) { "trial_option" -> "Devices tried"; "outcome" -> "Outcomes"; "learning" -> "Assigned to clients"; else -> "Seats" } + " (${children.size})")
                // 4.45.0: the comparison's recommended option says so in its own name.
                children.forEach { c ->
                    ListRow(listOf(atChildTitle(c.optString("title"), c.optInt("id"), kind, values.str("preferred_option")), c.optString("status")), action = "open it", onClick = { nav.navigate("atRecord/${c.optInt("id")}") })
                }
                // 4.45.0: only a published resource can be assigned (the server lists published ones only).
                if (atCanAssign(kind, rec.optString("status"))) SecondaryButton(atAddChildLabel(child)) { nav.navigate("atEdit/$child/0/$id") }
                else Text(AT_PUBLISH_FIRST)
            }
        }
        if (issuing) AtIssueDialog(api, id, kind, onDone = { m -> issuing = false; notice = m; state.reload() }, onCancel = { issuing = false })
    }
    if (returning) Confirm("Confirm the equipment has been returned", "", "Record return", {
        scope.launch { try { api.call("at_return", body = JSONObject().put("id", id)); notice = "Equipment return recorded."; state.reload() } catch (e: ApiException) { error = e.message } }
    }, { returning = false })
}

@Composable
private fun AtIssueDialog(api: Api, id: Int, kind: String, onDone: (String) -> Unit, onCancel: () -> Unit) {
    val choices = rememberLoaded(id) { api.call("at_issue_choices", mapOf("id" to id.toString())) }
    var client by rememberSaveable { mutableStateOf("") }
    var item by rememberSaveable { mutableStateOf("") }
    var due by rememberSaveable { mutableStateOf("") }
    var idem by rememberSaveable { mutableStateOf("") }
    var error by remember { mutableStateOf<String?>(null) }
    var busy by remember { mutableStateOf(false) }
    val scope = rememberCoroutineScope()
    val c = choices.data
    FormDialog("Lend equipment", "Lend", busy, missing = stillNeeded(missingNames("Client" to client.isEmpty(), "Equipment" to item.isEmpty())), onSave = {
        scope.launchSave({ busy = it }, { error = it }) {
            // 4.28.0: a retry after a lost reply lends it once (see sendOnce).
            api.callOnce("at_issue", JSONObject().put("id", id).put("client_id", client.toInt()).put("equipment_id", item.toInt()).put("due_date", due.trim()), idem, { idem = it }, "the loan")
            onDone("Equipment lent.")
        }
    }, onCancel = onCancel) {
        ErrorText(choices.error, takeFocus = false)
        if (c != null) {
            val clients = c.optJSONArray("clients").objects(); val items = c.optJSONArray("equipment").objects()
            Choice("Client", client, listOf("" to "Choose a client") + clients.map { it.optString("value") to it.optString("label") }, required = true) { client = it }
            // 4.45.0: an empty list says why, as on the iPhone.
            if (clients.isEmpty()) Text(AT_NO_CLIENT_TO_ISSUE)
            Choice("Equipment", item, listOf("" to "Choose the item") + items.map { it.optString("value") to it.optString("label") }, required = true) { item = it }
            if (items.isEmpty()) Text(atNoEquipmentWords(kind))
        }
        // 4.45.0: held to the days the server accepts: today through five years ahead.
        DateField("Due back", due, { due = it }, extra = "today to five years ahead, $EMPTY_FOR_NONE",
            range = today().let { t -> DateRange(java.time.LocalDate.parse(t), java.time.LocalDate.parse(t).plusYears(5)) })
        ErrorText(error)
    }
}

/** A record's form, built from the fields the server describes for its kind. */
@Composable
fun AtEditScreen(api: Api, nav: NavHostController, kind: String, id: Int, parentId: Int) {
    val state = rememberLoaded(kind, id) {
        if (id > 0) api.call("at_detail", mapOf("id" to id.toString()))
        else if (parentId > 0) {
            // 4.45.0: a related record belongs to its parent's client, so it starts with that client and
            // its pick lists show only that client's records, as on the iPhone.
            val parentClient = api.call("at_detail", mapOf("id" to parentId.toString())).optJSONObject("record")?.optJSONObject("values")?.str("client_id")
            val defaults = JSONObject(); atChildDefaults(parentId, parentClient).forEach { (k, v) -> defaults.put(k, v) }
            api.call("at_list", atChildQuery(kind, parentClient)).put("record", JSONObject()).put("defaults", defaults)
        }
        else api.call("at_list", mapOf("kind" to kind)).put("record", JSONObject())
    }
    Show(state, "the form") { r ->
        val rec = r.optJSONObject("record") ?: JSONObject()
        val fields = r.optJSONArray("fields").objects()
        val statuses = r.optJSONArray("statuses").let { a -> List(a?.length() ?: 0) { a!!.optString(it) } }
        val stored = rec.optJSONObject("values") ?: JSONObject()
        var title by rememberSaveable { mutableStateOf(rec.str("title") ?: "") }
        var status by rememberSaveable { mutableStateOf(rec.str("status") ?: statuses.firstOrNull() ?: "") }
        val defaults = r.optJSONObject("defaults")
        val values = rememberSaveable(kind, id) { mutableStateOf(fields.map { it.optString("key") to (stored.str(it.optString("key")) ?: defaults?.str(it.optString("key")) ?: (if (it.optString("key") == "parent_id" && parentId > 0) parentId.toString() else "")) }) }
        var draftFor by remember { mutableStateOf<String?>(null) }
        var draft by remember { mutableStateOf("") }
        // 4.45.0: the AI stopped before finishing (at_ai_draft's truncated), said and shown with the draft.
        var draftIncomplete by remember { mutableStateOf(false) }
        // 4.49.0: the server's warning with a draft that still uses he or she: shown with it, said once with the result.
        var draftWarning by remember { mutableStateOf<String?>(null) }
        val edits = LocalFormEdits.current
        val view = LocalView.current
        var before by remember { mutableStateOf<Pair<String, String>?>(null) }
        var error by remember { mutableStateOf<String?>(null) }
        // 4.29.0: the server's refusal shown on the field it names (its message starts with the label).
        var fieldErrors by remember { mutableStateOf<Map<String, String>>(emptyMap()) }
        // 4.29.0: a new record is added once even when a reply was lost (see sendOnce).
        var newKey by rememberSaveable { mutableStateOf("") }
        var busy by remember { mutableStateOf(false) }
        // The AI is drafting (part of busy), so its wait is said only for the AI (4.30.0).
        var drafting by remember { mutableStateOf(false) }
        val scope = rememberCoroutineScope()
        val map = values.value.toMap()
        // Fixed once the record exists (which client, parent or item it belongs to).
        val locked = if (id > 0) setOf("client_id", "parent_id") + (if (kind == "repair" || kind == "reuse") setOf("equipment_id") else emptySet()) else emptySet()
        Page {
            Heading(if (id > 0) "Edit" else "Add", large = true)
            ScreenTitle(atEditTitle(id > 0, rec.str("title"), atLabels[kind]))
            Field("Title", title, { title = it }, error = fieldErrors["title"], required = true)
            if (statuses.isNotEmpty()) Choice("Status", status, statuses.map { it to it }, error = fieldErrors["status"]) { status = it }
            fields.forEach { f ->
                val key = f.optString("key"); val label = f.optString("label") + if (f.optBoolean("required")) "" else " (optional)"
                val v = map[key] ?: ""
                val set = { nv: String -> values.value = (map + (key to nv)).toList() }
                val options = f.optJSONArray("options").objects()
                when {
                    // 4.45.0: says why it is not a field, and never shows a bare number for a choice outside the list.
                    key in locked -> ListRow(listOf(f.optString("label") + ": " + (if (v.isEmpty()) "None" else options.firstOrNull { it.optString("value") == v }?.optString("label") ?: (if (options.isEmpty() && f.optString("type") !in setOf("select", "reference")) v else AT_NOT_IN_LIST)), AT_FIXED_NOTE))
                    f.optString("type") in setOf("select", "reference") || options.isNotEmpty() -> Choice(label, v, listOf("" to "Not chosen") + options.map { it.optString("value") to it.optString("label") } +
                        (if (v.isNotEmpty() && options.none { it.optString("value") == v }) listOf(v to "$AT_NOT_IN_LIST; kept if unchanged") else emptyList()), error = fieldErrors[key]) { set(it) }
                    f.optString("type") == "score" -> Choice(label, v, listOf("" to "Not chosen") + (1..5).map { it.toString() to "$it of 5" }, error = fieldErrors[key]) { set(it) }
                    // 4.43.0: a date is a typed date box ("(optional)" becomes "leave empty for none").
                    f.optString("type") == "date" -> DateField(f.optString("label"), v, set, required = f.optBoolean("required"), extra = if (f.optBoolean("required")) null else EMPTY_FOR_NONE, error = fieldErrors[key])
                    else -> {
                        Field(label, v, set, hint = atEntryHint(f.optString("type")),
                            singleLine = f.optString("type") != "textarea", error = fieldErrors[key], keyboard = when (f.optString("type")) { "money" -> KeyboardType.Decimal; "integer" -> KeyboardType.Number; "url" -> KeyboardType.Uri; else -> KeyboardType.Text })
                        if (api.aiHas("draft") && f.optString("type") in setOf("text", "textarea")) SecondaryButton("Draft ${f.optString("label").lowercase()} with AI") { draftFor = key; draft = "" }
                    }
                }
                if (draftFor == key) {
                    var instruction by remember(key) { mutableStateOf("") }
                    Field("What should the AI do", instruction, { instruction = it }, hint = "draft, simplify, translate or revise")
                    // 4.30.0: the wait is said once when it starts.
                    Announce(if (drafting) "Drafting… This can take up to a minute." else null, key = drafting)
                    SecondaryButton(if (drafting) "Drafting… This can take up to a minute." else "Ask the AI") {
                        if (busy) return@SecondaryButton
                        scope.launch {
                            busy = true; drafting = true; error = null
                            try {
                                val vals = JSONObject(); map.forEach { (k, x) -> vals.put(k, x) }; vals.put("title", title)
                                val res = api.call("at_ai_draft", body = JSONObject().put("kind", kind).put("field", key).put("values", vals).put("instruction", instruction).put("id", id))
                                draft = res.optString("text")
                                draftIncomplete = flag(res, "truncated")
                                draftWarning = org.casemanagement.app.Casework.warning(res)
                                announce(view, org.casemanagement.app.Casework.withWarning(if (draftIncomplete) AT_DRAFT_READY_INCOMPLETE else AT_DRAFT_READY, res))
                            } catch (e: ApiException) { error = e.message } finally { busy = false; drafting = false }
                        }
                    }
                    if (draft.isNotEmpty()) {
                        // In words, not colour alone, as on the website.
                        if (draftIncomplete) Text(AT_DRAFT_INCOMPLETE, modifier = androidx.compose.ui.Modifier.clearAndSetSemantics { })
                        draftWarning?.let { Text(it) }
                        Field(if (draftIncomplete) "AI draft (incomplete; review before using)" else "AI draft (review before using)", draft, { draft = it }, singleLine = false, minLines = 4)
                        SecondaryButton("Use this draft for ${f.optString("label").lowercase()}") { before = key to v; edits?.dirty = true; set(draft); draftFor = null; draft = ""; draftIncomplete = false }
                    }
                }
                before?.takeIf { it.first == key }?.let { (_, old) -> SecondaryButton("Restore my previous ${f.optString("label").lowercase()}") { edits?.dirty = true; set(old); before = null } }
            }
            ErrorText(error)
            PrimaryButton("Save", busy = busy, missing = stillNeeded(missingNames("Title" to title.isBlank()))) {
                if (busy) return@PrimaryButton
                // 4.45.0: the server's own field rules, checked before sending, so a slip is said at once and on its field.
                atValidation(fields.filter { it.optString("key") !in locked }, map)?.let { (k, m) -> fieldErrors = mapOf(k to m); error = m; return@PrimaryButton }
                scope.launchSave({ busy = it }, { error = it }) {
                    fieldErrors = emptyMap()
                    val vals = JSONObject()
                    map.forEach { (k, x) -> vals.put(k, if (fields.firstOrNull { it.optString("key") == k }?.optString("type") == "money") (atMoney(x) ?: x.trim()) else x.trim()) }
                    val b = JSONObject().put("kind", kind).put("id", id).put("version", rec.optInt("version")).put("title", title.trim()).put("status", status).put("values", vals)
                    try {
                        if (id == 0) api.callOnce("at_save", b, newKey, { newKey = it }, "the record") else api.call("at_save", body = b)
                    } catch (e: ApiException) {
                        val m = e.message ?: ""
                        // The field whose label the message starts with (the longest, so "Due date" wins over "Due").
                        val labels = fields.map { it.optString("key") to it.optString("label") } + listOf("title" to "Title", "status" to "Status")
                        labels.filter { (_, l) -> l.isNotEmpty() && m.startsWith(l) }.maxByOrNull { it.second.length }?.let { (k, _) -> fieldErrors = mapOf(k to m) }
                        throw e
                    }
                    Flash.pending = atSavedWords(kind)
                    nav.popBackStack()
                }
            }
        }
    }
}
