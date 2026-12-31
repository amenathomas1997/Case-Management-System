package org.casemanagement.app.ui

import android.content.Intent
import android.net.Uri
import androidx.compose.foundation.focusable
import androidx.compose.foundation.relocation.bringIntoViewRequester
import androidx.compose.material3.Text
import androidx.compose.ui.focus.focusRequester
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.text.input.KeyboardType
import androidx.navigation.NavHostController
import org.casemanagement.app.Api
import org.casemanagement.app.ApiException
import org.casemanagement.app.NoteItem
import org.casemanagement.app.parseClientDetail
import org.casemanagement.app.parseClientHistory
import org.casemanagement.app.parseClients
import org.casemanagement.app.parseTracks
import kotlinx.coroutines.launch
import org.casemanagement.app.objects
import org.casemanagement.app.str
import org.casemanagement.app.zoneWords
import org.casemanagement.app.listTotal
import org.casemanagement.app.countLabel

/** The client list, searched on the server as on the website. 4.35.0: with the website's filters. */
@Composable
fun ClientsScreen(api: Api, nav: NavHostController) {
    var q by rememberSaveable { mutableStateOf("") }
    var search by rememberSaveable { mutableStateOf("") }
    // 4.35.0: the filters (the caseload is null until chosen here: the server then uses the remembered one).
    var fStatus by rememberSaveable { mutableStateOf("") }
    var fWho by rememberSaveable { mutableStateOf<String?>(null) }
    var fType by rememberSaveable { mutableStateOf("") }
    var fAgency by rememberSaveable { mutableStateOf("") }
    var fSchool by rememberSaveable { mutableStateOf("") }
    var fOffice by rememberSaveable { mutableStateOf("") }
    var filtersOpen by rememberSaveable { mutableStateOf(false) }
    var applied by remember { androidx.compose.runtime.mutableIntStateOf(0) }
    var filterError by remember { mutableStateOf<String?>(null) }
    // The filter lists and the caseload in use, from the last reply that had them.
    var filterInfo by remember { mutableStateOf<org.json.JSONObject?>(null) }
    val scope = androidx.compose.runtime.rememberCoroutineScope()
    val filters = mapOf("status" to fStatus, "who" to fWho, "type" to fType, "agency" to fAgency, "school" to fSchool, "office" to fOffice)
    val whoDefault = if (api.scoped) "me" else ""
    val shownWho = fWho ?: filterInfo?.str("who") ?: whoDefault
    // The caseload counts as a filter whenever it is not Everyone's clients (as the iPhone app).
    val on = filtersOnCount(filters + ("who" to shownWho), "")
    val query = clientsQuery(filters, search)
    // The whole list is kept on the phone for reading without a signal (a search or a filter is not).
    val state = rememberLoaded(query.toString()) {
        // 4.29.0: with the server's total, so a list cut at its limit says so.
        val (r, at) = if (search.isEmpty() && filtersOnCount(filters, whoDefault) == 0) api.callCached("clients", query, cacheKey = "clients") else api.call("clients", query) to null
        r.optJSONObject("filters")?.let { filterInfo = it }
        parseClients(r).let { l -> Triple(l, listTotal(r, l.size), at) }
    }
    Page {
        // The server searches the name, email and phone (4.29.0), as the hint says.
        Field("Search clients", q, { q = it }, hint = "name, phone or email")
        SecondaryButton("Search") { search = q.trim() }
        // 4.35.0: only from a server that sends the filters (an older one has none).
        if (filterInfo != null) SecondaryButton(if (on > 0) "Filters, $on on" else "Filters") { filterError = null; filtersOpen = true }
        SecondaryButton("Add a client") { nav.navigate("clientEdit/0") }
        ErrorText(filterError)
        Show(state, "clients") { (list, total, savedAt) ->
            OfflineCopyNotice(savedAt)
            Announce(if (search.isNotEmpty()) (if (total > list.size) "First ${list.size} of $total clients found" else "${list.size} ${if (list.size == 1) "client" else "clients"} found") else null,
                // 4.45.0 (W2-4): the count is on the status line while it is the count of what is searched for, not after.
                whileTrue = true)
            // 4.35.0: the count is said once after the filters are applied.
            if (applied > 0 && search.isEmpty()) Announce("$total ${if (total == 1) "client matches" else "clients match"} the filters.", key = "$applied:$total")
            Heading(clientsHeading(list.size, total, on > 0, search))
            clientsCutText(list.size, total, on > 0)?.let { Text(it) }
            if (list.isEmpty()) Text("No clients found.")
            list.forEach { c ->
                ListRow(listOf(c.name, c.status, c.phone ?: ""), onClick = { nav.navigate("client/${c.id}") })
            }
        }
    }
    val info = filterInfo
    if (filtersOpen && info != null) ClientFiltersDialog(info, filters + ("who" to shownWho), offices = info.optJSONArray("offices").objects(),
        whoDefault = whoDefault, onApply = { f ->
            filtersOpen = false; filterError = null
            val who = f["who"] ?: whoDefault
            fun apply() {
                fStatus = f["status"] ?: ""; fType = f["type"] ?: ""; fAgency = f["agency"] ?: ""; fSchool = f["school"] ?: ""; fOffice = f["office"] ?: ""
                if (who != shownWho || fWho != null) fWho = who
                applied++
            }
            // The caseload is remembered for the website too (the same setting), as the website's filter form does.
            if (who != shownWho) scope.launch {
                try { api.call("clients_filter", body = org.json.JSONObject().put("who", who)) } catch (e: ApiException) { filterError = e.message }
                apply()
            } else apply()
        }, onCancel = { filtersOpen = false })
}

/** 4.35.0: the website's client list filters, in its order. */
@Composable
private fun ClientFiltersDialog(info: org.json.JSONObject, current: Map<String, String?>, offices: List<org.json.JSONObject>, whoDefault: String,
                                onApply: (Map<String, String>) -> Unit, onCancel: () -> Unit) {
    var status by rememberSaveable { mutableStateOf(current["status"] ?: "") }
    var who by rememberSaveable { mutableStateOf(current["who"] ?: whoDefault) }
    var type by rememberSaveable { mutableStateOf(current["type"] ?: "") }
    var agency by rememberSaveable { mutableStateOf(current["agency"] ?: "") }
    var school by rememberSaveable { mutableStateOf(current["school"] ?: "") }
    var office by rememberSaveable { mutableStateOf(current["office"] ?: "") }
    fun list(key: String) = info.optJSONArray(key)?.let { a -> List(a.length()) { a.optString(it) } }?.filter { it.isNotEmpty() } ?: emptyList()
    val whoChoices = info.optJSONArray("who_choices").objects().map { it.optString("value") to it.optString("label") }
    FormDialog("Filters", "Apply filters", busy = false, onSave = {
        onApply(mapOf("status" to status, "who" to who, "type" to type, "agency" to agency, "school" to school.trim(), "office" to office))
    }, onCancel = onCancel) {
        Choice("Case status", status, listOf("" to "All statuses") + list("statuses").map { it to it }) { status = it }
        if (whoChoices.isNotEmpty()) Choice("Caseload", who, whoChoices + listOfNotNull((who to who).takeIf { p -> whoChoices.none { it.first == p.first } })) { who = it }
        Choice("Client type", type, listOf("" to "All types") + list("types").map { it to it }) { type = it }
        Choice("Funding agency", agency, listOf("" to "All agencies") + list("agencies").map { it to it }) { agency = it }
        Field("School", school, { school = it }, hint = "contains")
        if (offices.isNotEmpty()) Choice("Office", office, listOf("" to "All offices") + offices.map { it.optInt("id").toString() to it.optString("name") }) { office = it }
        // Clears every filter and shows the list at once (the caseload goes back to the account's default).
        SecondaryButton("Clear filters") {
            onApply(mapOf("status" to "", "who" to whoDefault, "type" to "", "agency" to "", "school" to "", "office" to ""))
        }
    }
}

/** One client: contact details, training tracks with their hours, and case notes. */
@Composable
fun ClientScreen(api: Api, nav: NavHostController, id: Int) {
    val context = LocalContext.current
    val state = rememberLoaded(id) { api.callCached("client", mapOf("id" to id.toString()), "client.$id").also { (r, at) -> if (at == null) api.noteClientDetail(r) } }
    var linkError by remember { mutableStateOf<String?>(null) }
    var notice by remember { mutableStateOf<String?>(null) }
    var portalAsk by remember { mutableStateOf(false) }
    // 4.28.0: the portal link is emailed once even when a reply was lost (see sendOnce).
    var portalKey by rememberSaveable { mutableStateOf("") }
    var consentAsk by remember { mutableStateOf(false) }
    val scope = androidx.compose.runtime.rememberCoroutineScope()
    // 4.45.0: the guardian consent as it is now, on the record itself (as the iPhone app). A refusal
    // (no permission, a server without it) leaves the section out; a read that got no answer says so
    // in the section, with Try again, so the way to ask for consent does not silently go.
    var consentUnread by remember(id) { mutableStateOf(false) }
    var consentRetried by remember(id) { mutableStateOf(false) }
    val consentState = rememberLoaded(id) {
        try { api.call("request_consent", mapOf("client_id" to id.toString())).also { consentUnread = false } }
        catch (e: ApiException) { if (e.status == 401) throw e; consentUnread = consentReadFailed(e.status, e.network); null }
    }
    var consentWithdraw by rememberSaveable { mutableStateOf(false) }
    var consentBusy by remember { mutableStateOf(false) }
    // 4.45.0: opened from Documentation review, the flagged note is shown open and takes focus.
    val flaggedNote = rememberSaveable(id) { NoteFocus.take(id) }
    val view = androidx.compose.ui.platform.LocalView.current
    var flaggedSaid by rememberSaveable { mutableStateOf(false) }
    // 4.35.0: older notes loaded under the newest 50 (kept while the screen is open; a reload of the
    // record drops them, and says so once). Not kept across process death: a page of notes is too
    // large for the saved state.
    var olderNotes by remember(id) { mutableStateOf<List<NoteItem>>(emptyList()) }
    var olderBusy by remember { mutableStateOf(false) }
    var olderError by remember { mutableStateOf<String?>(null) }
    var olderSaid by remember { mutableStateOf<String?>(null) }
    var lastTotal by remember { androidx.compose.runtime.mutableIntStateOf(-1) }
    androidx.compose.runtime.LaunchedEffect(state.data) {
        val r = state.data?.first ?: return@LaunchedEffect
        val total = r.optInt("notes_total", -1)
        // A reload keeps the older notes already loaded (the newest page is merged over them). Only when
        // notes were removed meanwhile are they dropped, and that is said once unless a save's message is showing.
        if (olderNotes.isNotEmpty() && lastTotal >= 0 && total in 0 until lastTotal) {
            olderNotes = emptyList()
            if (notice == null && Flash.message == null) olderSaid = "The notes were refreshed. Load older notes again if you need them."
        }
        lastTotal = total
    }
    Announce(olderSaid)
    Show(state, "the client") { (r, savedAt) ->
        val detail = parseClientDetail(r) ?: return@Show
        val c = detail.raw
        Page {
            Heading(detail.name, large = true)
            ScreenTitle(detail.name)
            OfflineCopyNotice(savedAt)
            // 4.35.0: as the website, the On Hold reason and return date come first.
            if (detail.status == "On Hold") onHoldLine(c.str("on_hold_reason"), c.str("on_hold_until"))?.let { ListRow(listOf(it)) }
            ListRow(listOf("Status: " + detail.status))
            // 4.34.0: as the website's client page.
            c.str("client_type")?.let { ListRow(listOf("Client type: $it")) }
            c.str("dob")?.let { ListRow(listOf("Date of birth: " + dayText(it))) }
            // 4.35.0: attendance and vision, as the website's Demographics.
            attendanceText(c.optJSONObject("attendance") ?: r.optJSONObject("attendance"))?.let { ListRow(listOf(it)) }
            visionText(c.str("vision_status"), if (c.has("vision_onset_age") && !c.isNull("vision_onset_age")) c.optInt("vision_onset_age") else null)?.let { ListRow(listOf(it)) }
            c.str("ipe_date")?.let { ListRow(listOf("IPE date: " + dayText(it) + (c.str("ipe_amended_on")?.let { a -> ", amended " + dayText(a) } ?: ""))) }
            detail.phone?.let { p -> ListRow(listOf("Phone: $p"), action = "call", onClick = {
                if (!openLink(context, Intent(Intent.ACTION_DIAL, Uri.parse("tel:" + p.filter { it.isDigit() || it == '+' })))) linkError = "This phone has no app for calls."
            }) }
            detail.email?.let { e -> ListRow(listOf("Email: $e"), action = "write an email", onClick = {
                if (!openLink(context, Intent(Intent.ACTION_SENDTO, Uri.parse("mailto:" + Uri.encode(e))))) linkError = "This phone has no email app."
            }) }
            NoticeText(notice)
            ErrorText(linkError)
            // 4.45.0: the address opens directions, and the counselor's and guardian's phone and email are links, as on the iPhone.
            c.str("address")?.let { a ->
                val maps = mapsLink(a)
                if (maps == null) ListRow(listOf("Address: $a"))
                else ListRow(listOf("Address, directions: $a"), action = "get directions", onClick = {
                    if (!openLink(context, Intent(Intent.ACTION_VIEW, Uri.parse(maps)))) linkError = "No maps app on this phone can show directions."
                })
            }
            c.str("state")?.let { code -> ListRow(listOf("State: " + (US_STATES.firstOrNull { it.first == code }?.second ?: code))) }
            zoneWords(c.str("time_zone"))?.let { ListRow(listOf("Time zone: $it")) }
            c.str("office")?.let { ListRow(listOf("Office: $it")) }
            c.str("school")?.let { ListRow(listOf("School: $it")) }
            c.str("vr_case_number")?.let { ListRow(listOf("VR case number: $it")) }
            c.str("ipe_goal")?.let { ListRow(listOf("IPE goal: $it")) }
            val callRow: @Composable (String, String) -> Unit = { label, p ->
                val tel = telLink(p)
                if (tel == null) ListRow(listOf("$label: $p"))
                else ListRow(listOf("$label: $p"), action = "call", onClick = { if (!openLink(context, Intent(Intent.ACTION_DIAL, Uri.parse(tel)))) linkError = "This phone has no app for calls." })
            }
            val mailRow: @Composable (String, String) -> Unit = { label, e ->
                ListRow(listOf("$label: $e"), action = "write an email", onClick = {
                    if (!openLink(context, Intent(Intent.ACTION_SENDTO, Uri.parse("mailto:" + Uri.encode(e))))) linkError = "This phone has no email app."
                })
            }
            c.str("guardian_name")?.let { g -> ListRow(listOf("Guardian: $g")) }
            c.str("guardian_phone")?.let { callRow("Guardian phone", it) }
            c.str("guardian_email")?.let { mailRow("Guardian email", it) }
            c.str("counselor_name")?.let { n -> ListRow(listOf("Vocational rehabilitation (VR) counselor: $n", c.str("counselor_agency") ?: "")) }
            c.str("counselor_phone")?.let { callRow("Counselor phone", it) }
            c.str("counselor_email")?.let { mailRow("Counselor email", it) }
            val a11y = listOfNotNull(c.str("a11y_format")?.let { "Prefers $it" }, c.str("a11y_primary_tech"), c.str("a11y_contact")?.let { "Contact by $it" })
            if (a11y.isNotEmpty()) ListRow(listOf("Accessibility: " + a11y.joinToString(", ")))
            if (c.optBoolean("a11y_screen_reader")) ListRow(listOf("Uses a screen reader"))
            c.str("a11y_notes")?.let { ListRow(listOf("Accessibility notes: $it")) }
            c.str("preferred_language")?.let { l -> if (l == "es") ListRow(listOf("Preferred language: Spanish")) }
            c.str("created_at")?.let { ListRow(listOf("Client since " + dayText(it))) }
            if (detail.customFields.isNotEmpty()) {
                Heading("More details")
                detail.customFields.forEach { (label, value) -> ListRow(listOf("$label: $value")) }
            }

            PrimaryButton("Add a case note") { nav.navigate("note/$id") }
            // 4.45.0: hours from the record, on whichever of the client's tracks is chosen there (as the iPhone app).
            if (api.can("clients")) SecondaryButton("Log hours") { nav.navigate("hours/$id/0") }
            SecondaryButton("Documents and homework") { nav.navigate("docs/$id") }
            SecondaryButton("Edit client details") { nav.navigate("clientEdit/$id") }
            SecondaryButton("Message") { nav.navigate("thread/$id") }
            val waiting = detail.signaturesWaiting
            // A server before 4.25.0 has neither (its client detail has no device_counts).
            if (detail.has425) {
                SecondaryButton("Documents to sign" + if (waiting > 0) " ($waiting waiting)" else "") { nav.navigate("signatures/$id") }
                SecondaryButton("Request a release") { nav.navigate("release/$id") }
            }
            if (detail.email != null) SecondaryButton("Email a new portal link") { portalAsk = true }
            // 4.37.0 (S14, S18): letters from the record, and its timeline (from a server that has them).
            if (api.can("clients") && (c.has("portal_link") || r.has("portal_link"))) SecondaryButton("Write a letter") { nav.navigate("letters/$id") }
            SecondaryButton("Status history") { nav.navigate("history/$id") }
            if (c.has("portal_link") || r.has("portal_link")) ListRow(listOf("Timeline"), action = "open it", onClick = { nav.navigate("timeline/$id") })
            if (listOf("recommend", "progress", "intake", "draft", "remediate").any { api.aiHas(it) }) SecondaryButton("AI help for this client") { nav.navigate("clientAi/$id") }
            if (api.can("clients") && api.aiHas("briefing")) SecondaryButton("AI case briefing") { nav.navigate("briefing/$id") }
            if (api.aiHas("voice") && api.can("clients")) SecondaryButton("Voice assistant") { nav.navigate("voice/$id/" + android.net.Uri.encode(detail.name.ifEmpty { "-" })) }
            SecondaryButton("Tech assessments") { nav.navigate("assessments/$id") }
            SecondaryButton("Scored assessments") { nav.navigate("scoredList/$id") }
            SecondaryButton("Curriculum competencies") { nav.navigate("competency/$id") }
            // 4.49.0: the client's whole file as a ZIP (the website's Client file download), and for an administrator
            // the record-keeping part of the website's client page (legal hold, purge), each with its page's permission.
            // Not offered for the copy kept on this phone with no signal: both need the server.
            if (savedAt == null && pagesOffered(api) && api.can("clients")) {
                Heading(org.casemanagement.app.PageRules.CLIENT_RECORDS_HEADING)
                PageDownloadButton(api, org.casemanagement.app.PageRules.CLIENT_ZIP, "client_export", mapOf("id" to id.toString()), nav)
                if (org.casemanagement.app.AdminRules.entryShown(api.permsLoaded, api.perms))
                    PageOpenButton(nav, org.casemanagement.app.PageRules.CLIENT_ADMIN_STEPS, "client", mapOf("id" to id.toString()), org.casemanagement.app.PageRules.CLIENT_RECORDS_PART)
            }

            val tracks = detail.tracks
            Heading("Training tracks (${tracks.size})")
            if (tracks.isEmpty()) Text("No training tracks.")
            tracks.forEach { t ->
                val auth = t.authorizedHours
                val worked = t.hoursWorked
                ListRow(
                    listOf(t.title, t.status + (t.authNumber?.let { ", authorization $it" } ?: ""),
                        // 4.48.3: "Hours logged" by name, as the track's own list is headed.
                        if (auth > 0) "Hours logged: ${hoursText(worked)} of ${hoursText(auth)} authorized" + (t.expirationDate?.let { ", ends " + dayText(it) } ?: "") else "Hours logged: ${hoursText(worked)}. No authorization entered."),
                    action = "open it",
                    onClick = { nav.navigate("track/$id/${t.id}") },
                )
            }
            SecondaryButton("Add a training track") { nav.navigate("trackEdit/$id/0") }

            // 4.37.0 (S15, S17): each release's state and Record withdrawn, the privacy notice, and the portal link.
            ReleasesSection(api, id, r) { m -> notice = m; state.reload() }
            PrivacyNoticeSection(api, id, r) { m -> notice = m; state.reload() }
            PortalLinkSection(api, id, detail.name, r) { m -> notice = m; state.reload() }

            // 4.35.0: after closure, the outcome survey and the follow-up checks (from a server that sends them).
            (r.optJSONObject("after_closure") ?: c.optJSONObject("after_closure"))?.let { a ->
                if (afterClosureShown(a)) AfterClosureSection(api, id, detail.name, a, onChanged = { m -> notice = m; state.reload() })
            }

            // 4.45.0: the guardian consent as it stands (signed and until when, expired, withdrawn, requested), with
            // the request offered only when the server allows one, as the iPhone app's record.
            if (consentUnread && consentState.data == null) {
                Heading("Guardian consent")
                if (consentState.loading) Text("Loading the guardian consent…")
                else {
                    Text(CONSENT_NOT_LOADED)
                    SecondaryButton("Try again: guardian consent") { consentRetried = true; consentState.reload() }
                }
            }
            // The result of Try again, said once (the button that was pressed goes when the section is read).
            androidx.compose.runtime.LaunchedEffect(consentState.data, consentState.loading) {
                if (consentRetried && !consentState.loading) {
                    consentRetried = false
                    announce(null, if (consentState.data != null) "Guardian consent loaded." else CONSENT_NOT_LOADED)
                }
            }
            consentState.data?.let { cr ->
                val consent = cr.optJSONObject("consent")
                if (consent != null) {
                    Heading("Guardian consent")
                    Text(consentSummary(consent))
                    if (consentCanRequest(consent)) SecondaryButton(consentRequestLabel(consent)) { notice = null; consentAsk = true }
                    // 4.37.0 (S15): the signed consent shown can be recorded as withdrawn (only that one).
                    val signedId = listOf(cr, consent).firstNotNullOfOrNull { o -> if (o.has("signed_id") && !o.isNull("signed_id")) o.optInt("signed_id").takeIf { it > 0 } else null }
                    if (consent.optString("state") == "Signed" && signedId != null) {
                        SecondaryButton(if (consentBusy) "Recording…" else "Record consent withdrawn") { if (!consentBusy) consentWithdraw = true }
                        if (consentWithdraw) Confirm(consentWithdrawTitle(consent.str("signed_name") ?: "the guardian", shortDate(consent.str("signed_at"))), CONSENT_WITHDRAW_TEXT, "Record consent withdrawn", {
                            consentBusy = true; notice = null; linkError = null
                            scope.launch {
                                try {
                                    notice = api.call("withdraw_consent", body = org.json.JSONObject().put("client_id", id).put("consent_id", signedId)).optString("message")
                                        .ifEmpty { "Guardian consent recorded as withdrawn. Request a new consent when the guardian agrees again." }
                                } catch (e: ApiException) { linkError = e.message } finally { consentBusy = false; consentState.reload(); state.reload() }
                            }
                        }, { consentWithdraw = false })
                    }
                }
            }

            val notes = mergeNotePages(detail.notes, olderNotes)
            Heading(org.casemanagement.app.notesHeading(notes.size, detail.notesTotal))
            // 4.49.0: a note that was edited offers the note as it was before each edit ("Earlier versions (2): SUBJECT").
            val versionsOffered = caseworkOffered(api) && savedAt == null
            notes.forEach { n -> NoteRow(n, onEdit = { nav.navigate("note/$id/edit/${n.id}") }, onAddendum = { nav.navigate("note/$id/addendum/${n.id}") }, flagged = flaggedNote > 0 && n.id == flaggedNote,
                onVersions = if (versionsOffered && n.versions > 0) ({ nav.navigate("noteVersions/${n.id}") }) else null) }
            // The flagged note is not among the notes shown: said once, with where to find it.
            androidx.compose.runtime.LaunchedEffect(flaggedNote, detail.id) {
                if (flaggedNote > 0 && !flaggedSaid && detail.notes.none { it.id == flaggedNote }) { flaggedSaid = true; kotlinx.coroutines.delay(600); announce(view, FLAGGED_NOTE_OLDER) }
            }
            // 4.35.0: the older notes, a page at a time, as the iPhone app.
            if (detail.notesTotal > notes.size && savedAt == null) {
                SecondaryButton(if (olderBusy) "Loading older notes…" else olderNotesLabel(detail.notesTotal, notes.size)) {
                    if (olderBusy) return@SecondaryButton
                    olderBusy = true; olderError = null; olderSaid = null
                    scope.launch {
                        try {
                            val page = parseClientDetail(api.call("client", mapOf("id" to id.toString(), "notes_offset" to notes.size.toString())))?.notes ?: emptyList()
                            val merged = mergeNotePages(notes, page)
                            olderNotes = merged.drop(detail.notes.size)
                            val added = merged.size - notes.size
                            olderSaid = if (added > 0) "$added older ${if (added == 1) "note" else "notes"} loaded." else "No older notes were found."
                        } catch (e: ApiException) { olderError = e.message } finally { olderBusy = false }
                    }
                }
                Announce(if (olderBusy) "Loading older notes…" else null, key = olderBusy)
                ErrorText(olderError)
            }
        }
        if (portalAsk) Confirm("Email a new portal link?", portalConfirm(r, "A new link to the client portal is emailed to ${detail.email ?: ""}. Any earlier link stops working."), "Email the link", {
            notice = null; linkError = null
            scope.launch {
                try { notice = api.callOnce("send_portal_link", org.json.JSONObject().put("client_id", id), portalKey, { portalKey = it }, "the portal link").optString("message").ifEmpty { "Portal link emailed." }; state.reload() }
                catch (e: ApiException) { linkError = e.message }
            }
        }, { portalAsk = false })
        if (consentAsk) consentState.data?.let { cr ->
            ConsentDialog(api, id, cr, onDone = { m -> consentAsk = false; notice = m; consentState.reload(); state.reload() }, onCancel = { consentAsk = false })
        }
    }
}

/**
 * Guardian consent (client.php's request form): its state now, and a request emailed to the guardian.
 * 4.45.0, as the iPhone app: it asks before sending (naming the address), and the guardian details
 * typed are kept on this phone until the request is sent or discarded.
 */
@Composable
private fun ConsentDialog(api: Api, clientId: Int, status: org.json.JSONObject, onDone: (String) -> Unit, onCancel: () -> Unit) {
    // The consent as reloaded after a colleague's request arrived meanwhile (4.34.0).
    var reloaded by remember { mutableStateOf<org.json.JSONObject?>(null) }
    val r = reloaded ?: status
    val consent = r.optJSONObject("consent")
    val loadedName = status.optString("guardian_name")
    val loadedEmail = status.optString("guardian_email")
    val draft = rememberDraft(api, consentDraftKey(clientId))
    // 4.45.0: put back against the guardian details as they are now (Drafts.kt, mergeDraft), so a newer change made
    // elsewhere is not undone unsaid: a box not changed here shows the newer value, and a clash is said.
    val merged = remember(draft) { mergeDraft(draft.initial, mapOf("name" to loadedName, "email" to loadedEmail)) }
    var name by rememberSaveable { mutableStateOf(if (draft.initial.isEmpty()) loadedName else merged.fields["name"] ?: loadedName) }
    var email by rememberSaveable { mutableStateOf(if (draft.initial.isEmpty()) loadedEmail else merged.fields["email"] ?: loadedEmail) }
    var busy by remember { mutableStateOf(false) }
    var error by remember { mutableStateOf<String?>(null) }
    // 4.34.0: each refusal on its field (guardian_name, guardian_email).
    var fieldErrors by remember { mutableStateOf<Map<String, String>>(emptyMap()) }
    var idem by rememberSaveable { mutableStateOf("") }
    var confirming by rememberSaveable { mutableStateOf(false) }
    var needsReload by rememberSaveable { mutableStateOf(false) }
    val scope = androidx.compose.runtime.rememberCoroutineScope()
    val canRequest = consentCanRequest(consent)
    draft.Keep(mapOf("name" to name, "email" to email) + merged.base, changed = name != loadedName || email != loadedEmail)
    FormDialog(consentFormTitle(consent), CONSENT_SEND_LABEL, busy,
        enabled = canRequest && !needsReload, onSave = {
            val bad = consentFormCheck(name, email)
            fieldErrors = bad?.let { mapOf(it) } ?: emptyMap()
            error = bad?.second
            if (bad == null) confirming = true
        }, onCancel = { draft.discard(); onCancel() }) {
        DraftRestoredNotice(draft, CONSENT_RESTORED + if (merged.conflict) CHANGED_ELSEWHERE else "")
        Text(consentSummary(consent))
        if (!canRequest) Text("A new request is offered 30 days before the consent ends.")
        else {
            Text(CONSENT_REPLACES_TEXT)
            Field("Guardian name", name, { name = it }, required = true, error = fieldErrors["guardian_name"])
            Field("Guardian email", email, { email = it }, keyboard = KeyboardType.Email, required = true, autoCorrect = false, error = fieldErrors["guardian_email"])
        }
        ErrorText(error)
        if (needsReload) SecondaryButton("Reload the consent as it is now") {
            scope.launch {
                try { reloaded = api.call("request_consent", mapOf("client_id" to clientId.toString())); needsReload = false; error = null }
                catch (e: ApiException) { error = "The consent could still not be reloaded. Check your connection and try again." }
            }
        }
    }
    // As the website asks before sending.
    if (confirming) Confirm(consentSendQuestion(email), "", CONSENT_SEND_LABEL, {
        fieldErrors = emptyMap()
        scope.launchSave({ busy = it }, { error = it }) {
            // 4.28.0: the consent form is emailed once even when a reply was lost (see sendOnce).
            // 4.34.0: consent_seen names the request this form showed, so a colleague's newer one is not replaced.
            val b = org.json.JSONObject().put("client_id", clientId).put("guardian_name", name.trim()).put("guardian_email", email.trim())
            // Only from a server that sends pending_id (an older one would refuse every resend).
            if (consent?.has("pending_id") == true && !consent.isNull("pending_id")) b.put("consent_seen", consent.optInt("pending_id"))
            // 4.45.0: sent, and its draft removed, in the scope that outlives this screen (Saving.kt, finishTogether); the
            // retry key is kept with the draft, so the same request sent again after the screen was left is emailed once.
            val res = try {
                api.writeAndSettle("Consent request to " + email.trim(), said = { it.optString("message").ifEmpty { "Consent form emailed." } }, settled = { draft.clear() }) {
                    api.callOnce("request_consent", b, idem.ifEmpty { draft.retryKey }, { idem = it; draft.keepRetryKey(it) }, "the consent request")
                }
            } catch (e: ApiException) {
                // Someone sent a request meanwhile: the form shows it now, and Send stays off until it has.
                if (e.status == 409) {
                    needsReload = true
                    try { reloaded = api.call("request_consent", mapOf("client_id" to clientId.toString())); needsReload = false } catch (x: ApiException) { }
                }
                if (e.status == 422) fieldErrors = serverFieldErrors(e.reply) ?: emptyMap()
                throw e
            }
            onDone(res.optString("message").ifEmpty { "Consent form emailed." })
        }
    }, { confirming = false })
}

/** A client's status changes, newest first (client.php's history tab). */
@Composable
fun StatusHistoryScreen(api: Api, clientId: Int) {
    val state = rememberLoaded(clientId) { parseClientHistory(api.call("client_history", mapOf("client_id" to clientId.toString()))) }
    Show(state, "the status history") { list ->
        Page {
            Heading("Status changes (${list.size})")
            if (list.isEmpty()) Text("No status changes recorded.")
            list.forEach { h ->
                ListRow(listOf(h.newStatus + (h.oldStatus?.let { ", from $it" } ?: ""),
                    whenText(h.changedAt) + ", by " + h.changedBy, h.note ?: ""))
            }
        }
    }
}

@OptIn(androidx.compose.foundation.ExperimentalFoundationApi::class)
@Composable
private fun NoteRow(n: NoteItem, onEdit: () -> Unit = {}, onAddendum: () -> Unit = {}, flagged: Boolean = false, onVersions: (() -> Unit)? = null) {
    // 4.45.0: the note flagged in Documentation review opens by itself, is marked, scrolls into view, and (with
    // TalkBack on) takes focus, as the iPhone app moves VoiceOver to it.
    var open by remember { mutableStateOf(flagged) }
    if (flagged) {
        val focus = remember { androidx.compose.ui.focus.FocusRequester() }
        val bring = remember { androidx.compose.foundation.relocation.BringIntoViewRequester() }
        val reader = rememberScreenReaderOn()
        androidx.compose.runtime.LaunchedEffect(Unit) {
            kotlinx.coroutines.delay(600)
            try { bring.bringIntoView(); if (reader) { focus.requestFocus(); ScreenFocus.claim() } } catch (e: IllegalStateException) { /* not placed yet */ }
        }
        Text(FLAGGED_NOTE_LABEL + ": " + n.subject, fontWeight = androidx.compose.ui.text.font.FontWeight.SemiBold,
            modifier = androidx.compose.ui.Modifier.bringIntoViewRequester(bring).focusRequester(focus).focusRing().focusable(reader))
    }
    // 4.35.0: the format, the track and who edited it, as the website's note rows.
    val head = noteRowLines(n)
    ListRow(head, action = if (open) "close the note" else "read the note", state = if (open) "expanded" else "collapsed", onClick = { open = !open })
    if (open) {
        Text(n.body)
        // 4.34.0: as on the website, an editable note can be edited; a locked one takes an addendum.
        if (n.canEdit) SecondaryButton("Edit note: ${n.subject}", onClick = onEdit)
        if (n.locked) SecondaryButton("Add addendum to ${n.subject}", onClick = onAddendum)
        if (onVersions != null) SecondaryButton(org.casemanagement.app.CaseworkWords.versionsButton(n.versions, n.subject), onClick = onVersions)
    }
}

/** 4.35.0: Generate structured note with nothing to work from (the iPhone app's words). */
const val GENERATE_NOTHING = "Rough notes: type or dictate your rough notes here, or in the note's own boxes above, then choose Generate structured note."

/**
 * 4.35.0: one of a client's notes, paging back through the record 50 at a time until it is found
 * (the editor can open a note older than the newest 50). Null when it is not on the record.
 */
suspend fun findClientNote(api: Api, clientId: Int, noteId: Int): NoteItem? {
    var offset = 0
    while (true) {
        val r = api.call("client", if (offset == 0) mapOf("id" to clientId.toString()) else mapOf("id" to clientId.toString(), "notes_offset" to offset.toString()))
        val d = parseClientDetail(r) ?: return null
        d.notes.firstOrNull { it.id == noteId }?.let { return it }
        offset += d.notes.size
        if (d.notes.isEmpty() || offset >= d.notesTotal || offset > 5000) return null
    }
}

val NOTE_LABELS = mapOf(
    "BIRP" to listOf("Behavior", "Intervention", "Response", "Plan"),
    "PAIP" to listOf("Purpose", "Assessment", "Intervention", "Plan"),
    "SOAP" to listOf("Subjective", "Objective", "Assessment", "Plan"),
)

/**
 * A case note, as on the website: free text, or BIRP, PAIP or SOAP sections. With AI drafting on,
 * a written note can be cleaned up, and sections drafted from rough notes, with homework the notes
 * mention; staff review everything before saving. With no signal it is kept and sent later.
 * 4.34.0: [editNoteId] edits a saved note (update_note); [addendumTo] adds an addendum to a locked
 * one. An edit refused because the note just locked becomes an addendum, keeping the text.
 */
@Composable
fun AddNoteScreen(api: Api, nav: NavHostController, clientId: Int, trackId: Int = 0, sessionId: Int = 0, presetSubject: String = "",
                  editNoteId: Int = 0, addendumTo: Int = 0) {
    // 4.38.0 (T16): the website's built-in list (with Phone Call) when the server sent none.
    val baseTypes = api.formList("note_types", noteTypeFallback())
    // 4.45.0: a new note's (or an addendum's) unsaved text is kept on this phone as it is typed, as the iPhone
    // app does, and put back when the same note is opened again. An edit of a saved note keeps none.
    // 4.45.0: the session recording this note is written from (Recording.kt), if any. Its transcript
    // goes into the rough notes box; a long one is kept with the recording, not in the saved screen state.
    var recordingId by rememberSaveable { mutableStateOf(if (editNoteId == 0 && addendumTo == 0) RecordingHandoff.take() else null) }
    // A draft typed from another unsaved recording of this client stays that recording's (noteDraftKeyFor); chosen once, as the form opens.
    val draftKey = rememberSaveable {
        noteDraftKeyFor(api.drafts, noteDraftKey(clientId, sessionId, editNoteId, addendumTo), recordingId) { id -> api.recordings.load(id)?.let { !it.noteSaved } == true }
    }
    val draft = rememberDraft(api, draftKey, use = editNoteId == 0)
    val kept = draft.initial.takeIf { noteDraftTyped(it) } ?: emptyMap()
    var type by rememberSaveable { mutableStateOf(if (addendumTo > 0) "Addendum" else kept["note_type"]?.takeIf { it in baseTypes } ?: baseTypes.first()) }
    var format by rememberSaveable { mutableStateOf(kept["note_format"]?.takeIf { it == "free" || it in NOTE_LABELS } ?: "free") }
    // 4.31.0: a session's note starts with its subject ("Session on Oct 20") and is linked to the session.
    var subject by rememberSaveable { mutableStateOf(kept["subject"]?.takeIf { it.isNotBlank() } ?: presetSubject) }
    val forSession = sessionId > 0
    var body by rememberSaveable { mutableStateOf(kept["body"].orEmpty()) }
    var original by rememberSaveable { mutableStateOf<String?>(null) }
    var sections by rememberSaveable { mutableStateOf(List(4) { kept["sec${it + 1}"].orEmpty() }) }
    var sectionsBefore by rememberSaveable { mutableStateOf<List<String>?>(null) }
    // 4.49.1: the server's warning with a clean-up or a Format with AI draft that still uses he or she: shown
    // just above the box the draft went into, and said once with the result. It goes when the person's own text is put back.
    var cleanupWarning by rememberSaveable { mutableStateOf<String?>(null) }
    var formatWarning by rememberSaveable { mutableStateOf<String?>(null) }
    // 4.45.0: or the recording the kept draft was being written from, while it is still on this phone and has no note.
    // Looked up off the main thread (the recording's details are opened with the phone's Keystore), once.
    var draftRecordingAsked by rememberSaveable { mutableStateOf(false) }
    // 4.49.0: the draft's recording is gone (deleted, or its note saved): the hours put back with the draft go too (below).
    var draftRecordingGone by remember { mutableStateOf(false) }
    androidx.compose.runtime.LaunchedEffect(Unit) {
        if (draftRecordingAsked) return@LaunchedEffect
        draftRecordingAsked = true
        val id = draft.initial["recording_id"]?.takeIf { it.isNotEmpty() && recordingId == null && editNoteId == 0 && addendumTo == 0 } ?: return@LaunchedEffect
        val usable = kotlinx.coroutines.withContext(kotlinx.coroutines.Dispatchers.IO) { try { api.recordings.load(id)?.let { !it.noteSaved } == true } catch (e: Exception) { false } }
        if (usable && recordingId == null) recordingId = id
        if (!usable) draftRecordingGone = true
    }
    var rough by rememberSaveable(stateSaver = androidx.compose.runtime.saveable.Saver<String, String>(
        // Written at once, where the system asks for the screen's state (it may end the app right after): not moved off the main thread.
        // One that could not be written (a full phone) goes in the screen's state when that can hold it; a longer one is still held with
        // the recording for as long as the app runs (RecordingStore.update), which a turned phone needs.
        save = { t -> val id = recordingId; if (t.length > ROUGH_STATE_LIMIT && id != null && (api.recordings.update(id) { it.copy(boxText = t) } != null || t.length > ROUGH_STATE_MOST)) ROUGH_KEPT_WITH_RECORDING else t },
        restore = { s -> if (s == ROUGH_KEPT_WITH_RECORDING) recordingId?.let { api.recordings.load(it)?.boxText } ?: "" else s })) { mutableStateOf("") }
    var roughError by remember { mutableStateOf<String?>(null) }
    // 4.35.0: the generated questions, homework items (with their edits) and ticks are kept across
    // rotation and process death, as the rest of the note.
    var questions by rememberSaveable(stateSaver = androidx.compose.runtime.saveable.Saver<List<String>, String>(
        save = { stringsToText(it) }, restore = { stringsFromText(it) })) { mutableStateOf(emptyList()) }
    var homework by rememberSaveable(stateSaver = androidx.compose.runtime.saveable.Saver<List<org.json.JSONObject>, String>(
        save = { homeworkToText(it) }, restore = { homeworkFromText(it) })) { mutableStateOf(emptyList()) }
    var include by rememberSaveable(stateSaver = androidx.compose.runtime.saveable.Saver<Set<Int>, String>(
        save = { org.casemanagement.app.idsToText(it) }, restore = { org.casemanagement.app.idsFromText(it) })) { mutableStateOf(emptySet()) }
    var hwTrack by rememberSaveable { mutableStateOf("") }
    // 4.34.0: a refused homework due date, on the homework row it belongs to.
    var homeworkErrors by remember { mutableStateOf<Map<Int, String>>(emptyMap()) }
    // 4.46.0 (SessionUpdates.kt): what the session also changes, drafted with the note and reviewed here: progress on
    // the client's goals, follow-up tasks, and a recording's hours. Kept across rotation and process death, as the homework.
    val rowsSaver = androidx.compose.runtime.saveable.Saver<List<org.json.JSONObject>, String>(
        save = { org.casemanagement.app.SessionUpdateRules.toText(it) }, restore = { org.casemanagement.app.SessionUpdateRules.fromText(it) })
    // 4.49.0: they are kept with the note's draft too (noteDraftWithUpdates), and come back with it after the app
    // closed: a new note only, and the hours only for the recording the draft was written from.
    val keptRows = if (editNoteId == 0 && addendumTo == 0) kept else emptyMap()
    val keptHours = noteDraftHoursApply(keptRows, recordingId)
    var goalUpdates by rememberSaveable(stateSaver = rowsSaver) { mutableStateOf(noteDraftRows(keptRows, DRAFT_GOALS)) }
    var noteTasks by rememberSaveable(stateSaver = rowsSaver) { mutableStateOf(noteDraftRows(keptRows, DRAFT_TASKS)) }
    // The hours as a list of none or one, so the same saver keeps them.
    var hoursRows by rememberSaveable(stateSaver = rowsSaver) { mutableStateOf(if (keptHours) noteDraftRows(keptRows, DRAFT_HOURS).take(1) else emptyList()) }
    var hoursNote by rememberSaveable { mutableStateOf<String?>(if (keptHours) keptRows[DRAFT_HOURS_NOTE] else null) }
    // 4.48.3: a recording's note was drafted, and with which track (0 none): choosing a track afterwards asks the
    // server for the recording's hours (session_hours_suggest), as the iPhone and Mac apps.
    var draftedRecording by rememberSaveable { mutableStateOf(keptHours && keptRows[DRAFT_DRAFTED_RECORDING] == "1") }
    var hoursTrackAsked by rememberSaveable { mutableStateOf(if (keptHours) keptRows[DRAFT_HOURS_TRACK_ASKED]?.toIntOrNull() ?: 0 else 0) }
    // What came back with the draft, for its notice (said once, with "restored").
    val rowsRestored = remember { noteUpdatesRestored(goalUpdates.size, noteTasks.size, hoursRows.isNotEmpty()).takeIf { keptRows.isNotEmpty() } }
    androidx.compose.runtime.LaunchedEffect(draftRecordingGone) {
        if (draftRecordingGone) { hoursRows = emptyList(); hoursNote = null; draftedRecording = false }
    }
    var updateErrors by remember { mutableStateOf<Map<String, String>>(emptyMap()) }
    // 4.34.0: "new", "edit" or "addendum"; the note edited or added to, and the track it is filed on.
    var mode by rememberSaveable { mutableStateOf(when { editNoteId > 0 -> "edit"; addendumTo > 0 -> "addendum"; else -> "new" }) }
    var parentId by rememberSaveable { mutableStateOf(if (addendumTo > 0) addendumTo else editNoteId) }
    var parentSubject by rememberSaveable { mutableStateOf("") }
    // 4.49.0: a note opened with no track takes the track kept with its draft (its hours are for that track).
    var noteTrack by rememberSaveable { mutableStateOf(if (trackId == 0) keptRows[DRAFT_TRACK]?.toIntOrNull() ?: 0 else trackId) }
    var noteVersion by rememberSaveable { mutableStateOf("") }
    var prefilled by rememberSaveable { mutableStateOf(editNoteId == 0 && addendumTo == 0) }
    // 4.34.0: a 409 conflict on an edit: Reload, and what was typed here kept below to copy.
    var conflictNote by rememberSaveable { mutableStateOf(false) }
    var reloading by remember { mutableStateOf(false) }
    var keptText by rememberSaveable { mutableStateOf<String?>(null) }
    val existing = rememberLoaded(clientId, editNoteId, addendumTo) {
        val wanted = if (editNoteId > 0) editNoteId else addendumTo
        if (wanted <= 0) null else findClientNote(api, clientId, wanted) ?: throw ApiException("That note could not be found on this client's record. It may have been removed.")
    }
    androidx.compose.runtime.LaunchedEffect(existing.data) {
        val n = existing.data ?: return@LaunchedEffect
        if (prefilled) return@LaunchedEffect
        prefilled = true
        parentSubject = n.subject
        if (mode == "edit") {
            subject = n.subject; type = n.noteType.ifEmpty { type }; format = n.noteFormat.takeIf { it in listOf("free", "BIRP", "PAIP", "SOAP") } ?: "free"
            if (format == "free") body = n.body else sections = List(4) { n.sections.getOrNull(it) ?: "" }
            noteTrack = n.trackId ?: 0; noteVersion = n.noteVersion ?: ""
        } else {
            // 4.45.0: a subject put back from the kept draft stays.
            if (subject.isBlank()) subject = org.casemanagement.app.addendumSubject(n.subject)
            type = "Addendum"
            // 4.35.0: an addendum is filed on its note's track unless it was opened from another.
            if (noteTrack == 0) noteTrack = n.trackId ?: 0
        }
    }
    val types = if (type.isNotEmpty() && type !in baseTypes) baseTypes + type else baseTypes
    val tracks = rememberLoaded(clientId) { if (api.can("clients")) api.call("tracks").optJSONArray("tracks").objects().filter { it.optInt("client_id") == clientId } else emptyList() }
    // 4.49.0: the track kept with a draft comes back only while it can still be chosen (as the iPhone app): one that
    // has since closed is taken off again once the client's tracks are read, so the note is not filed on it unseen.
    var trackFromDraft by rememberSaveable { mutableStateOf(trackId == 0 && noteTrack > 0) }
    androidx.compose.runtime.LaunchedEffect(tracks.data) {
        val active = tracks.data ?: return@LaunchedEffect
        if (trackFromDraft && !noteDraftTrackUsable(noteTrack, active.map { it.optInt("id") })) noteTrack = 0
        trackFromDraft = false
    }
    val idem = rememberSaveable { java.util.UUID.randomUUID().toString() }
    // 4.45.0: the key the note last went with and the fingerprint of what it went with (FormDraft.idemFor), kept with the form too.
    var lastTry by rememberSaveable { mutableStateOf("") }
    var busy by remember { mutableStateOf(false) }
    var aiBusy by remember { mutableStateOf(false) }
    var notice by remember { mutableStateOf<String?>(null) }
    var error by remember { mutableStateOf<String?>(null) }
    var bodyError by remember { mutableStateOf<String?>(null) }
    var presses by remember { androidx.compose.runtime.mutableIntStateOf(0) }
    val scope = androidx.compose.runtime.rememberCoroutineScope()
    val context = LocalContext.current
    val structured = format != "free"
    // 4.29.0: Back waits while the note is saving (it is sent or kept on the phone either way).
    HoldBackWhileSaving(busy)
    if (editNoteId == 0) {
        val autoSubject = if (addendumTo > 0) org.casemanagement.app.addendumSubject(parentSubject) else presetSubject
        // 4.49.0: with the reviewed goal progress, tasks and hours (a new note only).
        val draftFields = noteDraftFields(subject, autoSubject, body, sections, type, format, recordingId)
        draft.Keep(if (mode == "new") noteDraftWithUpdates(draftFields, goalUpdates, noteTasks, hoursRows, hoursNote, noteTrack, draftedRecording, hoursTrackAsked) else draftFields, changed = mode != "edit")
        // Back with a note typed asks first; Discard removes the kept draft too.
        DiscardDraftOnBack(draft, if (addendumTo > 0) "this addendum" else "this case note", busy)
    }
    if ((editNoteId > 0 || addendumTo > 0) && !prefilled) {
        Show(existing, "the note") { }
        return
    }
    Page {
        // 4.34.0: what this form does, when it is not a new note.
        when (mode) {
            "edit" -> Heading("Edit case note: $parentSubject")
            "addendum" -> Heading("Add addendum to: $parentSubject")
        }
        val about: @Composable () -> Unit = {
            Choice("Note type", type, types.map { it to it }) { type = it }
            Choice("Format", format, listOf("free" to "Free text", "BIRP" to "BIRP", "PAIP" to "PAIP", "SOAP" to "SOAP")) { format = it; bodyError = null }
            Field("Subject", subject, { subject = it }, required = true)
            // 4.35.0: any note can be filed on a track, as on the website (an addendum keeps its note's track).
            val active = tracks.data ?: emptyList()
            val trackOptions = listOf("0" to "General (not tied to a track)") + active.map { it.optInt("id").toString() to it.optString("title") } +
                listOfNotNull((noteTrack.toString() to (existing.data?.trackTitle ?: "Track $noteTrack")).takeIf { noteTrack > 0 && active.none { a -> a.optInt("id") == noteTrack } })
            Choice("Track", noteTrack.toString(), trackOptions) { noteTrack = it.toIntOrNull() ?: 0 }
        }
        // 4.31.0: opened from a completed session, the title ("Case note for Jane Doe, session on
        // Oct 20") is followed by the first thing to write; the type, format and the subject already
        // filled in come after it. Otherwise as before: type, format and subject first.
        if (!forSession) about()
        if (kept.isNotEmpty()) DraftRestoredNotice(draft, listOfNotNull(NOTE_RESTORED, rowsRestored).joinToString(" "))
        NoticeText(notice)
        // 4.34.0: the summary (an edit that became an addendum says so here) takes focus.
        ErrorText(error, focusKey = presses)
        if (mode == "edit" && conflictNote) SecondaryButton(if (reloading) "Reloading…" else "Reload the note, keeping my text below to copy") {
            if (reloading) return@SecondaryButton
            reloading = true
            val mine = org.casemanagement.app.typedNoteText(format, body, sections, NOTE_LABELS[format])
            scope.launch {
                try {
                    val n = findClientNote(api, clientId, parentId)
                        ?: throw ApiException("That note could not be read again. Open it on the website.")
                    keptText = mine
                    subject = n.subject; type = n.noteType.ifEmpty { type }; format = n.noteFormat.takeIf { it in listOf("free", "BIRP", "PAIP", "SOAP") } ?: "free"
                    if (format == "free") { body = n.body; sections = listOf("", "", "", "") } else { body = ""; sections = List(4) { n.sections.getOrNull(it) ?: "" } }
                    noteTrack = n.trackId ?: 0; noteVersion = n.noteVersion ?: ""
                    cleanupWarning = null; formatWarning = null
                    conflictNote = false; error = null
                    notice = "The note is read again with the other changes. Your text is below to copy; make your changes again, then save."
                } catch (e: ApiException) { error = e.message } finally { reloading = false }
            }
        }
        keptText?.let { k ->
            Heading("Your text, not saved")
            androidx.compose.foundation.text.selection.SelectionContainer { Text(k) }
            SecondaryButton("Copy my text") { copyText(context, k); notice = "Your text is copied." }
            SecondaryButton("Hide my text") { keptText = null }
        }
        if (!structured) {
            cleanupWarning?.let { Text(it) }
            Field("Note", body, { body = it; bodyError = null }, singleLine = false, minLines = 6, required = true, error = bodyError)
            if (api.aiHas("draft") && body.isNotBlank()) SecondaryButton(if (aiBusy) "Cleaning up… this can take up to a minute" else "Clean up with AI") {
                if (aiBusy) return@SecondaryButton
                val sent = body
                scope.launch {
                    aiBusy = true; error = null
                    try {
                        val r = api.call("ai_draft", body = org.json.JSONObject().put("type", "note").put("text", sent).put("client_id", clientId))
                        when {
                            r.optBoolean("truncated") -> notice = "This note is too long to clean up in one go. Your text was kept. Split it into parts and try again."
                            body != sent -> notice = "The note changed while the AI was working, so the clean-up was not applied. Choose Clean up with AI again to use it."
                            else -> {
                                if (original == null) original = sent; body = r.optString("text")
                                cleanupWarning = org.casemanagement.app.Casework.warning(r)
                                notice = org.casemanagement.app.Casework.withWarning("Note cleaned up. Review it before saving. Restore my original text puts back what you wrote.", r)
                            }
                        }
                    } catch (e: ApiException) { error = e.message } finally { aiBusy = false }
                }
            }
            original?.let { o -> SecondaryButton("Restore my original text") { body = o; original = null; cleanupWarning = null; notice = "Your original text is back." } }
        } else {
            val labels = NOTE_LABELS[format] ?: NOTE_LABELS.getValue("BIRP")
            formatWarning?.let { Text(it) }
            sectionsBefore?.let { old -> SecondaryButton("Restore my sections") { sections = old; sectionsBefore = null; formatWarning = null; notice = "Your sections are back." } }
            labels.forEachIndexed { i, l -> Field(l, sections[i], { v -> sections = sections.toMutableList().also { it[i] = v } }, singleLine = false, minLines = 3) }
            if (questions.isNotEmpty()) { Heading("Before you save, double-check"); questions.forEach { Text("• $it") } }
            if (homework.isNotEmpty() && mode != "edit") {
                Heading("Homework from the notes")
                val active = tracks.data ?: emptyList()
                if (active.isEmpty()) Text("Homework needs an active training track; none was found, so it will not be saved.")
                else if (active.size == 1 && hwTrack.isEmpty()) hwTrack = active[0].optInt("id").toString()
                if (active.isNotEmpty()) Choice("Homework goes on the track", hwTrack, listOf("" to "Choose a track") + active.map { it.optInt("id").toString() to it.optString("title") }) { hwTrack = it }
                // 4.35.0: each item's title, instructions and due date can be changed before saving, as on the website.
                homework.forEachIndexed { i, h ->
                    val n = i + 1
                    fun edit(key: String, v: String) { homework = homework.toMutableList().also { it[i] = org.json.JSONObject(it[i].toString()).put(key, v) } }
                    Tick("Include: " + h.optString("title").ifBlank { "homework $n" }, i in include) { on -> include = if (on) include + i else include - i }
                    if (i in include) {
                        Field("Homework $n title", h.optString("title"), { edit("title", it) })
                        Field("Homework $n instructions", h.optString("instructions"), { edit("instructions", it) }, singleLine = false, minLines = 2)
                        if (active.isNotEmpty()) DateField("Homework $n due date", h.optString("due"), { edit("due", it); homeworkErrors = homeworkErrors - i },
                            extra = EMPTY_FOR_NONE, range = DateRange.years(2000, currentYear() + 5), error = homeworkErrors[i])
                    }
                }
            }
            Field(if (mode == "edit") "Narrative (optional; left blank keeps the narrative already saved)" else "Narrative", body, { body = it },
                hint = if (mode == "edit") null else "optional", singleLine = false, minLines = 3)
        }
        // 4.48.3: the track was chosen (or changed) after a recording's note was drafted: the server suggests the
        // recording's hours for this track by the same rule as the draft. Hours already there are kept (they may have
        // been edited) unless this track cannot take them, which is said. Said once.
        androidx.compose.runtime.LaunchedEffect(noteTrack) {
            val track = noteTrack
            val id = recordingId
            if (!draftedRecording || track <= 0 || track == hoursTrackAsked || forSession || id == null) return@LaunchedEffect
            if ((tracks.data ?: emptyList()).none { it.optInt("id") == track }) return@LaunchedEffect
            val recorded = kotlinx.coroutines.withContext(kotlinx.coroutines.Dispatchers.IO) { api.recordings.load(id) }?.takeIf { it.finished } ?: return@LaunchedEffect
            try {
                val r = api.call("session_hours_suggest", mapOf("track_id" to track.toString(), "duration_seconds" to recorded.durationSeconds.toString(), "recorded_at" to recorded.recordedAt))
                if (noteTrack != track) return@LaunchedEffect
                // Marked only once answered: a request cut off (the screen turned) is asked again.
                hoursTrackAsked = track
                val row = org.casemanagement.app.SessionUpdateRules.hoursRow(r)
                if (row != null) {
                    if (hoursRows.isNotEmpty()) return@LaunchedEffect
                    // 4.49.0: the server's note with the hours (hours are already logged that day) is kept, shown under them and said.
                    hoursRows = listOf(row); hoursNote = r.str("hours_note")
                    notice = "${row.optString("hours")} ${if (row.optString("hours") == "1") "hour" else "hours"} suggested for this track, under the note. Review before saving." + (hoursNote?.let { " $it" } ?: "")
                } else {
                    hoursRows = emptyList(); hoursNote = r.str("hours_note")
                    updateErrors = updateErrors - setOf("hours", "hours_description")
                    hoursNote?.let { notice = it }
                }
            } catch (e: ApiException) {
                // An older server, or no connection: asked again when the track is chosen again.
                if (noteTrack == track && hoursRows.isEmpty()) {
                    hoursNote = org.casemanagement.app.SessionUpdateRules.HOURS_NOT_SUGGESTED
                    notice = org.casemanagement.app.SessionUpdateRules.HOURS_NOT_SUGGESTED
                }
            }
        }
        // 4.46.0: goal progress, follow-up tasks and the session's hours, drafted with the note (a new note only).
        if (mode == "new") {
            val hoursTrack = (tracks.data ?: emptyList()).firstOrNull { it.optInt("id") == noteTrack }?.optString("title")
            SessionUpdateRows(goalUpdates, { goalUpdates = it }, noteTasks, { noteTasks = it }, hoursRows.firstOrNull(), { hoursRows = listOfNotNull(it) },
                hoursNote, hoursTrack, updateErrors, { updateErrors = it })
        }
        // 4.35.0: Generate structured note, in every format, from the rough box or else from what was typed
        // (a free-text note becomes BIRP, its text kept as the narrative), as the website and the iPhone app.
        // 4.45.0: record the session and have this phone turn it into text for the rough notes box (a new note only).
        if (mode == "new" && (api.recordingAllowed || recordingId != null)) {
            // 4.46.0: the suggested hours belong to the recording they were worked out from: when it is deleted or
            // another takes its place they go too, and Generate suggests them again for the new one.
            RecordingSection(api, clientId, noteTrack, sessionId, recordingId, { if (it != recordingId) { hoursRows = emptyList(); hoursNote = null; updateErrors = updateErrors - setOf("hours", "hours_description") }; recordingId = it }, { rough }, { rough = it; roughError = null }, { error = it; if (it != null) presses++ }, { notice }, { notice = it })
        }
        if (api.aiHas("draft") && mode != "edit") {
            Field("Rough notes", rough, { rough = it; roughError = null }, hint = "optional; leave empty to use what you typed in the note", singleLine = false, minLines = 3, error = roughError)
            // Asked before a note is drafted from a recording of which only part is text.
            var partAsked by remember { mutableStateOf<org.casemanagement.app.RecordingMeta?>(null) }
            val generate: (Boolean) -> Unit = generate@{ partIsFine ->
                if (aiBusy) return@generate
                presses++
                val source = org.casemanagement.app.ui.generatorSource(rough, body, sections)
                if (source.isEmpty()) { roughError = GENERATE_NOTHING; error = GENERATE_NOTHING; return@generate }
                roughError = null
                val before = sections
                val wasFree = !structured
                val fmt = generateFormat(format)
                // 4.45.0: rough notes that came from a recording are sent as its transcript (source "recording"),
                // a long one condensed in parts first, as the iPhone app. Only text is sent, never the sound.
                val roughFrom = recordingId?.takeIf { rough.isNotBlank() }
                scope.launch {
                    val from = roughFrom?.let { id -> kotlinx.coroutines.withContext(kotlinx.coroutines.Dispatchers.IO) { api.recordings.load(id) } }
                    if (aiBusy) return@launch
                    if (from?.transcriptPartial == true && !partIsFine) { partAsked = from; return@launch }
                    aiBusy = true; error = null
                    // 4.48.3: the track chosen below for the hours is given back when no draft arrives.
                    var autoTrack = 0
                    var draftApplied = false
                    val askedBefore = hoursTrackAsked
                    try {
                        val fromRecording = from?.takeIf { !it.transcript.isNullOrBlank() }?.id
                        val condensed = fromRecording?.let { id -> condensedForNote(api, clientId, id, source) { notice = it } }
                        val sent = condensed?.text ?: source
                        val request = org.json.JSONObject().put("client_id", clientId).put("note_format", fmt).put("text", sent)
                        if (fromRecording != null) request.put("source", "recording")
                        // 4.46.0: a new note also asks for the drafts of what the session changes (goal progress and
                        // follow-up tasks; hours too for a recording, from its length and day). An older server sends none.
                        // 4.48.3: a recording's note with no track chosen, for a client with one active track: that
                        // track is chosen, so the recording's hours can be suggested (said in the summary).
                        val onlyTrack = (tracks.data ?: emptyList()).singleOrNull()
                        val trackChosen = if (mode == "new" && fromRecording != null && !forSession && noteTrack == 0 && onlyTrack != null) {
                            autoTrack = onlyTrack.optInt("id"); hoursTrackAsked = autoTrack; noteTrack = autoTrack; onlyTrack.optString("title")
                        } else null
                        if (mode == "new") {
                            request.put("updates", true)
                            if (noteTrack > 0) request.put("track_id", noteTrack)
                            if (forSession) request.put("session_id", sessionId)
                            val recorded = fromRecording?.let { id -> kotlinx.coroutines.withContext(kotlinx.coroutines.Dispatchers.IO) { api.recordings.load(id) } }?.takeIf { it.finished }
                            if (recorded != null) request.put("duration_seconds", recorded.durationSeconds).put("recorded_at", recorded.recordedAt)
                        }
                        val r = api.call("ai_generate_note", body = request)
                        if (sections != before) { error = "The $fmt sections changed while the draft was being generated, so it was not applied. Choose Generate structured note again to replace them."; return@launch }
                        val a = r.optJSONArray("sections")
                        // 4.49.1: the sections are the generator's now (its own questions say what to check).
                        formatWarning = null
                        if (before.any { it.isNotBlank() }) sectionsBefore = before
                        val got = r.str("format")?.takeIf { it in NOTE_LABELS } ?: fmt
                        format = got
                        // A section the AI left empty keeps what was typed in it.
                        sections = List(4) { i -> a?.optString(i)?.takeIf { it.isNotBlank() } ?: before[i] }
                        questions = r.optJSONArray("questions").let { q -> List(q?.length() ?: 0) { q!!.optString(it) } }
                        homework = r.optJSONArray("homework").objects()
                        include = homework.indices.toSet()
                        homeworkErrors = emptyMap()
                        // 4.46.0: the drafts of what the session also changes, each for review below the note.
                        goalUpdates = org.casemanagement.app.SessionUpdateRules.goalRows(r)
                        noteTasks = org.casemanagement.app.SessionUpdateRules.taskRows(r)
                        hoursRows = listOfNotNull(org.casemanagement.app.SessionUpdateRules.hoursRow(r))
                        hoursNote = r.str("hours_note")
                        draftApplied = true
                        draftedRecording = mode == "new" && fromRecording != null && !forSession
                        hoursTrackAsked = noteTrack
                        updateErrors = emptyMap()
                        var summary = "$got sections drafted."
                        if (trackChosen != null) summary += " Attached to the training track $trackChosen, the client's only active track, for the session's hours."
                        if (wasFree && body.isNotBlank()) summary += " The text you typed in Note is kept as the narrative, saved after the sections."
                        if (questions.isNotEmpty()) summary += " ${questions.size} ${if (questions.size == 1) "thing" else "things"} to double-check."
                        if (homework.isNotEmpty()) summary += " ${homework.size} homework ${if (homework.size == 1) "item" else "items"} found."
                        summary += org.casemanagement.app.SessionUpdateRules.drafted(goalUpdates.size, noteTasks.size, hoursRows.firstOrNull(), hoursNote, r.str("updates_note"))
                        notice = "$summary Review before saving." + if (condensed?.shortened == true) " " + org.casemanagement.app.RecordingRules.SHORTENED else ""
                    } catch (e: ApiException) { error = e.message } finally {
                        if (autoTrack > 0 && !draftApplied && noteTrack == autoTrack) { noteTrack = 0; hoursTrackAsked = askedBefore }
                        aiBusy = false
                    }
                }
            }
            SecondaryButton(if (aiBusy) "Generating… this can take up to a minute" else "Generate structured note") { generate(false) }
            partAsked?.let { m ->
                Confirm(org.casemanagement.app.RecordingRules.GENERATE_PART_TITLE, org.casemanagement.app.RecordingRules.generatePartText(m.canGoOn, org.casemanagement.app.Transcriptions.runningId == m.id),
                    org.casemanagement.app.RecordingRules.GENERATE_PART_YES, { generate(true) }, { partAsked = null })
            }
        }
        // 4.37.0 (S9): "Format with AI" splits the narrative into the chosen format's sections, as the website.
        if (api.aiHas("draft") && structured) {
            SecondaryButton(if (aiBusy) "Formatting… this can take up to a minute" else "Format with AI") {
                if (aiBusy) return@SecondaryButton
                presses++
                if (body.isBlank()) { error = "Type the session notes first, then format them."; return@SecondaryButton }
                val before = sections
                val fmt = format
                scope.launch {
                    aiBusy = true; error = null
                    try {
                        val r = api.call("ai_draft", body = formatBody(clientId, fmt, body, before))
                        if (sections != before) { error = "The $fmt sections changed while the note was being formatted, so it was not applied. Choose Format with AI again."; return@launch }
                        val got = r.optJSONArray("sections").let { a -> List(a?.length() ?: 0) { a!!.optString(it) } }
                        if (before.any { it.isNotBlank() }) sectionsBefore = before
                        sections = applyFormatted(before, got)
                        // 4.49.1: this reply has no `warning` of its own: the server ends its sentence with it. It is
                        // taken from there to be shown above the sections, and is said once, in the sentence.
                        val sentence = r.str("message") ?: formattedMessage(fmt)
                        formatWarning = org.casemanagement.app.Casework.formatWarning(sentence, r)
                        notice = org.casemanagement.app.Casework.said(sentence, r)
                    } catch (e: ApiException) { error = replyErrors(e.reply)["body"] ?: e.message } finally { aiBusy = false }
                }
            }
        }
        if (forSession) about()
        // 4.30.0: the AI's wait is said once when it starts.
        Announce(if (aiBusy) "Working… This can take up to a minute." else null, key = aiBusy)
        // 4.30.0: Save stays enabled; a press says what is still needed.
        val missing = stillNeeded(missingNames("Subject" to subject.isBlank(),
            (if (structured) "at least one section" else "Note") to (if (structured) sections.none { it.isNotBlank() } else body.isBlank())))
        // 4.35.0: a group's note can be left for later; it stays on Notes to write.
        val inGroup = forSession && mode == "new" && GroupNoteQueue.items.size > 1 && GroupNoteQueue.items.any { it.sessionId == sessionId }
        PrimaryButton(when (mode) { "edit" -> "Save changes"; "addendum" -> "Save addendum"; else -> "Save note" }, busy = busy, missing = missing) {
            presses++
            if (busy) return@PrimaryButton
            // 4.45.0: a recording still being made is stopped first, so the note carries its real length.
            if (recordingId != null && org.casemanagement.app.SessionRecorder.meta?.id == recordingId) { error = RECORDING_STILL_ON; return@PrimaryButton }
            // 4.34.0: the website refuses a free-text note whose sections still hold text (client.php:461).
            if (org.casemanagement.app.sectionsLost(format, sections)) {
                bodyError = org.casemanagement.app.FREE_TEXT_SECTIONS_LOST; error = org.casemanagement.app.FREE_TEXT_SECTIONS_LOST; return@PrimaryButton
            }
            if (mode != "edit" && structured && include.isNotEmpty() && homework.isNotEmpty() && hwTrack.isEmpty() && (tracks.data ?: emptyList()).isNotEmpty()) {
                error = "Choose a track for the homework, or untick it."; return@PrimaryButton
            }
            // 4.35.0: a homework due date is checked here with the server's words (numbered among the items sent).
            if (mode == "new" && structured && hwTrack.isNotEmpty()) {
                val rows = homework.indices.filter { i -> i in include && homework[i].optString("title").isNotBlank() }
                val bad = rows.mapIndexedNotNull { k, i -> homeworkDueRule(k + 1, homework[i].optString("due"))?.let { i to it } }.toMap()
                if (bad.isNotEmpty()) { homeworkErrors = bad; error = errorSummary(bad.values); return@PrimaryButton }
            }
            // 4.46.0: a ticked goal's percent, and ticked hours, must read before anything is sent; each error is on its own row.
            if (mode == "new") {
                val bad = org.casemanagement.app.SessionUpdateRules.problems(goalUpdates, hoursRows.firstOrNull(), noteTrack > 0)
                if (bad.isNotEmpty()) { updateErrors = bad; error = errorSummary(bad.values); return@PrimaryButton }
            }
            updateErrors = emptyMap()
            bodyError = null
            scope.launchSave({ busy = it }, { error = it }) {
                val payload = org.json.JSONObject().put("note_type", type).put("note_format", format).put("subject", subject.trim())
                if (structured) {
                    sections.forEachIndexed { i, v -> payload.put("sec${i + 1}", v.trim()) }
                    if (body.isNotBlank()) payload.put("body", body.trim())
                } else {
                    payload.put("body", body.trim())
                    // Sent when they hold text, so the server's own check applies too.
                    sections.forEachIndexed { i, v -> if (v.isNotBlank()) payload.put("sec${i + 1}", v.trim()) }
                }
                if (mode == "edit") {
                    payload.put("id", parentId).put("track_id", noteTrack)
                    if (noteVersion.isNotEmpty()) payload.put("note_version", noteVersion)
                    try {
                        // 4.45.0: finished in the scope that outlives this screen, so "Leave" while it saves does not drop its answer.
                        val r = api.writeAndSettle("Case note: " + subject.trim().take(40),
                            said = { if (it.optBoolean("unchanged")) "Nothing changed, so the note was not saved again." else it.optString("message").ifEmpty { "Case note saved." } },
                            settled = { }) { api.call("update_note", body = payload) }
                        Flash.pending = if (r.optBoolean("unchanged")) "Nothing changed, so the note was not saved again." else r.optString("message").ifEmpty { "Case note saved." }
                        nav.popBackStack()
                    } catch (e: ApiException) {
                        when (org.casemanagement.app.noteEditOutcome(e.status, e.reply)) {
                            "addendum" -> {
                                // As the website: the text moves into an addendum to the note, nothing is lost.
                                mode = "addendum"; type = "Addendum"; subject = org.casemanagement.app.addendumSubject(subject)
                                error = org.casemanagement.app.lockedToAddendumMessage(e.message)
                                return@launchSave
                            }
                            // Someone saved it since: Reload is offered, keeping this text to copy.
                            "conflict" -> conflictNote = true
                        }
                        throw e
                    }
                    return@launchSave
                }
                payload.put("client_id", clientId)
                if (mode == "addendum") payload.put("addendum_to", parentId)
                // Written from a training track (4.26.0): the note is filed on that track.
                if (noteTrack > 0) payload.put("track_id", noteTrack)
                // 4.31.0: the session it is the note for (kept with it when saved offline); the server
                // marks the session's note written and completes its reminder task.
                if (forSession) payload.put("session_id", sessionId)
                // 4.45.0: a note written from a recording says so (when, how long, consent confirmed), as the iPhone app.
                val recorded = if (mode == "new") recordingId?.let { id -> kotlinx.coroutines.withContext(kotlinx.coroutines.Dispatchers.IO) { api.recordings.load(id) } }?.takeIf { it.finished } else null
                if (recorded != null) payload.put("recording", recorded.notePayload())
                var sentRows = emptyList<Int>()
                if (structured && mode == "new") {
                    // 4.34.0: which homework rows were sent, in order: the server numbers them among those sent.
                    sentRows = homework.indices.filter { i -> i in include && homework[i].optString("title").isNotBlank() }
                    val chosen = sentRows.map { homework[it] }
                    if (chosen.isNotEmpty() && hwTrack.isNotEmpty()) {
                        payload.put("homework_track_id", hwTrack.toInt()).put("homework", org.json.JSONArray(chosen.map { org.json.JSONObject().put("title", it.optString("title")).put("instructions", it.optString("instructions")).put("due", it.optString("due")) }))
                    }
                }
                // 4.46.0: the reviewed goal progress and tasks go with the note (kept with an offline save too), and a
                // recording's hours are logged by the server right after it (never for a scheduled session's note).
                val goalRows = if (mode == "new") org.casemanagement.app.SessionUpdateRules.sentGoalRows(goalUpdates) else emptyList()
                val taskRows = if (mode == "new") org.casemanagement.app.SessionUpdateRules.sentTaskRows(noteTasks) else emptyList()
                if (goalRows.isNotEmpty()) payload.put("goal_updates", org.casemanagement.app.SessionUpdateRules.goalPayload(goalUpdates))
                if (taskRows.isNotEmpty()) payload.put("tasks", org.casemanagement.app.SessionUpdateRules.taskPayload(noteTasks))
                if (recorded != null && !forSession && noteTrack > 0) org.casemanagement.app.SessionUpdateRules.hoursPayload(hoursRows.firstOrNull())?.let { payload.put("session_hours", it) }
                val savedWords = if (mode == "addendum") "Addendum saved." else "Case note saved."
                // 4.45.0: the retry key is this form's own for the first try. This very note sent again (the same text: pressed
                // again, or restored from the draft kept on this phone after the form was left or the app closed mid-save) goes
                // with the key it went with, so the server saves it once. A note changed since an earlier try gets a new key
                // (never the form's own again: the server would answer "already saved" and drop the change). The key is kept
                // with the draft before the request goes.
                // 4.46.0: the key is tied to the note itself, not to the goal, task and hours rows that go with it (retryContent).
                payload.put("idem_key", draft.idemFor("add_note" + org.casemanagement.app.SessionUpdateRules.retryContent(payload), idem, lastTry) { lastTry = it })
                var marked = true
                val saved = try {
                    saveOrQueue(api, "add_note", payload, (if (mode == "addendum") "Addendum: " else "Case note: ") + subject.trim().take(40), savedWords, settled = { s ->
                        // Saved, or kept to send later: the draft is no longer needed. Done with the save itself, in the scope
                        // that outlives this screen, so a form left while saving leaves no draft to save a second time.
                        draft.clear()
                        if (recorded != null) kotlinx.coroutines.withContext(kotlinx.coroutines.Dispatchers.IO) {
                            api.recordings.update(recorded.id) { it.copy(noteSaved = true, noteId = s.reply?.optInt("id")?.takeIf { n -> n > 0 }, boxText = null) }.let { marked = it != null }
                        }
                    })
                } catch (e: ApiException) {
                    homeworkErrors = org.casemanagement.app.homeworkRowErrors(e.reply, sentRows)
                    // 4.46.0: a goal, task or hours refusal, on its own row.
                    updateErrors = org.casemanagement.app.SessionUpdateRules.rowErrors(e.reply, goalRows, taskRows)
                    throw e
                }
                // 4.34.0: the homework added and the session warning, as the website says them.
                val said = (org.casemanagement.app.noteSavedMessage(saved.reply, savedWords) ?: saved.message) + if (marked) "" else " " + org.casemanagement.app.RecordingRules.NOTE_NOT_MARKED
                // 4.35.0: a group's notes are written in turn: saving one opens the next (as the website).
                val next = if (forSession) nextInQueue(GroupNoteQueue.items, sessionId) else null
                if (next != null) {
                    Flash.pending = said + nextNoteWords(next.first.clientName, next.second, GroupNoteQueue.items.size)
                    nav.popBackStack(); nav.navigate(next.first.route)
                } else {
                    if (forSession && GroupNoteQueue.items.any { it.sessionId == sessionId }) GroupNoteQueue.items = emptyList()
                    Flash.pending = said
                    nav.popBackStack()
                }
            }
        }
        if (inGroup) {
            val next = nextInQueue(GroupNoteQueue.items, sessionId)
            SecondaryButton("Skip for now") {
                if (busy) return@SecondaryButton
                if (next != null) {
                    Flash.pending = "Skipped for now: that note stays under Notes to write." + nextNoteWords(next.first.clientName, next.second, GroupNoteQueue.items.size)
                    nav.popBackStack(); nav.navigate(next.first.route)
                } else {
                    GroupNoteQueue.items = emptyList()
                    Flash.pending = "Skipped for now: that note stays under Notes to write."
                    nav.popBackStack()
                }
            }
        }
    }
}

/**
 * 4.34.0: the hours rule of the website's Log hours: more than 0 and no more than 24, two decimals
 * at most, or 0 with miles for travel only. Null when [hours] is fine.
 */
fun hoursRule(hours: Double?, miles: Double?): String? {
    val msg = "Enter the hours worked as a number more than 0 and no more than 24, such as 1.5, or 0 with miles for travel only."
    if (hours == null || hours < 0 || hours > 24) return msg
    if (Math.round(hours * 100) / 100.0 != hours) return "Enter the hours with at most two decimals, such as 1.25."
    if (hours == 0.0 && (miles ?: 0.0) <= 0) return msg
    return null
}

/**
 * 4.34.0: log_hours' errors keys on the form's fields (the server's mileage is the form's miles).
 * 4.35.0: a refusal without a map is tied by its start ("Goal this session advanced: …").
 */
fun logHoursFieldErrors(reply: org.json.JSONObject?, message: String? = null): Map<String, String> =
    (serverFieldErrors(reply, LOG_HOURS_ERROR_FIELDS, message) ?: emptyMap()).mapKeys { (k, _) -> if (k == "mileage") "miles" else k }

/** 4.35.0: log_hours' one-message refusals, by the field their words start with. */
val LOG_HOURS_ERROR_FIELDS = listOf("Goal this session advanced" to "goal_id", "RSA category this visit" to "rsa_category",
    "Service this visit" to "service_type", "Work date" to "date")

/** The organisation's services, when the server sent none (as the iPhone app). */
val SERVICE_TYPES_FALLBACK = listOf("Assistive Technology", "Rehab Teaching", "Counseling", "Pre-ETS", "Other")

/**
 * The track whose kept entry is removed when the Log hours form moves to track [now] with an entry
 * typed: the track chosen [before], or, when that was "Choose…" (0), the [last] one really chosen.
 * 0 when there is none to remove (no earlier track, or the same one).
 */
fun hoursDraftMovesFrom(before: Int, last: Int, now: Int): Int = (if (before > 0) before else last).takeIf { it > 0 && it != now } ?: 0

/**
 * Hours on a training track, with mileage; with no signal they are kept and sent later.
 * 4.35.0: as the website's Record a session and the iPhone app: the service this visit, the RSA
 * category, the goal advanced, and a session note saved with the hours (or on its own, hours blank).
 * 4.45.0, as the iPhone app's Log hours: it opens from anywhere (the Dashboard, the Schedule, a
 * client's record) with the training track chosen on the form ([trackId] 0; [clientId] > 0 offers
 * only that client's tracks); it stays open after an entry is logged, ready for the next one; the
 * entry typed is kept on this phone per track until it is logged or discarded; and a server that
 * names an authorization problem it lets staff answer gets "Log it anyway".
 */
@Composable
fun LogHoursScreen(api: Api, nav: NavHostController, clientId: Int, trackId: Int) {
    // With no signal the tracks kept on this phone are offered, so hours can still be logged and sent later.
    val tracks = rememberLoaded(api.userId) { api.callCached("tracks", emptyMap(), "tracks").let { (r, at) -> parseTracks(r) to at } }
    var selected by rememberSaveable { mutableStateOf(trackId) }
    // 4.45.0: the last track really chosen ("Choose…" is none): the entry typed is kept under it until another track takes it.
    var lastTrack by rememberSaveable { mutableStateOf(trackId) }
    val goals = rememberLoaded(selected) {
        if (selected <= 0) emptyList()
        else try { org.casemanagement.app.parseGoals(api.call("goals", mapOf("track_id" to selected.toString()))).filter { it.status != "Achieved" } } catch (e: ApiException) { emptyList() }
    }
    var date by rememberSaveable { mutableStateOf(today()) }
    var hours by rememberSaveable { mutableStateOf("") }
    var miles by rememberSaveable { mutableStateOf("") }
    var description by rememberSaveable { mutableStateOf("") }
    var category by rememberSaveable { mutableStateOf("") }
    // Null until chosen here: the server then uses the track's own service.
    var serviceType by rememberSaveable { mutableStateOf<String?>(null) }
    var goal by rememberSaveable { mutableStateOf("0") }
    var sessionNote by rememberSaveable { mutableStateOf("") }
    // 4.49.0: the session note's subject, sent only when a session note is written.
    var sessionSubject by rememberSaveable { mutableStateOf("") }
    // The drawn signature too is kept across rotation and process death (4.28.0).
    val signature = rememberSignatureState()
    var signedName by rememberSaveable { mutableStateOf("") }
    val density = androidx.compose.ui.platform.LocalDensity.current.density
    // One key per entry, kept across retries; a new one once the entry is logged, or another track is chosen.
    var idem by rememberSaveable { mutableStateOf(java.util.UUID.randomUUID().toString()) }
    // 4.45.0: the key this entry last went with and the fingerprint of what it went with (FormDraft.idemFor).
    var lastTry by rememberSaveable { mutableStateOf("") }
    var busy by remember { mutableStateOf(false) }
    var error by remember { mutableStateOf<String?>(null) }
    var notice by rememberSaveable { mutableStateOf<String?>(null) }
    // 4.28.0: each problem on its own field as well as in the summary.
    var fieldErrors by remember { mutableStateOf<Map<String, String>>(emptyMap()) }
    var presses by remember { androidx.compose.runtime.mutableIntStateOf(0) }
    // The server's authorization problem with this entry, with the tick that logs it anyway: offered only
    // after the server named it, and withdrawn when the track or the date changes.
    var authIssue by rememberSaveable { mutableStateOf<String?>(null) }
    var authAck by rememberSaveable { mutableStateOf(false) }
    // A goal from a restored draft, chosen once the track's goals have loaded.
    var restoredGoal by rememberSaveable { mutableStateOf(0) }
    var checkedInitial by rememberSaveable { mutableStateOf(false) }
    val scope = androidx.compose.runtime.rememberCoroutineScope()
    val view = androidx.compose.ui.platform.LocalView.current
    val edits = LocalFormEdits.current
    val draft = rememberDraft(api, if (selected > 0) hoursDraftKey(selected) else "")
    val hasEntry = description.isNotBlank() || miles.isNotEmpty() || sessionNote.isNotBlank()
    fun clearAuthIssue() {
        if (authIssue != null && error?.startsWith(authIssue!!) == true) error = null
        authIssue = null; authAck = false
    }
    fun draftFields() = hoursDraftFields(description, miles, sessionNote, hours, date, serviceType.orEmpty(), category, goal)
        .let { if (sessionSubject.isNotBlank()) it + ("session_subject" to sessionSubject) else it }
    val back = androidx.activity.compose.LocalOnBackPressedDispatcherOwner.current?.onBackPressedDispatcher
    HoldBackWhileSaving(busy)
    DiscardDraftOnBack(draft, HOURS_DISCARD_WHAT, busy)
    androidx.compose.runtime.key(draft) { draft.Keep(draftFields()) }
    val all = tracks.data?.first
    val offered = all?.let { shownTracks(it, clientId) { t -> t.clientId } } ?: emptyList()
    val t = all?.firstOrNull { it.id == selected }
    val services = api.formList("service_types", SERVICE_TYPES_FALLBACK)
    val cats = t?.visitCategories ?: emptyList()
    // The track the form opened with is chosen once, on the first load; one that cannot take hours is said.
    androidx.compose.runtime.LaunchedEffect(all) {
        if (all == null || checkedInitial) return@LaunchedEffect
        checkedInitial = true
        if (trackId > 0 && offered.none { it.id == trackId } && selected == trackId) { selected = 0; notice = HOURS_TRACK_UNAVAILABLE }
    }
    // An empty form picks up the chosen track's kept entry, each part checked against what can be chosen now.
    androidx.compose.runtime.LaunchedEffect(draft) {
        val d = draft.initial
        if (hasEntry || !hoursDraftUsable(d)) return@LaunchedEffect
        description = d["description"].orEmpty(); miles = d["mileage"].orEmpty(); sessionNote = d["session_note"].orEmpty()
        sessionSubject = d["session_subject"].orEmpty().take(org.casemanagement.app.Casework.SUBJECT_MAX)
        d["hours"]?.let { hours = it }
        val checks = mutableListOf<String>()
        restoredHoursDate(d["date"])?.let { date = it } ?: checks.add(HOURS_DATE_NOT_RESTORED)
        d["service_type"]?.takeIf { it in services }?.let { serviceType = it }
        d["rsa_category"]?.takeIf { it.isNotEmpty() }?.let { c ->
            val now = tracks.data?.first?.firstOrNull { it.id == selected }?.visitCategories ?: emptyList()
            if (now.isEmpty() || c in now) category = c else checks.add(HOURS_CATEGORY_NOT_RESTORED)
        }
        restoredGoal = d["goal_id"]?.toIntOrNull() ?: 0
        edits?.dirty = true
        notice = (listOf(HOURS_RESTORED) + checks).joinToString(" ")
    }
    androidx.compose.runtime.LaunchedEffect(goals.data, restoredGoal) {
        val open = goals.data ?: return@LaunchedEffect
        if (restoredGoal <= 0 || goals.loading) return@LaunchedEffect
        val id = restoredGoal
        restoredGoal = 0
        if (open.any { it.id == id }) goal = id.toString() else announce(view, HOURS_GOAL_NOT_RESTORED)
    }
    Page {
        Heading(t?.let { it.client + ": " + it.title } ?: "Log hours")
        if (tracks.data?.second != null) NoticeText(HOURS_TRACKS_OFFLINE)
        if (tracks.loading && all == null) Loading("the training tracks")
        // The tracks could not be read and none are kept here: said, and hours on the track the form opened with can still be kept to send later.
        if (all == null && !tracks.loading) {
            ErrorText((tracks.error ?: "The training tracks could not be loaded.") + if (trackId > 0) "" else " No training tracks are saved on this phone yet: open Log hours while connected to keep them here.", takeFocus = false)
            SecondaryButton("Try again") { tracks.reload() }
        }
        NoticeText(notice)
        ErrorText(error, focusKey = presses)
        // Just after the error (the next thing TalkBack reaches from it), with the problem it answers beside it.
        authIssue?.let { issue ->
            Text(issue)
            Tick(LOG_ANYWAY_LABEL, authAck) { authAck = it }
        }
        if (all != null) {
            val options = listOf("0" to "Choose…") + offered.map { it.id.toString() to it.client + ": " + it.title } +
                listOfNotNull((selected.toString() to "Track $selected").takeIf { selected > 0 && offered.none { o -> o.id == selected } })
            Choice("Training track", selected.toString(), options, required = true, error = fieldErrors["track"]) { v ->
                val now = v.toIntOrNull() ?: 0
                val before = selected
                if (now == before) return@Choice
                selected = now
                // Another track is another entry: its own service, categories and goals.
                serviceType = null; category = ""; goal = "0"; restoredGoal = 0
                idem = java.util.UUID.randomUUID().toString(); lastTry = ""
                clearAuthIssue(); fieldErrors = fieldErrors - "track"
                // Typed text moves with the form to the new track (and its draft with it); "Choose…" keeps it under the last track,
                // and the track chosen after "Choose…" takes it from there (4.45.0: the last track's copy no longer stays behind).
                val from = hoursDraftMovesFrom(before, lastTrack, now)
                if (hasEntry && now > 0) {
                    if (from > 0) DraftStore.clear(api, hoursDraftKey(from))
                    DraftStore.save(api, hoursDraftKey(now), draftFields())
                }
                if (now > 0) lastTrack = now
            }
        }
        val svc = serviceType ?: t?.serviceType ?: services.first()
        Choice("Service this visit", svc, (services + listOfNotNull(svc.takeIf { it !in services })).map { it to it }, error = fieldErrors["service_type"]) { serviceType = it }
        if (cats.size > 1) Choice("Rehabilitation Services Administration (RSA) category this visit", category.takeIf { it in cats } ?: cats.first(), cats.map { it to it }, error = fieldErrors["rsa_category"]) { category = it }
        else if (cats.size == 1) ListRow(listOf("Rehabilitation Services Administration (RSA) category: " + cats.first()))
        val open = goals.data ?: emptyList()
        if (open.isNotEmpty()) Choice("Goal this session advanced", goal, listOf("0" to "None") + open.map { it.id.toString() to it.specificGoal }, error = fieldErrors["goal_id"]) { goal = it }
        // The authorization problem was for the date it was sent with.
        DateField("Date", date, { if (it != date) clearAuthIssue(); date = it }, required = true, range = DateRange.notFuture(from = "2000-01-01"), error = fieldErrors["date"])
        Field("Hours", hours, { hours = it }, hint = "0 with miles for travel only; blank to save only the session note", keyboard = KeyboardType.Decimal, error = fieldErrors["hours"])
        Field("Miles driven", miles, { miles = it }, hint = "0 if none", keyboard = KeyboardType.Decimal, error = fieldErrors["miles"])
        Field("What did you work on?", description, { description = it }, hint = "required with hours", singleLine = false, minLines = 4, error = fieldErrors["description"])
        // 4.49.0: the note's subject, above the note; the box takes no more than the server does.
        Field(org.casemanagement.app.CaseworkWords.SESSION_SUBJECT, sessionSubject, { sessionSubject = it.take(org.casemanagement.app.Casework.SUBJECT_MAX) }, hint = "optional", error = fieldErrors["session_subject"])
        Field("Session note", sessionNote, { sessionNote = it }, hint = "optional", singleLine = false, minLines = 4, error = fieldErrors["session_note"])
        SignaturePad(signature)
        Field("Client's typed name", signedName, { signedName = it }, hint = "optional; counts as their acknowledgement")
        PrimaryButton("Log hours", busy = busy) {
            presses++
            val noteOnly = hours.isBlank()
            val h = if (noteOnly) 0.0 else number(hours)
            val m = number(miles.ifBlank { "0" })
            fieldErrors = listOfNotNull(
                if (selected <= 0) "track" to LOG_HOURS_CHOOSE_TRACK else null,
                // 4.35.0: a real date, not in the future (the server's words).
                if (!realDate(date)) "date" to "Date: enter a date such as ${showDate(today())}."
                else if (date.trim() > today()) "date" to "Work date: ${dayText(date.trim())} is in the future. Hours are logged once a session has taken place: enter the session date, today or earlier."
                else null,
                hoursRule(hours, m, sessionNote)?.let { "hours" to it },
                commaProblem(miles, "Miles driven")?.let { "miles" to it } ?: if (m == null || m < 0 || m > 1000) "miles" to "Enter the miles as a number from 0 to 1000." else null,
                if (!noteOnly && description.isBlank()) "description" to "Describe the activity, for the hours on the invoice." else null,
            ).toMap()
            when {
                busy -> {}
                h == null || m == null || fieldErrors.isNotEmpty() -> error = errorSummary(fieldErrors.values)
                else -> {
                    val track = selected
                    notice = null
                    scope.launchSave({ busy = it }, { error = it }) {
                        val payload = logHoursPayload(track, hours, date, m, description, serviceType ?: "",
                            if (cats.size > 1) category.takeIf { it in cats } ?: cats.first() else "", goal.toIntOrNull() ?: 0, sessionNote, idem)
                        signature.png(density)?.let { payload.put("signature_b64", it) }
                        if (signedName.isNotBlank()) payload.put("signed_name", signedName.trim().take(120))
                        org.casemanagement.app.Casework.sessionSubject(sessionNote, sessionSubject)?.let { payload.put("session_subject", it) }
                        // Only once the person ticked it, in answer to the server's authorization problem.
                        withAuthorizationAck(payload, authIssue, authAck)
                        val who = t?.client ?: "track $track"
                        // 4.45.0: this entry's own key, unless this very entry (restored from the draft kept on this phone) was
                        // already on its way when the form was left or the app closed: then that try's key goes again.
                        val entry = draft
                        // The same entry sent again keeps its key; one changed since an earlier try gets a new key (FormDraft.idemFor).
                        payload.put("idem_key", entry.idemFor("log_hours" + org.json.JSONObject(payload.toString()).also { it.remove("idem_key") }.toString(), idem, lastTry) { lastTry = it })
                        // The draft is removed with the save itself, in the scope that outlives this screen (Saving.kt, finishTogether).
                        val saved = try { saveOrQueue(api, "log_hours", payload, if (noteOnly) "Session note: $who" else "Hours: ${hoursText(h)} on $who", "Hours logged.", settled = { entry.clear() }) }
                        catch (e: ApiException) {
                            // Outside the authorization, from a server that lets staff confirm: the problem is named, and the
                            // hours are logged only once the person says to.
                            val problem = authorizationIssue(e.message)
                            if (problem != null) {
                                authIssue = problem; authAck = false
                                throw ApiException(logAnywayHelp(problem, "these hours", "Log hours"), e.status, e.network, e.reply)
                            }
                            fieldErrors = logHoursFieldErrors(e.reply, e.message); throw e
                        }
                        val r = saved.reply
                        val said = if (r == null || r.optBoolean("deduplicated")) saved.message
                            else logHoursMessage(h, sessionNote.isNotBlank(), noteOnly || (r.optBoolean("note_saved") && r.has("hours_logged") && !r.optBoolean("hours_logged")))
                        // 4.34.0: the website's reminder when the track has no homework.
                        // 4.45.0: the form stays open for the next entry, with what was logged said above it.
                        notice = listOfNotNull(said, r?.str("reminder")).joinToString(" ")
                        entry.reopen()
                        // 4.49.0: the hours box is empty again too, as on the iPhone (the next entry's hours are typed, not inherited).
                        hours = ""; description = ""; miles = ""; sessionNote = ""; signature.clear(); signedName = ""; sessionSubject = ""
                        idem = java.util.UUID.randomUUID().toString(); lastTry = ""
                        authIssue = null; authAck = false; fieldErrors = emptyMap()
                        edits?.dirty = false
                    }
                }
            }
        }
        // A named way out beside the system's Back; it asks first when an entry was typed and not logged.
        SecondaryButton("Done") { if (!busy) { if (back != null) back.onBackPressed() else nav.popBackStack() } }
    }
}
