package org.casemanagement.app

import org.json.JSONArray
import org.json.JSONObject

/*
 * 4.45.0: the offline queue's rules that need no phone, as the iPhone app has them (API.swift):
 * an entry not sent within 30 days is removed and said once, and each entry can be read in full
 * on the Offline entries screen (and copied, to enter it on the website).
 */
object QueueRules {
    /** An offline entry not sent within this long is removed: client text is not kept on the phone indefinitely. */
    const val MAX_AGE_MS = 30L * 24 * 60 * 60 * 1000
    const val MAX_AGE_DAYS = 30

    /**
     * 4.49.0: what the server said about an offline entry it saved when it was sent later ("saved, but the hours
     * were not logged", "not linked to the session"): its warning and hours_error as one text, or null.
     */
    fun replyWarning(reply: JSONObject): String? =
        listOfNotNull(reply.str("warning")?.trim(), reply.str("hours_error")?.trim()).filter { it.isNotEmpty() }.distinct().joinToString(" ").ifEmpty { null }

    /** What [expire] found: the queue to keep, whether it changed, this account's removed labels, and how many went for each other account. */
    class Expiry(val kept: List<JSONObject>, val changed: Boolean, val ownLabels: List<String>, val others: Map<Int, Int>)

    /**
     * Removes entries older than [MAX_AGE_MS] (every account's). An entry from a build that did not
     * record when it was kept is dated [now], so it gets the full time from here.
     */
    fun expire(queue: List<JSONObject>, owner: Int, now: Long): Expiry {
        var changed = false
        for (item in queue) if (item.optLong("savedAt") <= 0L) { item.put("savedAt", now); changed = true }
        val (expired, kept) = queue.partition { now - it.optLong("savedAt") > MAX_AGE_MS }
        if (expired.isNotEmpty()) changed = true
        val others = expired.filter { it.optInt("owner") > 0 && it.optInt("owner") != owner }.groupingBy { it.optInt("owner") }.eachCount()
        return Expiry(kept, changed, expired.filter { it.optInt("owner") == owner && owner > 0 }.map { it.optString("label") }, others)
    }

    /**
     * What is said, once, about entries removed for being too old: [ownLabels] just now, and
     * [earlier] that went while another account was signed in (a count only). Null when none went.
     */
    fun expiredNotice(ownLabels: List<String>, earlier: Int): String? {
        val total = ownLabels.size + earlier
        if (total <= 0) return null
        val named = if (ownLabels.size == 1 && earlier == 0) "“${ownLabels[0]}” was" else "$total offline entries were"
        return "$named not sent within $MAX_AGE_DAYS days, so ${if (total == 1) "it was" else "they were"} removed from this phone. " +
            "Enter ${if (total == 1) "it" else "them"} again if still needed."
    }

    /** What kind of entry it is, in words. */
    fun kind(action: String): String = when (action) {
        "add_note" -> "Case note"
        "log_hours" -> "Hours"
        "save_followup" -> "Device follow-up"
        "check_in_session" -> "Session check-in"
        "complete_session" -> "Session completed"
        "update_goal" -> "Goal progress"
        "add_expense" -> "Expense"
        "complete_homework" -> "Homework"
        "complete_task" -> "Task"
        else -> "Entry"
    }

    val NOTE_FORMAT_LABELS = mapOf(
        "BIRP" to listOf("Behavior", "Intervention", "Response", "Plan"),
        "PAIP" to listOf("Purpose", "Assessment", "Intervention", "Plan"),
        "SOAP" to listOf("Subjective", "Objective", "Assessment", "Plan"),
    )

    /** The names of the fields staff typed, for the entries the app can keep. */
    private val FIELD_NAMES = linkedMapOf(
        "note_type" to "Type", "subject" to "Subject", "date" to "Date", "hours" to "Hours", "service_type" to "Service",
        "rsa_category" to "RSA category", "mileage" to "Mileage", "description" to "Description", "session_note" to "Session note",
        "signed_name" to "Signed by", "amount" to "Amount", "expense_date" to "Date", "category" to "Category", "vendor" to "Vendor",
        "progress_pct" to "Progress, percent", "status" to "Status", "note" to "Note", "notes" to "Notes", "barriers" to "Barriers",
        "satisfaction" to "Satisfaction", "outcome" to "Outcome", "reason" to "Reason", "to" to "Status",
    )

    /** A value as text, or null when there is nothing to say (empty, an object, a list). */
    private fun value(b: JSONObject, key: String): String? {
        if (!b.has(key) || b.isNull(key)) return null
        val v = b.opt(key)
        val text = when (v) {
            is String -> v
            is Boolean -> if (v) "Yes" else "No"
            is Number -> v.toString().removeSuffix(".0")
            else -> return null
        }
        return text.trim().ifEmpty { null }
    }

    /**
     * What an entry says, in full, as plain text: read on the Offline entries screen, or copied to
     * enter it on the website. A drawn signature is never text: only whether there is one is said.
     */
    fun readable(action: String, body: String, label: String): String {
        val b = try { JSONObject(body) } catch (e: Exception) { return label }
        val lines = mutableListOf<String>()
        val used = mutableSetOf("idem_key")
        fun line(key: String, name: String, skip: (String) -> Boolean = { false }) {
            used.add(key)
            value(b, key)?.takeUnless(skip)?.let { lines.add("$name: $it") }
        }
        when (action) {
            "add_note" -> {
                line("note_type", "Type"); line("subject", "Subject")
                used.add("note_format")
                NOTE_FORMAT_LABELS[b.optString("note_format")]?.forEachIndexed { i, name -> line("sec${i + 1}", name) }
                used.add("body"); value(b, "body")?.let { lines.add(it) }
                used.add("homework")
                (b.optJSONArray("homework") ?: JSONArray()).objects().forEach { h -> h.optString("title").trim().takeIf { it.isNotEmpty() }?.let { lines.add("Homework: $it") } }
                // 4.46.0: the goal progress, tasks and hours that go with the note.
                used.addAll(listOf("goal_updates", "tasks", "session_hours"))
                lines.addAll(SessionUpdateRules.readableLines(b))
            }
            "log_hours" -> {
                line("date", "Date"); line("hours", "Hours"); line("service_type", "Service"); line("rsa_category", "RSA category")
                line("mileage", "Mileage") { it == "0" }
                line("description", "Description"); line("session_note", "Session note")
            }
            "save_followup" -> {
                used.add("in_use")
                value(b, "in_use")?.let { lines.add("Still in use: " + when (it.lowercase()) { "yes" -> "Yes"; "no" -> "No"; else -> "Unknown" }) }
                used.add("satisfaction"); value(b, "satisfaction")?.let { lines.add("Satisfaction: $it of 5") }
                line("barriers", "Barriers"); line("notes", "Notes")
            }
        }
        // Everything else staff typed, by its name; record numbers are left out (the entry's name says who it is for).
        for ((key, name) in FIELD_NAMES) if (key !in used) line(key, name) { key == "mileage" && it == "0" }
        val rest = b.keys().asSequence().toList().sorted().filter { it !in used && !it.endsWith("_b64") && it != "id" && !it.endsWith("_id") && !it.startsWith("_") }
        for (key in rest) value(b, key)?.let { lines.add(key.replace('_', ' ').replaceFirstChar { c -> c.uppercase() } + ": " + it) }
        if (b.keys().asSequence().any { it.endsWith("_b64") && !b.isNull(it) && b.optString(it).isNotEmpty() }) lines.add("With a drawn signature")
        return if (lines.isEmpty()) label else lines.joinToString("\n")
    }
}
