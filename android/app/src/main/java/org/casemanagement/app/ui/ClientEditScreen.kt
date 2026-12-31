package org.casemanagement.app.ui

import androidx.compose.material3.Checkbox
import androidx.compose.material3.Text
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.selection.toggleable
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import kotlinx.coroutines.launch
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.unit.dp
import androidx.navigation.NavHostController
import org.casemanagement.app.Api
import org.casemanagement.app.ApiException
import org.casemanagement.app.clientSnapshot
import org.casemanagement.app.customProblemsByField
import org.casemanagement.app.mergeReloaded
import org.casemanagement.app.openedValues
import org.casemanagement.app.parseOffices
import org.casemanagement.app.CustomField
import org.casemanagement.app.customBody
import org.casemanagement.app.parseCustomFields
import org.casemanagement.app.prefillCount
import org.casemanagement.app.objects
import org.casemanagement.app.str
import org.json.JSONObject
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.error
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription

val A11Y_FORMATS = listOf("Standard print", "Large print", "Plain text", "Braille-ready (BRF)", "Audio", "Accessible PDF")
val A11Y_CONTACTS = listOf("No preference", "Email", "Phone", "Client portal", "Postal mail")
val BUILT_IN_STATUSES = listOf("Pending Assessment", "Waitlist", "Active Training", "On Hold", "Closed - Rehabilitated", "Closed - Other")

/** The states and territories a client can live in (the server's US_STATES, 4.19.0): code to name. */
val US_STATES = listOf(
    "AL" to "Alabama",
    "AK" to "Alaska",
    "AZ" to "Arizona",
    "AR" to "Arkansas",
    "CA" to "California",
    "CO" to "Colorado",
    "CT" to "Connecticut",
    "DE" to "Delaware",
    "DC" to "District of Columbia",
    "FL" to "Florida",
    "GA" to "Georgia",
    "HI" to "Hawaii",
    "ID" to "Idaho",
    "IL" to "Illinois",
    "IN" to "Indiana",
    "IA" to "Iowa",
    "KS" to "Kansas",
    "KY" to "Kentucky",
    "LA" to "Louisiana",
    "ME" to "Maine",
    "MD" to "Maryland",
    "MA" to "Massachusetts",
    "MI" to "Michigan",
    "MN" to "Minnesota",
    "MS" to "Mississippi",
    "MO" to "Missouri",
    "MT" to "Montana",
    "NE" to "Nebraska",
    "NV" to "Nevada",
    "NH" to "New Hampshire",
    "NJ" to "New Jersey",
    "NM" to "New Mexico",
    "NY" to "New York",
    "NC" to "North Carolina",
    "ND" to "North Dakota",
    "OH" to "Ohio",
    "OK" to "Oklahoma",
    "OR" to "Oregon",
    "PA" to "Pennsylvania",
    "RI" to "Rhode Island",
    "SC" to "South Carolina",
    "SD" to "South Dakota",
    "TN" to "Tennessee",
    "TX" to "Texas",
    "UT" to "Utah",
    "VT" to "Vermont",
    "VA" to "Virginia",
    "WA" to "Washington",
    "WV" to "West Virginia",
    "WI" to "Wisconsin",
    "WY" to "Wyoming",
    "AS" to "American Samoa",
    "GU" to "Guam",
    "MP" to "Northern Mariana Islands",
    "PR" to "Puerto Rico",
    "VI" to "U.S. Virgin Islands",
)

/**
 * 4.34.0: a date typed as year-month-day that is a real date, today or earlier; blank is fine
 * (the field is optional).
 */
fun pastOrToday(text: String, todayIs: String = today()): Boolean {
    val t = text.trim()
    if (t.isEmpty()) return true
    if (!Regex("^\\d{4}-\\d{2}-\\d{2}$").matches(t)) return false
    val real = try { java.time.LocalDate.parse(t); true } catch (e: Exception) { false }
    return real && t <= todayIs && t >= "1900-01-01"
}

/** 4.34.0: save_client's refusal of a possible duplicate (409, duplicate true). */
fun duplicateRefusal(status: Int, reply: JSONObject?): Boolean = status == 409 && reply?.optBoolean("duplicate") == true

/** The form's fields named by the server's 422 messages ("IPE date: …"). */
val CLIENT_ERROR_FIELDS = listOf("IPE amendment date" to "ipe_amended_on", "IPE date" to "ipe_date", "Date of birth" to "dob", "The date of birth" to "dob",
    "Say why the client is going On Hold" to "status_note",
    // 4.35.0: an older server's one-message refusals of the return date and the onset age.
    "Enter the expected return date" to "on_hold_until", "Age when vision loss began" to "vision_onset_age")

/** 4.35.0: the vision statuses when the server sent none (as the iPhone app). */
val VISION_STATUSES_FALLBACK = listOf("Totally blind", "Legally blind", "Low vision", "Other visual impairment", "No visual impairment")

/**
 * 4.34.0: a refusal's field errors: the reply's errors map when it has one (keys as the server
 * names them), otherwise the one message tied to the field its start names in [byPrefix].
 */
fun serverFieldErrors(reply: JSONObject?, byPrefix: List<Pair<String, String>> = emptyList(), message: String? = null): Map<String, String>? {
    val errs = reply?.optJSONObject("errors")
    if (errs != null && errs.length() > 0) return errs.keys().asSequence().mapNotNull { k -> errs.optString(k).takeIf { it.isNotBlank() }?.let { k to it } }.toMap()
    val m = message ?: return null
    return byPrefix.firstOrNull { m.startsWith(it.first) }?.let { mapOf(it.second to m) }
}

/** A tick box that is one stop, read with its label and state. */
@Composable
fun Tick(label: String, checked: Boolean, error: String? = null,
         /** 4.45.0: what is read for the box when that is more than its [label] (a tick of a group says the group's name first). */
         spoken: String? = null,
         /** 4.45.0: false when the [error] is already shown beside the group: it is still read with the box. */
         showError: Boolean = true,
         onChange: (Boolean) -> Unit) {
    // 4.29.0: an error belongs to the tick box itself (read with it), as with Choice.
    val edits = LocalFormEdits.current
    Row(Modifier.fillMaxWidth().heightIn(min = 48.dp).focusRingRow().toggleable(checked, role = Role.Checkbox, onValueChange = { edits?.dirty = true; onChange(it) })
        .let { m -> if (error != null) m.semantics { error(error) } else m }
        .let { m -> if (spoken != null) m.semantics { contentDescription = spoken } else m },
        verticalAlignment = Alignment.CenterVertically) {
        Checkbox(checked = checked, onCheckedChange = null)
        Text(label, modifier = Modifier.padding(start = 8.dp).let { m -> if (spoken != null) m.clearAndSetSemantics { } else m })
    }
    if (error != null && showError) Text(error, color = androidx.compose.material3.MaterialTheme.colorScheme.error, style = androidx.compose.material3.MaterialTheme.typography.bodySmall,
        modifier = Modifier.padding(start = 16.dp, bottom = 4.dp).clearAndSetSemantics { })
}


/** One of the organisation's own fields, edited as its type asks ("" is Not answered). */
@Composable
private fun CustomFieldInput(f: CustomField, value: String, error: String? = null, onChange: (String) -> Unit) {
    val label = f.label + if (f.required) " (required)" else ""
    val hint = f.hint.ifBlank { null }
    when (f.type) {
        "choice", "yesno" -> Choice(label, value, listOf("" to "Not answered") + (f.options + listOfNotNull(value.takeIf { it.isNotEmpty() && it !in f.options })).map { it to it }, error, onChange = onChange)
        "textarea" -> Field(label, value, onChange, hint = hint, singleLine = false, minLines = 3, error = error)
        "number" -> Field(label, value, onChange, hint = hint, keyboard = KeyboardType.Decimal, error = error)
        "date" -> DateField(f.label, value, onChange, required = f.required, extra = listOfNotNull(hint, if (f.required) null else "leave empty for Not answered").joinToString(", "), error = error)
        else -> Field(label, value, onChange, hint = hint, error = error)
    }
}

/** A new client (id 0) or a client's details, as the website's client form and the iPhone app's. */
@Composable
fun ClientEditScreen(api: Api, nav: NavHostController, id: Int) {
    // 4.45.0: a staff list that did not load is said, with a way to load it again that keeps what was typed
    // (before, the instructor list was silently empty), as the iPhone app.
    var staffError by remember { mutableStateOf<String?>(null) }
    var staffAgain by remember { mutableStateOf<List<JSONObject>?>(null) }
    var staffBusy by remember { mutableStateOf(false) }
    val staffScope = rememberCoroutineScope()
    suspend fun loadStaff(): List<JSONObject> = try {
        api.call("staff").optJSONArray("staff").objects().filter { it.optBoolean("can_clients", true) }.also { staffError = null }
    } catch (e: Exception) { staffError = staffListError(e.message); emptyList() }
    val loaded = rememberLoaded(id) {
        val r = if (id > 0) api.call("client", mapOf("id" to id.toString())).also { api.noteClientDetail(it) } else null
        // The texting agreement (4.17.0) rides along on the client, as the form reads it.
        val c = r?.optJSONObject("client")?.put("_texting", r.optJSONObject("texting"))
        val staff = if (api.scoped) emptyList() else loadStaff()
        // A new client (4.25.0): the organisation's own fields and offices come with the form's lists.
        val form = c ?: JSONObject().also { n ->
            val o = try { api.call("form_options") } catch (e: Exception) { null }
            n.put("custom_fields_edit", o?.optJSONArray("custom_fields") ?: org.json.JSONArray()).put("offices", o?.optJSONArray("offices") ?: org.json.JSONArray())
        }
        form to staff
    }
    Show(loaded, "the client") { (c, staff) ->
        ClientForm(api, nav, id, c, staffAgain ?: staff, onReload = { loaded.reload() }, loadFailed = !loaded.loading && loaded.error != null,
            staffError = staffError, staffBusy = staffBusy, onStaffRetry = {
                if (!staffBusy) staffScope.launch { staffBusy = true; try { staffAgain = loadStaff().takeIf { staffError == null } } finally { staffBusy = false } }
            })
    }
}

/** The texting agreement as the form opened it (4.28.0), kept with the snapshot so Reload and Save can tell what was changed here. */
private fun formSnapshot(c: JSONObject): JSONObject {
    val t = c.optJSONObject("_texting")
    return clientSnapshot(c).put("_sms_agreed", t?.optBoolean("agreed") ?: false).put("_sms_source", t?.str("source") ?: "In person")
}

@Composable
private fun ClientForm(api: Api, nav: NavHostController, id: Int, c: JSONObject, staff: List<JSONObject>, onReload: () -> Unit, loadFailed: Boolean,
                       staffError: String? = null, staffBusy: Boolean = false, onStaffRetry: () -> Unit = {}) {
    val statuses = api.formList("client_statuses", BUILT_IN_STATUSES).let { l -> c.str("status")?.let { if (it in l) l else l + it } ?: l }
    val types = api.formList("client_types", listOf("VR", "Pre-ETS"))
    val reasons = api.formList("closure_reasons", listOf("Goals met", "Declined services", "Moved", "Unable to contact", "Other"))
    var name by rememberSaveable { mutableStateOf(c.str("name") ?: "") }
    var status by rememberSaveable { mutableStateOf(c.str("status") ?: "Pending Assessment") }
    var statusNote by rememberSaveable { mutableStateOf("") }
    var type by rememberSaveable { mutableStateOf(c.str("client_type") ?: types.first()) }
    var dob by rememberSaveable { mutableStateOf(c.str("dob") ?: "") }
    var phone by rememberSaveable { mutableStateOf(c.str("phone") ?: "") }
    var email by rememberSaveable { mutableStateOf(c.str("email") ?: "") }
    var emailConfirmed by rememberSaveable { mutableStateOf(false) }
    var address by rememberSaveable { mutableStateOf(c.str("address") ?: "") }
    var usState by rememberSaveable { mutableStateOf(c.str("state") ?: "") }
    // Required for a new client and for one whose state is known (as the website); an older record with none can still be saved.
    val stateRequired = id == 0 || !c.str("state").isNullOrEmpty()
    // 4.49.0: the client's own time zone, as the website's client form ("" is the state's usual one). It is sent only
    // when changed here, and the server stores it with the state, so a change needs the state chosen.
    var zone by rememberSaveable { mutableStateOf(c.str("time_zone") ?: "") }
    var assigned by rememberSaveable { mutableStateOf(if (c.isNull("assigned_to") || !c.has("assigned_to")) (if (id == 0) api.userId else 0) else c.optInt("assigned_to")) }
    var counselorName by rememberSaveable { mutableStateOf(c.str("counselor_name") ?: "") }
    var counselorAgency by rememberSaveable { mutableStateOf(c.str("counselor_agency") ?: "") }
    var counselorEmail by rememberSaveable { mutableStateOf(c.str("counselor_email") ?: "") }
    var counselorPhone by rememberSaveable { mutableStateOf(c.str("counselor_phone") ?: "") }
    var counselorConfirmed by rememberSaveable { mutableStateOf(false) }
    var format by rememberSaveable { mutableStateOf(c.str("a11y_format") ?: "") }
    var contact by rememberSaveable { mutableStateOf(c.str("a11y_contact") ?: "") }
    var tech by rememberSaveable { mutableStateOf(c.str("a11y_primary_tech") ?: "") }
    var a11yNotes by rememberSaveable { mutableStateOf(c.str("a11y_notes") ?: "") }
    var screenReader by rememberSaveable { mutableStateOf(c.optBoolean("a11y_screen_reader")) }
    var guardianName by rememberSaveable { mutableStateOf(c.str("guardian_name") ?: "") }
    var guardianPhone by rememberSaveable { mutableStateOf(c.str("guardian_phone") ?: "") }
    var guardianEmail by rememberSaveable { mutableStateOf(c.str("guardian_email") ?: "") }
    var school by rememberSaveable { mutableStateOf(c.str("school") ?: "") }
    var vrCase by rememberSaveable { mutableStateOf(c.str("vr_case_number") ?: "") }
    var ipeGoal by rememberSaveable { mutableStateOf(c.str("ipe_goal") ?: "") }
    // 4.34.0: the IPE dates, as the website's client form.
    var ipeDate by rememberSaveable { mutableStateOf(c.str("ipe_date") ?: "") }
    var ipeAmended by rememberSaveable { mutableStateOf(c.str("ipe_amended_on") ?: "") }
    // 4.35.0: the portal's language, vision, and the On Hold return date, as the website's client form.
    var language by rememberSaveable { mutableStateOf(if (c.str("preferred_language") == "es") "es" else "en") }
    var visionStatus by rememberSaveable { mutableStateOf(c.str("vision_status") ?: "") }
    var onsetAge by rememberSaveable { mutableStateOf(if (c.has("vision_onset_age") && !c.isNull("vision_onset_age")) c.optInt("vision_onset_age").toString() else "") }
    var holdUntil by rememberSaveable { mutableStateOf(c.str("on_hold_until") ?: "") }
    // Only a 4.35.0 server reads language and vision (an older one would show them as saved, and ignore them).
    val has435 = serverAtLeast(api.serverVersion, "4.35")
    // The stored return date goes back only when changed here, so a date now past never blocks other edits.
    val holdChanged = holdUntil.trim() != (c.str("on_hold_until") ?: "")
    val visionList = api.formList("vision_statuses", VISION_STATUSES_FALLBACK).let { l -> visionStatus.takeIf { it.isNotEmpty() && it !in l }?.let { l + it } ?: l }
    // 4.34.0: a possible duplicate refuses the new client until "This is a different person" is ticked.
    var dupAsked by rememberSaveable { mutableStateOf(false) }
    var notDuplicate by rememberSaveable { mutableStateOf(false) }
    // Offices (4.22.0): only when the organisation uses them (the server sends none otherwise).
    val offices = parseOffices(c)
    var office by rememberSaveable { mutableStateOf(if (c.isNull("office_id") || !c.has("office_id")) "" else c.optInt("office_id").toString()) }
    // The organisation's own fields (4.25.0), edited by type; only changed answers are sent.
    val customFields = remember(c) { parseCustomFields(c.optJSONArray("custom_fields_edit")) }
    var custom by rememberSaveable { mutableStateOf(mapOf<Int, String>()) }
    fun customValue(f: CustomField) = custom[f.id] ?: f.value
    fun setCustom(f: CustomField, v: String) { custom = custom + (f.id to v) }
    val counts = c.optJSONObject("device_counts")
    var employer by rememberSaveable { mutableStateOf("") }
    var jobTitle by rememberSaveable { mutableStateOf("") }
    var jobStart by rememberSaveable { mutableStateOf("") }
    var jobHours by rememberSaveable { mutableStateOf("") }
    var wage by rememberSaveable { mutableStateOf("") }
    var independence by rememberSaveable { mutableStateOf("") }
    var atRecommended by rememberSaveable { mutableStateOf(prefillCount(counts?.optInt("recommended") ?: 0)) }
    var atAcquired by rememberSaveable { mutableStateOf(prefillCount(counts?.optInt("acquired") ?: 0)) }
    var atInUse by rememberSaveable { mutableStateOf("") }
    var atNote by rememberSaveable { mutableStateOf("") }
    var reason by rememberSaveable { mutableStateOf("") }
    var reasonNote by rememberSaveable { mutableStateOf("") }
    var employed by rememberSaveable { mutableStateOf("") }
    val texting = c.optJSONObject("_texting")
    var smsConsent by rememberSaveable { mutableStateOf(texting?.optBoolean("agreed") ?: false) }
    var smsSource by rememberSaveable { mutableStateOf(texting?.str("source") ?: "In person") }
    var busy by remember { mutableStateOf(false) }
    var presses by remember { androidx.compose.runtime.mutableIntStateOf(0) }
    var error by remember { mutableStateOf<String?>(null) }
    var notice by remember { mutableStateOf<String?>(null) }
    // 4.28.0: each problem on its own field as well as in the summary above Save.
    var fieldErrors by remember { mutableStateOf<Map<String, String>>(emptyMap()) }
    var customErrors by remember { mutableStateOf<Map<Int, String>>(emptyMap()) }
    // A new client is added once, even when the reply was lost (see sendOnce).
    var idem by rememberSaveable { mutableStateOf("") }
    // 4.28.0: the record the fields were filled from, kept across process death; its updated_at goes as
    // loaded_at, so the server refuses a save over someone else's newer changes (409 conflict).
    var baseJson by rememberSaveable { mutableStateOf(formSnapshot(c).toString()) }
    val base = remember(baseJson) { try { JSONObject(baseJson) } catch (e: Exception) { JSONObject() } }
    var conflict by remember { mutableStateOf(false) }
    var reloading by remember { mutableStateOf(false) }
    val scope = rememberCoroutineScope()
    // Read again after a conflict: what was changed here stays; everything else takes the saved values.
    LaunchedEffect(c) {
        if (!reloading) return@LaunchedEffect
        reloading = false
        fun m(cur: String, key: String, default: String = "") = mergeReloaded(cur, base.str(key) ?: default, c.str(key) ?: default)
        fun idOf(o: JSONObject, key: String, none: Int) = if (o.isNull(key) || !o.has(key)) none else o.optInt(key)
        name = m(name, "name"); status = m(status, "status", "Pending Assessment"); type = m(type, "client_type", types.first())
        dob = m(dob, "dob"); phone = m(phone, "phone"); email = m(email, "email"); address = m(address, "address"); usState = m(usState, "state")
        zone = m(zone, "time_zone")
        val noOne = if (id == 0) api.userId else 0
        assigned = mergeReloaded(assigned, idOf(base, "assigned_to", noOne), idOf(c, "assigned_to", noOne))
        office = mergeReloaded(office, idOf(base, "office_id", -1).let { if (it < 0) "" else it.toString() }, idOf(c, "office_id", -1).let { if (it < 0) "" else it.toString() })
        counselorName = m(counselorName, "counselor_name"); counselorAgency = m(counselorAgency, "counselor_agency")
        counselorEmail = m(counselorEmail, "counselor_email"); counselorPhone = m(counselorPhone, "counselor_phone")
        format = m(format, "a11y_format"); contact = m(contact, "a11y_contact"); tech = m(tech, "a11y_primary_tech"); a11yNotes = m(a11yNotes, "a11y_notes")
        screenReader = mergeReloaded(screenReader, base.optBoolean("a11y_screen_reader"), c.optBoolean("a11y_screen_reader"))
        guardianName = m(guardianName, "guardian_name"); guardianPhone = m(guardianPhone, "guardian_phone"); guardianEmail = m(guardianEmail, "guardian_email")
        school = m(school, "school"); vrCase = m(vrCase, "vr_case_number"); ipeGoal = m(ipeGoal, "ipe_goal")
        ipeDate = m(ipeDate, "ipe_date"); ipeAmended = m(ipeAmended, "ipe_amended_on")
        language = m(language, "preferred_language", "en"); visionStatus = m(visionStatus, "vision_status"); onsetAge = m(onsetAge, "vision_onset_age")
        val fresh = formSnapshot(c)
        smsConsent = mergeReloaded(smsConsent, base.optBoolean("_sms_agreed"), fresh.optBoolean("_sms_agreed"))
        smsSource = mergeReloaded(smsSource, base.optString("_sms_source"), fresh.optString("_sms_source"))
        baseJson = fresh.toString()
        conflict = false; error = null
        notice = "Read again. The other changes are now shown, and what you changed here is kept. Check the form, then save again."
    }
    // A reload that failed leaves Reload usable again (4.28.0).
    LaunchedEffect(loadFailed) { if (loadFailed) reloading = false }
    val oldStatus = c.str("status")
    val closing = status.startsWith("Closed") && status != oldStatus
    val statusChanged = id > 0 && status != oldStatus

    Page {
        Heading(if (id == 0) "Add a client" else "Edit " + (c.str("name") ?: "client"), large = true)
        NoticeText(notice)
        Field("Full name", name, { name = it }, required = true, error = fieldErrors["name"])
        if (dupAsked) Tick("This is a different person", notDuplicate) { notDuplicate = it }
        Choice("Status", status, statuses.map { it to it }) { status = it }
        // 4.34.0: as the website, the label says it is required for On Hold (no extra hint line).
        if (statusChanged) Field(if (status == "On Hold") "Reason for status change (required for On Hold)" else "Reason for status change (recorded in the history)",
            statusNote, { statusNote = it }, error = fieldErrors["status_note"])
        // 4.35.0: shown while the status is On Hold (already On Hold, only the date can change).
        if (holdDateShown(status)) DateField("Expected return date", holdUntil, { holdUntil = it }, extra = "On Hold only, today or later, leave empty for none",
            range = DateRange.notPast(), error = fieldErrors["on_hold_until"])
        if (closing) {
            Choice("Why the case is closed", reason, listOf("" to "Choose a reason") + reasons.map { it to it }, fieldErrors["reason"], required = true) { reason = it }
            if (reason == "Other") Field("Say why", reasonNote, { reasonNote = it })
            Choice("Employed at closure", employed, listOf("" to "Not recorded", "yes" to "Yes", "no" to "No")) { employed = it }
            if (employed == "yes") {
                Field("Employer", employer, { employer = it })
                Field("Job title", jobTitle, { jobTitle = it })
                DateField("Job start date", jobStart, { jobStart = it }, extra = EMPTY_FOR_NONE)
                Field("Hours a week", jobHours, { jobHours = it }, hint = "optional", keyboard = KeyboardType.Decimal, error = fieldErrors["closure_hours"])
                Field("Hourly wage in dollars", wage, { wage = it }, hint = "optional", keyboard = KeyboardType.Decimal, error = fieldErrors["closure_wage"])
            }
            Field("Independence outcome", independence, { independence = it }, hint = "optional, for a goal without a job, such as reading mail on their own", singleLine = false)
            Field("Devices recommended", atRecommended, { atRecommended = it }, hint = "optional, 0 to 99", keyboard = KeyboardType.Number)
            Field("Devices the client got", atAcquired, { atAcquired = it }, hint = "optional, 0 to 99", keyboard = KeyboardType.Number)
            Choice("Using their devices at closure?", atInUse, listOf("" to "Not recorded", "yes" to "Yes", "no" to "No")) { atInUse = it }
            Field("Technology note", atNote, { atNote = it }, hint = "optional, such as a device still on order")
            if (status == "Closed - Rehabilitated" && email.isNotBlank()) NoticeText("Saving this emails the client the outcome survey, if their email address is confirmed.")
        }
        Choice("Client type", type, types.map { it to it }) { type = it }
        // As the website: only a Pre-ETS student has a school.
        if (type == "Pre-ETS") Field("School", school, { school = it })
        DateField("Date of birth", dob, { dob = it }, extra = EMPTY_FOR_NONE, range = DateRange.notFuture(), error = fieldErrors["dob"])
        // A new number needs the client's agreement again (the server clears it too).
        Field("Phone", phone, { phone = it; if (it.trim() != (c.str("phone") ?: "").trim()) smsConsent = false }, keyboard = KeyboardType.Phone)
        // Texts (4.17.0), as the website's client form: after STOP, only the client's START turns them back on.
        if (texting?.optBoolean("opted_out") == true) Text(texting.optString("words"))
        else if (phone.isNotBlank()) {
            Tick("The client agreed to text messages at this number", smsConsent) { smsConsent = it }
            if (smsConsent) Choice("How they agreed", smsSource, listOf("In person", "By phone", "In writing", "Referral form", "Client portal").map { it to it }) { smsSource = it }
        }
        Field("Email", email, { email = it }, keyboard = KeyboardType.Email)
        if (email.isNotBlank() && (c.optBoolean("email_verified").not() || email.trim() != (c.str("email") ?: ""))) Tick("I confirmed this email address with the client", emailConfirmed) { emailConfirmed = it }
        Field("Address", address, { address = it }, singleLine = false)
        // Required (4.19.0): it sets the client's time zone for reminders and texts.
        Choice(if (stateRequired) "State" else "State, not recorded yet", usState, listOf("" to "Choose a state") + US_STATES, fieldErrors["state"], required = stateRequired) { usState = it }
        // 4.49.0: the website's choice and words; plain options, nothing said while moving through them.
        Choice(org.casemanagement.app.CLIENT_ZONE_LABEL, zone, org.casemanagement.app.clientZoneChoices(c.str("time_zone"))) { zone = it }
        if (offices.isNotEmpty()) Choice("Office", office, listOf("" to if (id == 0) "Your own office" else "No office") + offices.map { it.id.toString() to it.name }) { office = it }
        if (api.scoped) Text("Assigned instructor: you. Your account works only its own caseload, so clients you add or edit stay assigned to you.")
        else {
            if (staffError != null) {
                // Not the form's error summary: it does not take focus from what is being typed.
                NoticeText(staffError)
                SecondaryButton(if (staffBusy) "Loading staff…" else STAFF_RETRY_LABEL) { onStaffRetry() }
            }
            // The instructor already on the record stays chosen (and named as far as is known) while the list is missing.
            Choice("Assigned instructor", assigned.toString(), assignedChoices(staff.map { it.optInt("id") to it.optString("name") }, assigned)) { assigned = it.toInt() }
        }
        Heading("Guardian")
        Field("Guardian name", guardianName, { guardianName = it }, hint = "optional")
        Field("Guardian phone", guardianPhone, { guardianPhone = it }, hint = "optional", keyboard = KeyboardType.Phone)
        Field("Guardian email", guardianEmail, { guardianEmail = it }, hint = "optional", keyboard = KeyboardType.Email)
        Heading("VR counselor")
        Field("Counselor name", counselorName, { counselorName = it })
        Field("Agency", counselorAgency, { counselorAgency = it })
        Field("Counselor email", counselorEmail, { counselorEmail = it }, keyboard = KeyboardType.Email)
        if (counselorEmail.isNotBlank() && (c.optBoolean("counselor_verified").not() || counselorEmail.trim() != (c.str("counselor_email") ?: ""))) Tick("I confirmed this email address with the counselor", counselorConfirmed) { counselorConfirmed = it }
        Field("Counselor phone", counselorPhone, { counselorPhone = it }, keyboard = KeyboardType.Phone)
        Field("VR case number", vrCase, { vrCase = it }, hint = "optional")
        Field("IPE employment goal", ipeGoal, { ipeGoal = it }, hint = "optional")
        DateField("IPE date", ipeDate, { ipeDate = it }, extra = "today or earlier, leave empty for none", range = DateRange.notFuture(), error = fieldErrors["ipe_date"])
        DateField("IPE amended on", ipeAmended, { ipeAmended = it }, extra = "today or earlier, leave empty for none", range = DateRange.notFuture(), error = fieldErrors["ipe_amended_on"])
        Heading("Accessibility")
        if (has435) {
            Choice("Preferred language (the client's portal and emails use it)", language, languageChoices()) { language = it }
            Choice("Vision status", visionStatus, listOf("" to "Not recorded") + visionList.map { it to it }, error = fieldErrors["vision_status"]) { visionStatus = it }
            Field("Age when vision loss began", onsetAge, { onsetAge = it }, hint = "0 to 120, optional", keyboard = KeyboardType.Number, error = fieldErrors["vision_onset_age"])
        }
        Choice("Preferred format", format, listOf("" to "Not set") + A11Y_FORMATS.map { it to it }) { format = it }
        Choice("Preferred contact", contact, listOf("" to "Not set") + A11Y_CONTACTS.map { it to it }) { contact = it }
        Field("Primary technology", tech, { tech = it })
        Tick("Uses a screen reader", screenReader) { screenReader = it }
        Field("Accessibility notes", a11yNotes, { a11yNotes = it }, hint = "optional", singleLine = false)
        if (customFields.isNotEmpty()) {
            Heading("More details")
            customFields.forEach { f -> CustomFieldInput(f, customValue(f), customErrors[f.id]) { setCustom(f, it) } }
        }
        ErrorText(error, focusKey = presses)
        // 4.28.0: someone else saved this client since it was opened: read it again, keeping what was typed here.
        if (conflict) SecondaryButton("Reload, keeping my changes") { if (!reloading) { reloading = true; notice = null; onReload() } }
        PrimaryButton(if (id == 0) "Add client" else "Save changes", busy = busy) {
            presses++
            if (busy) return@PrimaryButton
            notice = null
            val zoneChanged = zone != (base.str("time_zone") ?: "")
            fieldErrors = listOfNotNull(
                if (name.isBlank()) "name" to "Enter the client's full name." else null,
                if (closing && reason.isEmpty()) "reason" to "Choose why the case is closed." else null,
                if (usState.isEmpty() && (stateRequired || zoneChanged)) "state" to CLIENT_STATE_NEEDED else null,
                if (statusChanged && status == "On Hold" && statusNote.isBlank()) "status_note" to "Say why the client is going On Hold (for example, waiting for the authorization)." else null,
                if (!pastOrToday(dob)) "dob" to "Date of birth: must be today or earlier." else null,
                if (!pastOrToday(ipeDate)) "ipe_date" to "IPE date: must be today or earlier." else null,
                if (!pastOrToday(ipeAmended)) "ipe_amended_on" to "IPE amended on: must be today or earlier." else null,
                if (holdDateShown(status) && holdChanged) holdDateRule(holdUntil)?.let { "on_hold_until" to it } else null,
                if (has435) onsetAgeRule(onsetAge)?.let { "vision_onset_age" to it } else null,
                // 4.49.0: hours and money are typed one way in every app (TypedNumber): a comma only groups thousands.
                // (The server takes every comma out, so "12,5" was 125.)
                if (closing && employed == "yes") commaProblem(moneyInput(jobHours), "Hours a week")?.let { "closure_hours" to it } else null,
                if (closing && employed == "yes") commaProblem(moneyInput(wage), "Hourly wage in dollars")?.let { "closure_wage" to it } else null,
            ).toMap()
            customErrors = customProblemsByField(customFields, custom, requireAnswers = id == 0)
            // 4.30.0: the summary lists every problem, in the form's order.
            val all = errorSummary(listOf("name", "status_note", "on_hold_until", "reason", "closure_hours", "closure_wage", "dob", "state", "ipe_date", "ipe_amended_on", "vision_status", "vision_onset_age").map { fieldErrors[it] } + customErrors.values)
            if (all != null) { error = all; return@PrimaryButton }
            scope.launchSave({ busy = it }, { error = it }) {
                val b = JSONObject().put("id", id).put("name", name.trim()).put("status", status).put("client_type", type)
                    .put("dob", dob.trim()).put("phone", phone.trim()).put("email", email.trim()).put("address", address.trim())
                    .put("counselor_name", counselorName.trim()).put("counselor_agency", counselorAgency.trim())
                    .put("counselor_email", counselorEmail.trim()).put("counselor_phone", counselorPhone.trim())
                    .put("a11y_format", format).put("a11y_contact", contact).put("a11y_primary_tech", tech.trim())
                    .put("a11y_screen_reader", screenReader).put("a11y_notes", a11yNotes.trim())
                    .put("guardian_name", guardianName.trim()).put("guardian_phone", guardianPhone.trim()).put("guardian_email", guardianEmail.trim())
                    .put("vr_case_number", vrCase.trim()).put("ipe_goal", ipeGoal.trim())
                    .put("ipe_date", ipeDate.trim()).put("ipe_amended_on", ipeAmended.trim())
                if (type == "Pre-ETS") b.put("school", school.trim())
                // 4.35.0: a 4.34.0 server ignores these; the server keeps what is stored for a key not sent.
                if (has435) b.put("preferred_language", language).put("vision_status", visionStatus).put("vision_onset_age", onsetAge.trim())
                if (holdDateShown(status)) b.put("on_hold_until", if (holdChanged) holdUntil.trim() else "")
                // A new client left on "Your own office" sends nothing, so the server gives them the creator's office.
                if (offices.isNotEmpty() && (id > 0 || office.isNotEmpty())) b.put("office_id", office.toIntOrNull() ?: JSONObject.NULL)
                customBody(customFields, custom)?.let { b.put("custom", it) }
                if (!api.scoped) b.put("assigned_to", assigned)
                // Sent only when chosen: a server before 4.19.0 ignores it, and an empty one is refused.
                if (usState.isNotEmpty()) b.put("state", usState)
                // 4.49.0: the time zone only when changed here ("" puts back the state's usual one); the server keeps the stored one otherwise.
                if (zoneChanged && usState.isNotEmpty()) b.put("time_zone", zone)
                // 4.28.0: the texting agreement goes only when it was set here (a new client, or changed on this form),
                // so saving never records or withdraws it under this person on someone else's behalf.
                val smsChanged = id == 0 || smsConsent != base.optBoolean("_sms_agreed") || (smsConsent && smsSource != base.optString("_sms_source"))
                if (texting?.optBoolean("opted_out") != true && smsChanged) b.put("sms_consent", smsConsent && phone.isNotBlank()).put("sms_consent_source", smsSource)
                if (statusChanged && statusNote.isNotBlank()) b.put("status_note", statusNote.trim())
                if (emailConfirmed) b.put("email_verified", true)
                if (counselorConfirmed) b.put("counselor_verified", true)
                if (closing) {
                    b.put("closure_reason", reason).put("closure_note", reasonNote.trim()).put("closure_employed", employed)
                        .put("closure_independence", independence.trim())
                        .put("closure_at_recommended", atRecommended.trim()).put("closure_at_acquired", atAcquired.trim())
                        .put("closure_at_in_use", atInUse).put("closure_at_note", atNote.trim())
                    if (employed == "yes") b.put("closure_employer", employer.trim()).put("closure_job_title", jobTitle.trim())
                        .put("closure_job_start", jobStart.trim()).put("closure_hours", jobHours.trim()).put("closure_wage", wage.trim())
                }
                // 4.34.0: a new client is checked for duplicates first (dup_check); a refusal shows
                // "This is a different person", and ticking it sends not_duplicate (a new retry key follows
                // from the changed body).
                if (id == 0) { b.put("dup_check", 1); if (dupAsked && notDuplicate) b.put("not_duplicate", 1) }
                val r = if (id == 0) try { api.callOnce("save_client", b, idem, { idem = it }, "the new client") } catch (e: ApiException) {
                    if (duplicateRefusal(e.status, e.reply)) {
                        dupAsked = true; notDuplicate = false
                        fieldErrors = fieldErrors + ("name" to (e.message ?: ""))
                    } else serverFieldErrors(e.reply, CLIENT_ERROR_FIELDS, e.message)?.let { fieldErrors = fieldErrors + it }
                    throw e
                } else {
                    base.str("updated_at")?.let { b.put("loaded_at", it) }
                    // 4.28.0: what the form opened with (the keys sent), so a 409 names only what the other person changed.
                    b.put("orig", openedValues(b, base))
                    try { api.call("save_client", body = b) } catch (e: ApiException) {
                        // The server names the fields someone else changed; Reload is offered next to the message.
                        if (e.status == 409 && e.reply?.optBoolean("conflict") == true) conflict = true
                        // 4.34.0: a refused date or On Hold reason belongs to its field.
                        else serverFieldErrors(e.reply, CLIENT_ERROR_FIELDS, e.message)?.let { fieldErrors = fieldErrors + it }
                        throw e
                    }
                }
                Flash.pending = listOfNotNull(
                    if (id == 0) "Client added." else "Client saved.",
                    if (r.optBoolean("unarchived")) "The archived record was reopened." else null,
                    when { r.isNull("survey_sent") || !r.has("survey_sent") -> null; r.optBoolean("survey_sent") -> "An outcome survey was emailed to the client."; else -> "No outcome survey was emailed." },
                    r.str("duplicate_warning"),
                    r.str("advisory"),
                    // 4.49.0: the phone number changed, so texts are off until the client agrees again (as the website says).
                    r.str("sms_note"),
                ).joinToString(" ")
                if (id == 0) { nav.popBackStack(); nav.navigate("client/${r.optInt("client_id")}") } else nav.popBackStack()
            }
        }
    }
}
