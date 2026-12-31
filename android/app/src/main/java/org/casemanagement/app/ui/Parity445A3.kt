package org.casemanagement.app.ui

import org.casemanagement.app.str
import org.json.JSONObject

/*
 * 4.45.0: AT services, equipment and procurement brought level with the iPhone app. The rules and
 * wording here are the iPhone app's (ATServicesView, EquipmentView, ProcurementView,
 * AccommodationsView, FollowupsView), kept as plain functions so they can be tested.
 */

/* ---------- AT services ---------- */

/** What one record of an AT service is called ("trial option"), as the iPhone app's atRecordNoun. */
fun atRecordNoun(kind: String): String = mapOf(
    "trial" to "device trial comparison", "trial_option" to "trial option", "funding" to "authorization record",
    "setup" to "device setup record", "outcome" to "post-delivery outcome", "repair" to "repair record",
    "staff_profile" to "instructor profile", "resource" to "learning resource", "learning" to "learning assignment",
    "cost" to "cost record", "rate" to "staff labor rate", "license" to "software license",
    "license_seat" to "license assignment", "reuse" to "device reuse record",
)[kind] ?: "record"

/** "Repair record saved." */
fun atSavedWords(kind: String): String = atRecordNoun(kind).replaceFirstChar { it.uppercase() } + " saved."

const val AT_TRIAL_OPTION_HOW = "To add a trial option, open its device trial comparison and choose Add a device tried under Devices tried."
const val AT_FIXED_NOTE = "Cannot be changed after the record is created."
const val AT_NOT_IN_LIST = "Current selection (not in your list)"
const val AT_DRAFT_INCOMPLETE = "The AI stopped before finishing. Check the end, or ask for a shorter draft."
const val AT_DRAFT_READY = "AI draft ready. Review it before using it."
const val AT_DRAFT_READY_INCOMPLETE = "AI draft ready, but it is incomplete: the AI stopped before finishing. Check the end, or ask for a shorter draft."
const val AT_PUBLISH_FIRST = "Publish this resource before assigning it to a client."
const val AT_NO_CLIENT_TO_ISSUE = "No client can receive this equipment right now."

/** Said when no equipment can be lent from this record. */
fun atNoEquipmentWords(kind: String): String = if (kind == "repair") "No loaner is available right now." else "No equipment is available to issue right now."

/** A list's search: every word typed is looked for in the title and the status. */
fun atMatches(title: String, status: String, query: String): Boolean =
    query.isBlank() || "$title $status".contains(query.trim(), ignoreCase = true)

/** Said once typing pauses: how many records match. */
fun atMatchCountWords(n: Int): String = if (n == 0) "No records match." else "$n record${if (n == 1) "" else "s"} match."

/** A strict YYYY-MM-DD day that exists, or null. */
fun strictDay(value: String): java.time.LocalDate? =
    if (!Regex("^\\d{4}-\\d{2}-\\d{2}$").matches(value)) null else try { java.time.LocalDate.parse(value) } catch (e: Exception) { null }

/** A value as shown: a date written out ("Thursday, October 15, 2026"), anything else as it is. */
fun atShown(value: String): String = if (strictDay(value) != null) dayText(value) else value

/**
 * A list row's second line: the status, then the kind's own date ("Renewal date: …") when it has
 * one, named with that kind's field label; otherwise when it was last updated.
 */
fun atRowLine(status: String, dueDate: String?, dateLabel: String?, updatedAt: String?): String {
    val due = dueDate?.takeIf { it.isNotBlank() }
    return when {
        due != null -> "$status, ${dateLabel?.takeIf { it.isNotBlank() } ?: "Due / effective date"}: ${atShown(due)}"
        !updatedAt.isNullOrBlank() -> "$status, updated ${whenText(updatedAt)}"
        else -> status
    }
}

/** A record can be added to this list: never a trial option (added from its comparison), a resource only by who manages them. */
fun atCanAdd(kind: String, can: (String) -> Boolean): Boolean =
    kind != "trial_option" && (kind != "resource" || can("templates") || can("billing"))

/** A record can be edited, as the iPhone app's canEdit. */
fun atCanEdit(kind: String, status: String, staffId: String?, userId: Int, can: (String) -> Boolean): Boolean {
    if (kind == "resource" && !(can("templates") || can("billing"))) return false
    if (kind == "staff_profile" && !(can("admin") || can("billing")) && staffId != userId.toString()) return false
    return kind != "reuse" || status != "Redeployed"
}

/** Equipment can be lent from this record: no loan is out, and a repair is still open or a reuse item is Ready. */
fun atCanIssue(kind: String, status: String, loanOpen: Boolean): Boolean =
    !loanOpen && ((kind == "repair" && status !in listOf("Resolved", "Cancelled")) || (kind == "reuse" && status == "Ready"))

/** Only a published resource can be assigned (the server lists published resources only). */
fun atCanAssign(kind: String, status: String): Boolean = !(kind == "resource" && status != "Published")

/** A related record's row title: the comparison's recommended option says so in its own name. */
fun atChildTitle(title: String, childId: Int, parentKind: String, preferredOption: String?): String =
    title + if (parentKind == "trial" && preferredOption == childId.toString()) " (recommended)" else ""

/** What a new related record starts with: its parent and the parent's client. */
fun atChildDefaults(parentId: Int, parentClient: String?): Map<String, String> =
    mapOf("parent_id" to parentId.toString(), "client_id" to parentClient.orEmpty())

/** The at_list query for a new related record: only that client's records in its pick lists. */
fun atChildQuery(kind: String, parentClient: String?): Map<String, String> =
    mapOf("kind" to kind) + (parentClient?.takeIf { it.isNotEmpty() && it != "0" }?.let { mapOf("client_id" to it) } ?: emptyMap())

/** The words read with a field of this type ("" when none). */
fun atEntryHint(type: String): String? = when (type) {
    "money" -> "Digits and a period, like 12.50"
    "integer" -> "A whole number"
    "url" -> "https://…"
    else -> null
}

/** A money amount AT services takes (one more whole digit than the rest of the site), as "12.50". Null when it is not one. 4.49.0: a comma only groups thousands. */
fun atMoney(raw: String): String? {
    val t = plainNumber(raw) ?: return null
    if (!Regex("^\\d{1,8}(\\.\\d{1,2})?$").matches(t)) return null
    return java.math.BigDecimal(t).setScale(2).toPlainString()
}

/**
 * The server's own field rules, checked before sending so a slip is said at once: the first
 * problem as the field's key and the message, or null. [fields]: key, label, type, required.
 */
fun atValidation(fields: List<JSONObject>, values: Map<String, String>, todayIs: String = today()): Pair<String, String>? {
    for (f in fields) {
        val key = f.optString("key"); val label = f.optString("label")
        val v = values[key].orEmpty().trim()
        if (v.isEmpty()) {
            if (f.optBoolean("required")) return key to "$label is required."
            continue
        }
        when (f.optString("type")) {
            "date" -> if (strictDay(v) == null) return key to "$label: enter a date such as ${showDate(todayIs)}."
            "money" -> if (atMoney(v) == null) return key to (commaProblem(v, label) ?: "$label: enter an amount in digits, like 12.50 (at most 8 digits before the period and 2 after).")
            "integer" -> if (!v.all { it in '0'..'9' } || (v.toIntOrNull() ?: 0) !in 1..100_000) return key to "$label: enter a whole number from 1 to 100000."
            "score" -> if (v !in listOf("1", "2", "3", "4", "5")) return key to "$label: choose 1 through 5."
        }
    }
    return null
}

private val TRIAL_OPTION_LINES = listOf(
    "device" to "Device / software and version", "tested_on" to "Trial date",
    "task_results" to "Results against each comparison goal",
    "independence" to "Independence (1 = needs full support, 5 = fully independent)",
    "ease" to "Ease of use (1 = very difficult, 5 = very easy)", "preference" to "Client preference",
    "cost" to "Estimated total cost", "barriers" to "Barriers and support required",
)

/**
 * The comparison report built on the phone, shared only when the server's own (at_report) could
 * not be had: the same lines as the website's report.
 */
fun atComparisonText(record: JSONObject, children: List<JSONObject>): String {
    val values = record.optJSONObject("values") ?: JSONObject()
    val lines = mutableListOf(record.optString("title"), "Status: " + record.optString("status"),
        "Goals: " + (values.str("goals") ?: ""), "Context: " + (values.str("context") ?: ""))
    var preferred: String? = null
    for (c in children) {
        val isPreferred = values.optString("preferred_option") == c.optInt("id").toString()
        if (isPreferred) preferred = c.optString("title")
        lines.add("\n" + c.optString("title") + " — " + c.optString("status") + if (isPreferred) " (recommended)" else "")
        val cv = c.optJSONObject("values") ?: JSONObject()
        for ((key, label) in TRIAL_OPTION_LINES) {
            val v = (cv.str(key) ?: "").trim()
            val shown = when {
                v.isEmpty() -> "Not recorded"
                key == "tested_on" && strictDay(v) != null -> dayText(v)
                key == "cost" && v.toDoubleOrNull() != null -> money(v.toDouble())
                else -> v
            }
            lines.add("$label: $shown")
        }
    }
    lines.add("\nRecommendation rationale:")
    preferred?.let { lines.add("Recommended option: $it") }
    val rationale = (values.str("rationale") ?: "").trim()
    lines.add(rationale.ifEmpty { "No recommendation finalized." })
    lines.add("\nScores are recorded staff observations, not a validated clinical assessment.")
    return lines.joinToString("\n")
}

/** AT services is offered with any of these permissions (it lists only the modules the account may use). */
val AT_SERVICES_PERMISSIONS = listOf("clients", "equipment", "schedule", "admin", "billing")

/* ---------- Equipment ---------- */

const val LOAN_HELD_TEXT = "This item is held by a reservation. Lending it to that client fulfils the hold; lending it to anyone else moves the hold to the waitlist and notifies the staff member who made it."

/** The equipment search: name, category, serial, borrower, status or condition. */
fun equipmentMatches(query: String, vararg texts: String?): Boolean =
    query.isBlank() || texts.any { it != null && it.contains(query.trim(), ignoreCase = true) }

/** "Needed until" before "Needed from" is refused, as on the website. Both YYYY-MM-DD or empty. */
fun neededUntilRule(from: String, until: String): String? =
    if (from.isNotBlank() && until.isNotBlank() && until.trim() < from.trim())
        "Needed until: choose the day the need ends, on or after Needed from (${showDate(from.trim())})." else null

/* ---------- Device follow-ups ---------- */

const val FOLLOWUP_RESTORED = "Your unsaved follow-up for this device was restored."
fun followupDraftKey(id: Int): String = "followup-$id"

/** What is kept of a follow-up being recorded: the choices travel only with text (a draft with nothing typed is removed). */
fun followupDraftFields(inUse: String, satisfaction: String, barriers: String, notes: String): Map<String, String> {
    val typed = barriers.isNotBlank() || notes.isNotBlank()
    return mapOf("barriers" to barriers, "notes" to notes) +
        if (typed) mapOf("in_use" to inUse.ifEmpty { "unanswered" }, "satisfaction" to (satisfaction.ifEmpty { "0" })) else emptyMap()
}

/** The answers put back from a kept follow-up: in_use, satisfaction, barriers, notes; null when no text was kept. */
fun followupFromDraft(draft: Map<String, String>): List<String>? {
    val barriers = draft["barriers"].orEmpty(); val notes = draft["notes"].orEmpty()
    if ((barriers + notes).isBlank()) return null
    val inUse = draft["in_use"].orEmpty().takeIf { it in listOf("yes", "no", "unknown") }.orEmpty()
    val satisfaction = draft["satisfaction"]?.toIntOrNull()?.takeIf { it in 1..5 }?.toString().orEmpty()
    return listOf(inUse, satisfaction, barriers, notes)
}

/* ---------- Procurement and worksite ---------- */

/** A quote's row, as one stop: vendor, its notes, the amount, whether it is the chosen one; then its reference. */
fun quoteLines(vendor: String, notes: String?, amount: String, picked: Boolean, ref: String?): List<String> =
    listOf(listOfNotNull(vendor, notes?.takeIf { it.isNotBlank() }, amount, if (picked) "chosen" else null).joinToString(", "), ref.orEmpty())

const val WORKSITE_UNSAVED_TITLE = "Your changes to this assessment are not saved yet."
const val WORKSITE_SAVE_AND_BACK = "Save, then go back"
const val WORKSITE_DISCARD = "Discard changes"
const val WORKSITE_KEEP_EDITING = "Keep editing"
const val WORKSITE_SAVED = "Assessment saved."
