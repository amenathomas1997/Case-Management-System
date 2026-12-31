package org.casemanagement.app.ui

import org.casemanagement.app.str
import org.json.JSONObject

/*
 * 4.45.0: the client record and its tracks brought level with the iPhone app: the pure pieces
 * (wording, payloads, rules), kept apart from the screens so they can be tested.
 */

/* ---------- Guardian consent on the record ---------- */

/** The consent as the client page words it (the iPhone app's ConsentState.summary). */
fun consentSummary(c: JSONObject?): String {
    if (c == null) return "No guardian consent on file."
    val who = c.str("signed_name") ?: "the guardian"
    val signed = shortDate(c.str("signed_at"))
    val parts = mutableListOf<String>()
    when (c.optString("state")) {
        "Withdrawn" -> parts.add("Withdrawn ${shortDate(c.str("withdrawn_at"))} (signed by $who on $signed)")
        "Expired" -> parts.add("Expired on ${shortDate(c.str("expires"))} (signed by $who on $signed)")
        "Signed" -> parts.add("Signed by $who on $signed, valid until ${shortDate(c.str("expires"))}")
    }
    c.str("pending_sent_at")?.let { parts.add("Requested ${shortDate(it)}, awaiting signature") }
    return if (parts.isEmpty()) "No guardian consent on file." else parts.joinToString(". ")
}

/** Whether a new request may be sent now (a server that does not say allows it, as before). */
fun consentCanRequest(c: JSONObject?): Boolean = c?.optBoolean("can_request", true) ?: false

/** The button that opens the request form: the server's own words ("Send consent request", "Resend consent request"). */
fun consentRequestLabel(c: JSONObject?): String = c?.str("request_label") ?: "Send consent request"

fun consentFormTitle(c: JSONObject?): String = if (consentRequestLabel(c).contains("Resend")) "Resend consent request" else "Send consent request"

const val CONSENT_REPLACES_TEXT = "Sending a new request turns off any earlier consent link that has not been signed."
const val CONSENT_SEND_LABEL = "Email consent form"
const val CONSENT_RESTORED = "The guardian details you typed before were restored."

/** 4.45.0: said in the record's Guardian consent section when its status could not be read (no answer, or the server failed). */
const val CONSENT_NOT_LOADED = "The guardian consent could not be loaded. Check the connection, then try again."

/** Whether a failed read of the consent status is said in the section: no answer or a server fault, not a refusal (no permission, no such section). */
fun consentReadFailed(status: Int, network: Boolean): Boolean = network || status == 0 || status >= 500

/** Asked before the consent form is emailed, as the website asks. */
fun consentSendQuestion(email: String): String = "Email the consent form to ${email.trim()}? Any earlier unsigned consent link stops working."

fun consentDraftKey(clientId: Int): String = "consent-$clientId"

/** The consent form's own checks, in the iPhone app's words: the field and what to fix, or null. */
fun consentFormCheck(name: String, email: String): Pair<String, String>? = when {
    name.isBlank() -> "guardian_name" to "Guardian name: enter the guardian's name."
    !email.contains("@") -> "guardian_email" to "Guardian email: enter the guardian's email address in the form name@example.com."
    else -> null
}

/* ---------- Contact links ---------- */

/** A maps link with directions to [address]; null when there is none. */
fun mapsLink(address: String?): String? {
    val a = address?.trim().orEmpty()
    return if (a.isEmpty()) null else "geo:0,0?q=" + java.net.URLEncoder.encode(a, "UTF-8").replace("+", "%20")
}

/** A number the phone can dial ("tel:" with digits and a leading +), or null when it holds no digits. */
fun telLink(phone: String?): String? {
    val digits = phone.orEmpty().filter { it.isDigit() || it == '+' }
    return if (digits.none { it.isDigit() }) null else "tel:$digits"
}

/* ---------- Documentation review: the flagged note ---------- */

const val FLAGGED_NOTE_LABEL = "Flagged in documentation review"
const val FLAGGED_NOTE_OLDER = "The flagged note is older than the notes shown. Use Load older notes at the end of the Notes section."

/* ---------- Log hours ---------- */

const val LOG_HOURS_CHOOSE_TRACK = "Choose a training track first."
const val LOG_ANYWAY_LABEL = "Log it anyway (the authorization is being renewed or amended)"
/** The end of the refusal of work outside the authorization from a server before 3.0.34, which the app answers with "Log it anyway". */
const val AUTHORIZATION_CONFIRM_SUFFIX = "Log it on the website to confirm."
const val HOURS_RESTORED = "Your unsaved hours entry for this track was restored."
const val HOURS_DATE_NOT_RESTORED = "The date was not restored: check it before logging."
const val HOURS_CATEGORY_NOT_RESTORED = "The RSA category chosen before is no longer offered on this track: check it."
const val HOURS_GOAL_NOT_RESTORED = "The goal chosen in your unsaved entry is no longer open on this track. Choose a goal again if one applies."
const val HOURS_TRACK_UNAVAILABLE = "This training track can't take hours right now (it may not be Active). Choose a track."
const val HOURS_TRACKS_OFFLINE = "No connection. These are the training tracks saved on this phone, which may be out of date. Hours logged now are saved here and sent when you are back online."
const val HOURS_DISCARD_WHAT = "the hours entry you have not logged"

fun hoursDraftKey(trackId: Int): String = "hours-$trackId"

/**
 * The server's authorization problem when it can be answered with "Log it anyway" (the refusal
 * ends with [AUTHORIZATION_CONFIRM_SUFFIX]); null for every other refusal, and for a server from
 * 3.0.34, which refuses such work until the amendment is recorded on the track.
 */
fun authorizationIssue(message: String?): String? {
    val m = message?.trim().orEmpty()
    return if (m.endsWith(AUTHORIZATION_CONFIRM_SUFFIX)) m.dropLast(AUTHORIZATION_CONFIRM_SUFFIX.length).trim() else null
}

/** What the form says with the problem, naming the tick just under it ([what]: "these hours", "this expense"). */
fun logAnywayHelp(problem: String, what: String, button: String): String =
    "$problem To log $what anyway (the authorization is being renewed or amended), tick “Log it anyway” just below this message, then choose $button again."

/** authorization_ack goes only once the person ticked it, in answer to the server's problem. */
fun withAuthorizationAck(body: JSONObject, issue: String?, ack: Boolean): JSONObject = body.apply { if (issue != null && ack) put("authorization_ack", true) }

/** The tracks Log hours offers: a client's own when opened from their record (all of them when none of the list names that client). */
fun <T> shownTracks(tracks: List<T>, clientId: Int, clientOf: (T) -> Int): List<T> {
    if (clientId <= 0) return tracks
    val own = tracks.filter { clientOf(it) == clientId }
    return if (own.isEmpty() && tracks.none { clientOf(it) > 0 }) tracks else own
}

/** An hours draft's fields: the rest of the entry travels only with typed text (a draft with nothing typed is removed). */
fun hoursDraftFields(description: String, miles: String, note: String, hours: String, date: String, service: String, category: String, goal: String): Map<String, String> {
    val typed = mapOf("description" to description, "mileage" to miles, "session_note" to note)
    if (typed.values.none { it.isNotBlank() }) return typed
    return typed + mapOf("hours" to hours, "date" to date, "service_type" to service, "rsa_category" to category, "goal_id" to if (goal == "0") "" else goal)
}

/** Whether an hours draft holds an entry worth putting back. */
fun hoursDraftUsable(draft: Map<String, String>?): Boolean =
    draft != null && listOf("description", "mileage", "session_note").any { !draft[it].isNullOrEmpty() }

/** A restored work date: a real day from 2000 through today, or null (then the person is told to check it). */
fun restoredHoursDate(day: String?, todayIs: String = today()): String? =
    day?.takeIf { Regex("""\d{4}-\d{2}-\d{2}""").matches(it) && realDate(it) && it >= "2000-01-01" && it <= todayIs }

/* ---------- Case notes ---------- */

const val NOTE_RESTORED = "Your unsaved note for this client was restored."

/** Where a note's unsaved text is kept (the iPhone app's keys); "" for an edit of a saved note, which keeps none. */
fun noteDraftKey(clientId: Int, sessionId: Int, editNoteId: Int, addendumTo: Int): String = when {
    editNoteId > 0 -> ""
    sessionId <= 0 && addendumTo > 0 -> "note-$clientId-addendum-$addendumTo"
    sessionId > 0 -> "note-$clientId-session-$sessionId"
    else -> "note-$clientId"
}

/** Where a note written from [recordingId] is kept when the form's own draft ([base]) belongs to another unsaved recording. */
fun recordingDraftKey(base: String, recordingId: String): String = "$base-recording-$recordingId"
private fun recordingDraftsKey(base: String): String = "$base-recordings"

/**
 * The draft a note form opens with, so that a note typed from one recording is never filled in under
 * another of the same client, and is never lost either. [base]: the form's own key. [newRecording]:
 * the recording the form was opened for, if any.
 *  - Opened for a recording: the draft typed from it before, if there is one; else the form's own draft,
 *    unless that one names another unsaved recording ([RecordingRules.draftTakesRecording]): that stays
 *    as it is, and this recording's note is kept under a key of its own.
 *  - Opened for none: the form's own draft; with none, one kept under a recording's key.
 */
fun noteDraftKeyFor(keeper: DraftKeeper, base: String, newRecording: String?, otherUnsaved: (String) -> Boolean): String {
    if (base.isEmpty()) return base
    fun holds(key: String) = DraftStore.load(keeper, key) != null || DraftStore.loadRetry(keeper, key).isNotEmpty()
    val others = DraftStore.load(keeper, recordingDraftsKey(base))?.get("ids").orEmpty().split(',').filter { it.isNotEmpty() }
    if (newRecording.isNullOrEmpty()) {
        if (holds(base)) return base
        return others.map { recordingDraftKey(base, it) }.firstOrNull { DraftStore.load(keeper, it) != null } ?: base
    }
    val own = recordingDraftKey(base, newRecording)
    if (holds(own)) return own
    if (org.casemanagement.app.RecordingRules.draftTakesRecording(DraftStore.load(keeper, base)?.get("recording_id"), newRecording, otherUnsaved)) return base
    // Named, so it is found again after its recording is gone; those with nothing kept any more are dropped.
    val ids = (others.filter { holds(recordingDraftKey(base, it)) } + newRecording).distinct()
    DraftStore.save(keeper, recordingDraftsKey(base), mapOf("ids" to ids.joinToString(",")))
    return own
}

/**
 * A note draft's fields. The type and format travel only with text; a subject the form filled in
 * itself ([autoSubject]: a session's, an addendum's) is not something typed, so alone it keeps no draft.
 */
fun noteDraftFields(subject: String, autoSubject: String, body: String, sections: List<String>, type: String, format: String, recordingId: String?): Map<String, String> {
    val typed = body.isNotBlank() || sections.any { it.isNotBlank() } || (subject.isNotBlank() && subject != autoSubject)
    val f = mutableMapOf("subject" to if (typed) subject else "", "body" to body)
    for (i in 0 until 4) f["sec${i + 1}"] = sections.getOrNull(i).orEmpty()
    if (typed) { f["note_type"] = type; f["note_format"] = format }
    if (!recordingId.isNullOrEmpty()) f["recording_id"] = recordingId
    return f
}

/** Whether a kept note draft holds typed text (one that only names a recording restores no text). */
fun noteDraftTyped(draft: Map<String, String>): Boolean = listOf("subject", "body", "sec1", "sec2", "sec3", "sec4").any { !draft[it].isNullOrBlank() }

/*
 * 4.49.0: what the session also changes (SessionUpdates.kt: progress on goals, follow-up tasks, a recording's
 * suggested hours), as reviewed in the note form, is kept with the note's draft: in the same entry, so it has the
 * draft's own protection and 14 days, comes back with it, and goes with it (saved, discarded, signed out). Before,
 * a note restored after the app closed came back without them and nothing was said.
 */
const val DRAFT_GOALS = "goal_updates"
const val DRAFT_TASKS = "tasks"
const val DRAFT_HOURS = "session_hours"
const val DRAFT_HOURS_NOTE = "hours_note"
/** The track the note was on (the hours are for it), whether a recording's note was drafted, and the track its hours were asked for. */
const val DRAFT_TRACK = "updates_track"
const val DRAFT_DRAFTED_RECORDING = "drafted_recording"
const val DRAFT_HOURS_TRACK_ASKED = "hours_track_asked"

/**
 * [fields] (a note draft's, [noteDraftFields]) with the rows that go with the note. They travel only with typed
 * text, as the type and format do, and only when there is something of them to keep.
 */
fun noteDraftWithUpdates(fields: Map<String, String>, goals: List<JSONObject>, tasks: List<JSONObject>, hours: List<JSONObject>, hoursNote: String?,
                         track: Int, draftedRecording: Boolean, hoursTrackAsked: Int): Map<String, String> {
    if (!noteDraftTyped(fields)) return fields
    if (goals.isEmpty() && tasks.isEmpty() && hours.isEmpty() && hoursNote.isNullOrBlank() && !draftedRecording) return fields
    val f = fields.toMutableMap()
    if (goals.isNotEmpty()) f[DRAFT_GOALS] = org.casemanagement.app.SessionUpdateRules.toText(goals)
    if (tasks.isNotEmpty()) f[DRAFT_TASKS] = org.casemanagement.app.SessionUpdateRules.toText(tasks)
    if (hours.isNotEmpty()) f[DRAFT_HOURS] = org.casemanagement.app.SessionUpdateRules.toText(hours)
    if (!hoursNote.isNullOrBlank()) f[DRAFT_HOURS_NOTE] = hoursNote
    if (track > 0) f[DRAFT_TRACK] = track.toString()
    if (draftedRecording) { f[DRAFT_DRAFTED_RECORDING] = "1"; f[DRAFT_HOURS_TRACK_ASKED] = hoursTrackAsked.toString() }
    return f
}

/** 4.49.0: the client form's sentence for a missing state (also when only the time zone was changed: the server stores the zone with the state), the website's and the iPhone app's words. */
const val CLIENT_STATE_NEEDED = "State: choose the state the client lives in. It sets their time zone for reminders and texts."

/** Whether the track kept with a draft is put back: only one the client's tracks still offer ([offered]: their ids). */
fun noteDraftTrackUsable(track: Int, offered: List<Int>): Boolean = track > 0 && track in offered

/** The rows kept under [key] of a restored note draft ([kept]: empty when no text was restored). */
fun noteDraftRows(kept: Map<String, String>, key: String): List<JSONObject> = kept[key]?.let { org.casemanagement.app.SessionUpdateRules.fromText(it) } ?: emptyList()

/**
 * Whether the hours kept with a draft are put back: they belong to the recording the draft names, so only when the
 * form is not open for another one ([openFor]: the recording the form was opened for, if any).
 */
fun noteDraftHoursApply(kept: Map<String, String>, openFor: String?): Boolean =
    kept["recording_id"].orEmpty().let { it.isNotEmpty() && (openFor == null || openFor == it) }

/** Said after [NOTE_RESTORED] when rows came back with the note ("Also restored: goal progress, follow-up tasks and suggested hours.", the iPhone app's words); null when none did. */
fun noteUpdatesRestored(goals: Int, tasks: Int, hours: Boolean): String? {
    val parts = listOfNotNull(if (goals > 0) "goal progress" else null, if (tasks > 0) "follow-up tasks" else null, if (hours) "suggested hours" else null)
    if (parts.isEmpty()) return null
    return "Also restored: " + (if (parts.size == 1) parts[0] else parts.dropLast(1).joinToString(", ") + " and " + parts.last()) + "."
}

/* ---------- Tracks ---------- */

/** "Rate: $85.00 per hour", as the iPhone app's track header. */
fun rateLine(hourlyRate: Double): String = "Rate: $" + String.format(java.util.Locale.US, "%.2f", hourlyRate) + " per hour"

/** A goal cut short for a question ("Goal 2 of 5: Use a screen reader to…"). */
fun shortGoal(position: Int, total: Int, text: String): String = "Goal $position of $total: " + (if (text.length > 60) text.take(57).trimEnd() + "…" else text)

/** Asked before a one-step status change, which rewrites the goal's recorded percent (the iPhone app's words). */
fun goalStatusQuestion(short: String, from: String, to: String, pct: Int): String = when (to) {
    "Achieved" -> "Mark “$short” achieved? Its progress is recorded as 100%."
    "Not Started" -> "Mark “$short” Not Started? Its progress is reset from $pct% to 0%."
    else -> if (from == "Achieved") "Reopen “$short”? Record progress opens so you can enter how complete it is now."
        else "Mark “$short” In Progress? Its progress stays at $pct%."
}

/** Reopening an achieved goal opens Record progress (the percent must be entered); every other change is saved in one step. */
fun goalStatusOpensProgress(from: String, to: String): Boolean = from == "Achieved" && to == "In Progress"

fun goalStatusBody(id: Int, status: String): JSONObject = JSONObject().put("id", id).put("status", status)
fun goalStatusSaved(status: String): String = if (status == "Achieved") "Goal marked achieved." else "Goal updated."
val GOAL_STATUSES = listOf("Not Started", "In Progress", "Achieved")

const val NEW_RATE_HELP = "A new hourly or mileage rate also applies to work on this track not yet invoiced, and re-prices its Draft invoices; submitted and paid invoices keep what they billed."
const val BUNDLE_NOT_OFFERED = "This bundle is no longer offered; it stays on this track until you choose another."

/** A number as typed in digits: the text to send (thousands separators taken out), "" when empty, null when it is not one. 4.49.0: a comma is never the decimal point. */
fun numberText(raw: String, whole: Int, decimals: Int): String? {
    val t = plainNumber(raw) ?: return null
    if (t.isEmpty()) return ""
    return if (Regex("^[0-9]{1,$whole}(\\.[0-9]{1,$decimals})?$").matches(t)) t else null
}

/** Money as typed: a dollar sign, spaces and thousands separators ("4,500.00") are taken off before it is checked. */
fun moneyInput(raw: String): String {
    val t = raw.replace("$", "").replace(" ", "").trim()
    return if (Regex("^[0-9]{1,3}(,[0-9]{3})+(\\.[0-9]{1,2})?$").matches(t)) t.replace(",", "") else t
}

/** 4.49.0: [typed]: what was typed; a comma in it that is not a thousands separator gets the one sentence every number box uses. */
fun amountFormatMessage(field: String, maxWholeDigits: Int, typed: String = ""): String =
    commaProblem(typed, field) ?: "$field: enter the amount in digits, up to $maxWholeDigits before the decimal point and at most 2 after it (the cents), like 12.50. Use a period for the cents; no signs or currency symbols."

/**
 * The track form's numbers checked before they are sent (the iPhone app's limits): the text to
 * send for each, and each problem on its field. Hours to 99,999.99, the rate to 6 digits, the
 * dollar authorization to 8, the mileage rate to three decimals.
 */
fun trackNumbers(hours: String, rate: String, amount: String, mileage: String): Pair<Map<String, String>, Map<String, String>> {
    val ok = mutableMapOf<String, String>()
    val bad = mutableMapOf<String, String>()
    numberText(hours, 5, 2)?.let { ok["authorized_hours"] = it } ?: run { bad["authorized_hours"] = commaProblem(hours, "Authorized hours") ?: "Authorized hours: enter a number such as 40 or 12.5." }
    numberText(moneyInput(rate), 6, 2)?.let { ok["hourly_rate"] = it } ?: run { bad["hourly_rate"] = amountFormatMessage("Hourly billing rate", 6, moneyInput(rate)) }
    numberText(moneyInput(amount), 8, 2)?.let { ok["authorized_amount"] = it } ?: run { bad["authorized_amount"] = amountFormatMessage("Authorized dollar amount", 8, moneyInput(amount)) }
    numberText(mileage, 3, 3)?.let { ok["mileage_rate"] = it } ?: run { bad["mileage_rate"] = commaProblem(mileage, "Mileage rate") ?: "Mileage rate: enter dollars per mile with up to 3 decimals, such as 0.655, or 0." }
    return ok to bad
}

/** Correct an entry: the hours and miles as Log hours reads them, each problem on its field (the iPhone app's words). */
fun correctLogCheck(hours: String, miles: String): Triple<Double?, Double?, Map<String, String>> {
    val h = numberText(hours, 2, 2)?.takeIf { it.isNotEmpty() }?.toDoubleOrNull()?.takeIf { it in 0.0..24.0 }
    val mt = numberText(miles, 4, 1)
    val m = when { mt == null -> null; mt.isEmpty() -> 0.0; else -> mt.toDoubleOrNull()?.takeIf { it <= 1000 } }
    val bad = mutableMapOf<String, String>()
    if (h == null) bad["hours"] = commaProblem(hours, "Hours") ?: "Hours: enter 0 to 24 hours in digits, like 1.5 or 2.75. Use a period for the decimal point."
    if (m == null) bad["miles"] = commaProblem(miles, "Miles") ?: "Miles: enter the miles driven, from 0 to 1000, in digits with at most one decimal place, like 12.5. Use a period for the decimal point; no units."
    return Triple(h, m, bad)
}

fun trackDraftKey(trackId: Int, clientId: Int): String = if (trackId > 0) "track-edit-$trackId" else "track-new-$clientId"
const val TRACK_RESTORED = "Your unsaved changes to this track were restored."
val TRACK_FIELD_NAMES = mapOf(
    "title" to "Track title", "service_type" to "Service type", "rsa_category" to "RSA service category", "bundle_id" to "Service bundle",
    "status" to "Status", "report_cadence" to "Automatic progress reports", "auth_number" to "Authorization number",
    "funding_agency" to "Funding agency", "authorized_hours" to "Authorized hours", "hourly_rate" to "Hourly billing rate",
    "mileage_rate" to "Mileage rate", "start_date" to "Start date", "expiration_date" to "Expiration date",
    "billing_mode" to "Who pays", "authorized_amount" to "Authorized dollar amount",
)

/**
 * A track draft: only the fields changed here, each with what it was when it was changed ("was.<field>"),
 * so a draft is never put back over someone else's newer value unseen. Empty when nothing was changed.
 */
fun trackDraftFields(values: Map<String, String>, opened: Map<String, String>, reason: String, reasonOpened: String = ""): Map<String, String> {
    val changed = values.filter { (k, v) -> k in TRACK_FIELD_NAMES && v != (opened[k] ?: "") }.toMutableMap()
    if (reason != reasonOpened) changed["amendment_reason"] = reason
    if (changed.isEmpty()) return emptyMap()
    val out = changed.toMutableMap()
    changed.keys.forEach { k -> out["was.$k"] = if (k == "amendment_reason") reasonOpened else opened[k] ?: "" }
    out["format"] = "1"
    return out
}

/** What a kept track draft puts back over the form as it opens now, and the fields someone else changed since (named, to check). */
fun trackDraftRestore(draft: Map<String, String>, opened: Map<String, String>): Pair<Map<String, String>, List<String>> {
    val typed = draft.filter { (k, v) -> (k in TRACK_FIELD_NAMES || k == "amendment_reason") && v != (opened[k] ?: "") }
    val movedOn = typed.keys.filter { k -> draft["was.$k"]?.let { it != (opened[k] ?: "") } ?: false }.mapNotNull { TRACK_FIELD_NAMES[it] }.sorted()
    return typed to movedOn
}

fun trackRestoredMessage(movedOn: List<String>): String =
    if (movedOn.isEmpty()) TRACK_RESTORED
    else "$TRACK_RESTORED Someone else has changed ${wordsList(movedOn)} since you typed them; check those fields before saving."

fun wordsList(names: List<String>): String = when (names.size) {
    0 -> ""
    1 -> names[0]
    2 -> names[0] + " and " + names[1]
    else -> names.dropLast(1).joinToString(", ") + " and " + names.last()
}

/* ---------- Curriculum competencies ---------- */

fun masteredHeading(mastered: Int, total: Int): String = "$mastered of $total skills mastered"

/** A skill's pick list: its name, when it was last rated, and whether its level was changed here and not saved yet. */
fun skillLabel(skill: String, assessedAt: String?, changed: Boolean): String =
    skill + (assessedAt?.takeIf { it.isNotBlank() }?.let { ", last rated " + shortDate(it) } ?: "") + if (changed) ", changed" else ""

fun unsavedLevelsTitle(n: Int): String = "$n skill level${if (n == 1) " is" else "s are"} not saved yet."

/* ---------- Documents to sign, releases ---------- */

const val STOP_SIGNING = "Stop without signing"
const val STOP_SIGNING_ES = "Salir sin firmar"
const val KEEP_SIGNING = "Keep signing"
const val KEEP_SIGNING_ES = "Seguir firmando"

/** "Stop without signing?" in the signer's language: what happens to the document depends on whether it was prepared to sign later. */
fun stopSigningQuestion(es: Boolean, prepared: Boolean): String = when {
    prepared && es -> "¿Salir sin firmar? El documento queda listo para firmar más tarde."
    prepared -> "Stop without signing? The document stays ready to sign later."
    es -> "¿Salir sin firmar? El documento se retira y ya no se puede firmar."
    else -> "Stop without signing? The document is withdrawn and can't be signed."
}

fun releaseEmailQuestion(email: String): String = "Email the release to ${email.trim()} to sign?"

/** A document to sign's signer line: who, their email, then when it was sent and signed (the iPhone app's row). */
fun signerLine(name: String?, email: String?, sent: String?, signed: String?, signedName: String?): String {
    val parts = mutableListOf<String>()
    if (!name.isNullOrBlank()) parts.add("Signer: $name" + if (email.isNullOrBlank()) "" else ", $email")
    if (!sent.isNullOrBlank()) parts.add("Sent " + whenText(sent))
    if (!signed.isNullOrBlank()) parts.add("Signed " + whenText(signed) + if (signedName.isNullOrBlank()) "" else " as $signedName")
    return parts.joinToString(". ")
}

/** Where the signers' emails ride beside the client on Documents to sign (never sent anywhere). */
const val SIGNER_EMAILS_KEY = "_signer_emails"

/* ---------- Homework ---------- */

/** "Client reported done Oct 8, 2026" for an Assigned item the client marked done in the portal. */
fun clientReportText(status: String, reportedAt: String?): String? =
    if (status == "Assigned" && !reportedAt.isNullOrBlank()) "Client reported done " + shortDate(reportedAt) else null

/** What a homework row's press does, said in its label: staff who edit clients can still edit a completed item. */
fun homeworkRowAction(canEdit: Boolean, open: Boolean): String = when {
    canEdit && open -> "complete it or edit it"
    canEdit -> "edit it"
    else -> "mark it completed"
}

const val HOMEWORK_AI_HEADING = "Work on this with AI"
const val HOMEWORK_AI_HELP = "Draft, simplify, translate or revise. Review the result before applying it; drafting does not save or share the assignment."
const val AI_DRAFTING_WAIT = "Drafting… This can take up to a minute."
val HOMEWORK_AI_TARGETS = listOf("instructions" to "Instructions", "title" to "Title")

fun homeworkDraftTarget(key: String): String = HOMEWORK_AI_TARGETS.firstOrNull { it.first == key }?.second ?: key

/** at_ai_draft for homework, exactly as the iPhone app sends it: the form's text as it stands, and the track it is for. */
fun homeworkDraftBody(field: String, trackId: String, title: String, instructions: String, instruction: String, recordId: Int): org.json.JSONObject =
    org.json.JSONObject().put("kind", "homework").put("field", field)
        .put("values", org.json.JSONObject().put("track_id", trackId).put("title", title).put("instructions", instructions))
        .put("instruction", instruction).put("id", recordId)

/**
 * Whether the field's present text is kept for "Restore" as a draft goes in: on the first draft,
 * and again whenever it was changed by hand since the last draft, so Restore never throws away
 * the person's own corrections.
 */
fun homeworkDraftKeeps(previous: String?, applied: String?, current: String): Boolean = previous == null || current != applied

/** Which track each listed homework item belongs to (the homework list's track_id), for the AI draft on Edit homework. Numbers only, in memory. */
object HomeworkTracks {
    private val tracks = java.util.concurrent.ConcurrentHashMap<Int, Int>()
    fun note(reply: org.json.JSONObject) {
        val list = reply.optJSONArray("homework") ?: return
        for (i in 0 until list.length()) list.optJSONObject(i)?.let { h -> if (h.optInt("track_id") > 0) tracks[h.optInt("id")] = h.optInt("track_id") }
    }
    /** The track's number as text, or "" when it is not known (the server then asks for a track). */
    fun of(homeworkId: Int): String = tracks[homeworkId]?.toString() ?: ""
}

/* ---------- Client form: the staff list ---------- */

const val STAFF_RETRY_LABEL = "Try loading staff again"

fun staffListError(why: String?): String =
    "Could not load the staff list, so an instructor can't be chosen." + (why?.takeIf { it.isNotBlank() }?.let { " $it" } ?: "")

/** The instructor pick list: Unassigned, the staff, and the instructor already chosen when the list does not hold them (so they are never changed silently). */
fun assignedChoices(staff: List<Pair<Int, String>>, assigned: Int): List<Pair<String, String>> =
    listOf("0" to "Unassigned") + staff.map { it.first.toString() to it.second } +
        if (assigned > 0 && staff.none { it.first == assigned }) listOf(assigned.toString() to "The instructor now assigned") else emptyList()

/** A tech assessment's summary as its closed row shows it: whole when short, else its start with "…" (the row opens the rest). */
fun summaryPreview(summary: String?, limit: Int = 160): String? {
    val t = summary?.trim()?.replace(Regex("\\s+"), " ") ?: return null
    if (t.isEmpty()) return null
    return if (t.length <= limit) t else t.take(limit).trimEnd() + "…"
}

fun timelineLine(date: String, text: String): String = if (date.isBlank()) text else shortDate(date) + ": " + text
