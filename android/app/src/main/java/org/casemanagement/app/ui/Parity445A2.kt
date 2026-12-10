package org.casemanagement.app.ui

import org.casemanagement.app.TaskItem
import org.casemanagement.app.str
import org.json.JSONObject
import java.util.Locale

/*
 * 4.45.0: the daily workspace brought level with the iPhone app (tasks, alerts, referrals, messages,
 * schedule, waitlist, incidents, documentation review). The rules and wording live here, without
 * the screen, so they are tested as they are.
 */

/* ---------- Tasks ---------- */

/** The tasks in the iPhone app's groups, in its order; a group with nothing in it is left out. Done only when all tasks are shown. */
fun taskGroups(tasks: List<TaskItem>, showAll: Boolean): List<Pair<String, List<TaskItem>>> {
    val open = tasks.filter { it.open }
    val out = mutableListOf(
        "Overdue" to open.filter { (it.daysLeft ?: 1) < 0 },
        "Today" to open.filter { it.daysLeft == 0 },
        "Upcoming" to open.filter { (it.daysLeft ?: -1) > 0 },
        "No due date" to open.filter { it.daysLeft == null },
    )
    if (showAll) out.add("Done" to tasks.filter { !it.open })
    return out.filter { it.second.isNotEmpty() }
}

fun groupHeading(name: String, count: Int): String = "$name ($count)"

/** The draft key of the task form, as the iPhone app's: "task-new", "task-12". */
fun taskDraftKey(id: Int?): String = if (id == null || id <= 0) "task-new" else "task-$id"

const val TASK_RESTORED = "Your unsaved task was restored."

/**
 * What a kept draft puts back in the task form (title, details, due), or null when it holds no
 * title or details, or is the same as the task as [loaded].
 */
fun taskDraftToRestore(draft: Map<String, String>, loaded: Triple<String, String, String>): Triple<String, String, String>? {
    if (((draft["title"] ?: "") + (draft["details"] ?: "")).isBlank()) return null
    val kept = Triple(draft["title"] ?: loaded.first, draft["details"] ?: loaded.second, draft["due"] ?: loaded.third)
    return if (kept == loaded) null else kept
}

/* ---------- Referrals ---------- */

/** A self-referral's fee, as the iPhone app says it: "$25.00 per hour", "Free", or nothing when none is set. */
fun feeText(quoted: String?): String {
    val fee = quoted?.trim()?.toDoubleOrNull() ?: return ""
    return if (fee > 0) String.format(Locale.US, "$%.2f per hour", fee) else "Free"
}

/** The list row's line for who referred: "Self-referral, Free" for a self-referral; null otherwise (the agency line stays). */
fun selfReferralLine(x: JSONObject): String? =
    if (x.str("referral_source") == "self") listOf("Self-referral", feeText(x.str("quoted_fee"))).filter { it.isNotEmpty() }.joinToString(", ") else null

private fun row(label: String, value: String?): String = "$label: " + (value?.takeIf { it.isNotBlank() } ?: "none recorded")

/**
 * One referral in the iPhone app's sections, each row "Label: value". [duplicates]: the server's
 * possible duplicates, null when it did not check.
 */
fun referralSections(ref: JSONObject, duplicates: List<String>?): List<Pair<String, List<String>>> {
    val out = mutableListOf<Pair<String, List<String>>>()
    val status = ref.optString("status")
    // Not after converting: the new client would match the referral it came from.
    if (status != "Converted" && duplicates != null) {
        if (duplicates.isNotEmpty()) out.add("Possible duplicate: check before converting" to duplicates)
        else out.add("Duplicate check" to listOf("No existing client or other referral matches this name, phone or email."))
    }
    out.add("Referral" to listOfNotNull(
        "Status: $status",
        "Received: " + whenText(ref.str("created_at")),
        ref.str("reference")?.let { "Reference: $it" },
        ref.str("reason")?.let { "Reason: $it" },
        ref.str("note_type")?.let { "Type: $it" },
        ref.str("assigned_name")?.let { "Assigned to $it" } ?: "Unassigned",
    ))
    val source = ref.str("referral_source") ?: "counselor"
    val name = ref.str("counselor_name"); val agency = ref.str("counselor_agency")
    val email = ref.str("counselor_email"); val phone = ref.str("counselor_phone")
    when (source) {
        "self" -> out.add("Self-referral" to listOf("Source: Referred themselves", row("Income", ref.str("income_bracket")),
            row("Fee determination", feeText(ref.str("quoted_fee")))))
        "counselor" -> out.add("Counselor" to listOf(row("Name", name), row("Agency", agency), row("Email", email), row("Phone", phone)))
        else -> {
            // School, family, medical, agency or other: who referred, and who to contact first.
            val rows = mutableListOf(row("Referred by", listOfNotNull(name, agency).joinToString(", ")))
            email?.let { rows.add("Email: $it") }
            phone?.let { rows.add("Phone: $it") }
            if (source == "school") {
                rows.add(row("School", ref.str("school")?.let { s -> s + (ref.str("grade_level")?.let { ", grade $it" } ?: "") }))
                rows.add(row("Parent or guardian", ref.str("guardian_name")?.let { g -> g + (ref.str("guardian_phone")?.let { ", $it" } ?: "") }))
                ref.str("preets_services")?.let { rows.add("Pre-ETS services: $it") }
            }
            if (source == "family") {
                rows.add(row("Relationship", ref.str("relationship")))
                rows.add("Contact first: " + if (ref.str("contact_first") == "referrer") "The referrer" else "The client")
            }
            rows.add("Consent: " + when {
                truthy(ref, "consent_confirmed") -> "Client or guardian aware and agreed to contact"
                source == "school" -> "Via guardian contact"
                else -> "Not confirmed"
            })
            out.add(source.replaceFirstChar { it.uppercase() } + " referral" to rows)
        }
    }
    out.add("Prospective client" to listOfNotNull(
        "Name: " + ref.optString("client_name"),
        ref.str("client_dob")?.let { "Date of birth: " + dayText(it) },
        ref.str("client_phone")?.let { "Phone: $it" },
        ref.str("client_email")?.let { "Email: $it" },
        ref.str("client_address")?.let { "Address: $it" },
    ))
    return out
}

/** A flag the server sends as true, 1 or "1". */
fun truthy(o: JSONObject, key: String): Boolean = !o.isNull(key) && (o.optBoolean(key) || o.optInt(key) == 1 || o.optString(key) == "1")

/** What is said after a referral became a client: what was held back from the new record, as the iPhone app says it. */
fun convertedMessage(res: JSONObject): String {
    var m = "Client record made."
    if (res.optBoolean("counselor_email_held")) m += " The counselor's email is kept unconfirmed: no progress reports or portal link go to it until it is confirmed on the client's edit page on the website."
    if (res.optBoolean("client_email_held")) m += " The referral's client email was not one valid address, so it was left off the client record."
    if (res.optBoolean("client_email_unconfirmed")) m += " The client's email is kept unconfirmed: no reminders, surveys or portal link go to it until it is confirmed on the client's record."
    return m
}

/* ---------- Messages ---------- */

/** The draft key of a reply, per client and conversation, as the iPhone app's: "message-12-client". */
fun messageDraftKey(clientId: Int, channel: String): String = "message-$clientId-$channel"

fun messageRestoredText(channel: String, clientName: String): String =
    "Your unsent message to " + (if (channel == "counselor") "the counselor" else clientName) + " was restored in the message box."

const val ATTACH_TYPE_REFUSED = "That type of file can't be sent. Choose a PDF, Word, Excel, PowerPoint, text, RTF or CSV file, or a PNG, JPEG or HEIC image."

/** A file a message can carry: the website's types, and a HEIC photo where the phone can turn it into a JPEG (Android 9 and later). */
fun messageFileAllowed(ext: String, sdk: Int): Boolean = uploadAllowed(ext) || (isHeic(ext) && sdk >= 28)

/** Said once a new file is attached to a reply, as the iPhone app says it. */
fun attachedText(name: String, channel: String, clientName: String): String =
    "$name attached. It is saved to the client's documents and shared with " + (if (channel == "counselor") "the counselor" else clientName) + " when you send."

/* ---------- Alerts ---------- */

fun markOneReadLabel(message: String): String = "Mark as read: " + message.take(60)
const val ALERT_MARKED_READ = "Marked as read."

/* ---------- Schedule ---------- */

const val SCHEDULE_MINE_KEY = "scheduleMineOnly"

/** "My sessions only": the sessions of [userId], and those with no instructor set (as the iPhone app). */
fun mySessions(sessions: List<org.casemanagement.app.SessionItem>, mineOnly: Boolean, userId: Int): List<org.casemanagement.app.SessionItem> =
    if (!mineOnly) sessions else sessions.filter { it.raw.isNull("user_id") || it.raw.optInt("user_id") == userId }

/** The place and the maps link for a session held somewhere; null for a remote one or one with no place. */
fun directionsTo(location: String?, remote: Boolean): Pair<String, String>? {
    val place = location?.trim().orEmpty()
    if (remote || place.isEmpty()) return null
    return place to ("geo:0,0?q=" + java.net.URLEncoder.encode(place, "UTF-8").replace("+", "%20"))
}

/* ---------- Waitlist ---------- */

/** The statuses to group the waitlist by: the server's in its order, then any an entry has that it did not list; only those in use. */
fun waitlistGroups(statuses: List<String>, used: List<String>): List<String> =
    (statuses + used.filter { it !in statuses }).distinct().filter { it in used }

fun waitlistDraftKey(referralId: Int): String = "waitlist-$referralId"

const val WAITLIST_RESTORED = "Your unsaved changes to this waitlist entry were restored."

/** What a kept draft puts back in the waitlist form (status, follow-up date, notes), or null when it changes nothing. */
fun waitlistDraftToRestore(draft: Map<String, String>, loaded: Triple<String, String, String>): Triple<String, String, String>? {
    if (draft.isEmpty()) return null
    val kept = Triple(draft["status"]?.takeIf { it.isNotEmpty() } ?: loaded.first, draft["followup_date"] ?: loaded.second, draft["notes"] ?: loaded.third)
    return if (kept == loaded) null else kept
}

/* ---------- Incidents ---------- */

private fun listOr(r: JSONObject?, key: String, builtIn: List<String>): List<String> =
    r?.optJSONArray(key)?.let { a -> List(a.length()) { a.optString(it) } }?.filter { it.isNotBlank() }?.takeIf { it.isNotEmpty() } ?: builtIn

/** The incident statuses the server sends; the built-in ones from a server that sends none. */
fun incidentStatuses(r: JSONObject?): List<String> = listOr(r, "statuses", listOf("Open", "Under review", "Closed"))

fun incidentSeverities(r: JSONObject?): List<String> = listOr(r, "severities", listOf("Low", "Medium", "High", "Critical"))

fun closeIncidentTitle(type: String, day: String): String = "Close the incident “$type” of $day?"
const val CLOSE_INCIDENT_TEXT = "It moves to the closed incidents, shown with Show closed incidents."
