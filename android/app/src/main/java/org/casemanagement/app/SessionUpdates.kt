package org.casemanagement.app

import org.json.JSONArray
import org.json.JSONObject

/**
 * What a session also changes, drafted with its note (4.46.0; the server's inc/session_updates.php,
 * the iPhone app's SessionUpdates.swift). "Generate structured note" asks for updates, and the same
 * reply drafts progress on the client's open goals, follow-up tasks for the staff member and, for a
 * recording with a track, the session's hours. Every draft is reviewed in the note form (changed,
 * or unticked) and is sent with the note (add_note's goal_updates, tasks and session_hours), also from the
 * offline queue.
 *
 * The form keeps each row as a JSON object so it lives through rotation and process death as the
 * homework rows do: a goal is {goal_id, goal, track, current_status, current_pct, status, pct (the
 * typed text), note, include}; a task is {title, due, include}; the hours are {hours (the typed
 * text), description, date, include}.
 */
object SessionUpdateRules {
    val STATUSES = listOf("Not Started", "In Progress", "Achieved")

    /** A typed percent: a whole number from 0 to 100, or null. */
    fun percent(text: String): Int? {
        val t = text.trim()
        if (t.isEmpty() || t.length > 3 || !t.all { it in '0'..'9' }) return null
        return t.toInt().takeIf { it in 0..100 }
    }

    /** Typed hours: more than 0 and at most 24, to two decimals, or null. 4.49.0: a comma is never the decimal mark ([TypedNumber]). */
    fun hours(text: String): Double? {
        val t = TypedNumber.plain(text) ?: return null
        if (t.isEmpty() || !t.all { it in '0'..'9' || it == '.' }) return null
        val h = t.toDoubleOrNull() ?: return null
        val rounded = Math.round(h * 100) / 100.0
        return rounded.takeIf { it >= 0.01 && it <= 24.0 }
    }

    /** Hours as the box shows them: "1.25", "1", "0.5". */
    fun hoursText(hours: Double): String =
        String.format(java.util.Locale.US, "%.2f", hours).trimEnd('0').trimEnd('.')

    /** The goal rows of an ai_generate_note reply, each ticked, its percent as text. */
    fun goalRows(reply: JSONObject): List<JSONObject> = reply.optJSONArray("goal_updates").objects().filter { it.optInt("goal_id") > 0 }.map { g ->
        JSONObject().put("goal_id", g.optInt("goal_id")).put("goal", g.optString("goal")).put("track", g.optString("track"))
            .put("current_status", g.optString("current_status")).put("current_pct", g.optInt("current_pct"))
            .put("status", g.optString("status").takeIf { it in STATUSES } ?: g.optString("current_status").takeIf { it in STATUSES } ?: "In Progress")
            .put("pct", g.optInt("progress_pct").toString()).put("note", g.optString("note")).put("include", true)
    }

    /** The task rows of the reply, each ticked. */
    fun taskRows(reply: JSONObject): List<JSONObject> = reply.optJSONArray("tasks").objects().filter { it.optString("title").isNotBlank() }.map { t ->
        JSONObject().put("title", t.optString("title")).put("due", t.optString("due")).put("include", true)
    }

    /** The hours the reply suggests (ticked), or null when it suggests none. */
    /** 4.48.3: the hours for a track chosen after the draft could not be asked for. */
    const val HOURS_NOT_SUGGESTED = "The session's hours could not be suggested for this track. Log them on the track after saving."

    fun hoursRow(reply: JSONObject): JSONObject? {
        val h = reply.optJSONObject("hours") ?: return null
        val n = h.optDouble("hours", 0.0)
        if (n.isNaN() || n <= 0) return null
        return JSONObject().put("hours", hoursText(n)).put("description", h.optString("description")).put("date", h.optString("date")).put("include", true)
    }

    /** Rows as saved-state text, and back. */
    fun toText(rows: List<JSONObject>): String = JSONArray(rows).toString()

    fun fromText(s: String): List<JSONObject> = try {
        JSONArray(s).let { a -> (0 until a.length()).mapNotNull { a.optJSONObject(it) } }
    } catch (e: Exception) { emptyList() }

    /** The form's row (0-based) of each goal that is sent, in the order sent: the server numbers its refusals among those. */
    fun sentGoalRows(goals: List<JSONObject>): List<Int> = goals.indices.filter { goals[it].optBoolean("include") }

    /** The same for tasks: ticked and with a title. */
    fun sentTaskRows(tasks: List<JSONObject>): List<Int> = tasks.indices.filter { tasks[it].optBoolean("include") && tasks[it].optString("title").isNotBlank() }

    /** The keys of the form's row errors: a goal's status, percent and note, a task's title and due date (row 0-based). */
    fun goalStatusKey(i: Int) = "goal_status_$i"
    fun goalPctKey(i: Int) = "goal_pct_$i"
    fun goalNoteKey(i: Int) = "goal_note_$i"
    fun goalKey(i: Int) = "goal_$i"
    fun taskTitleKey(i: Int) = "task_title_$i"
    fun taskDueKey(i: Int) = "task_due_$i"
    const val HOURS = "hours"
    const val HOURS_DESCRIPTION = "hours_description"
    const val HOURS_TRACK = "The hours are logged on the note's training track. Choose the track under Track, or untick the hours."

    /**
     * What stops Save before anything is sent, by the row's error key (in the form's order): a
     * ticked goal's percent, and ticked hours with their description and their track.
     */
    fun problems(goals: List<JSONObject>, hours: JSONObject?, hasTrack: Boolean): Map<String, String> {
        val out = linkedMapOf<String, String>()
        goals.forEachIndexed { i, g ->
            if (g.optBoolean("include") && percent(g.optString("pct")) == null)
                out[goalPctKey(i)] = "Goal ${i + 1} percent complete: enter a whole number from 0 to 100, or untick this goal."
        }
        if (hours != null && hours.optBoolean("include")) {
            if (hours(hours.optString("hours")) == null) out[HOURS] = TypedNumber.commaProblem(hours.optString("hours"), "Hours worked") ?: "Hours worked: enter a number more than 0 and no more than 24, such as 1.5, or untick the hours."
            else if (!hasTrack) out[HOURS] = "Hours worked: " + HOURS_TRACK.replaceFirstChar { it.lowercase() }
            if (hours.optString("description").isBlank()) out[HOURS_DESCRIPTION] = "Hours description: describe the activity, for the hours on the invoice."
        }
        return out
    }

    /** add_note's goal_updates: the ticked goals ([problems] has passed, so each percent reads). */
    fun goalPayload(goals: List<JSONObject>): JSONArray = JSONArray(sentGoalRows(goals).map { i ->
        val g = goals[i]
        JSONObject().put("goal_id", g.optInt("goal_id")).put("status", g.optString("status"))
            .put("progress_pct", percent(g.optString("pct")) ?: g.optInt("current_pct")).put("note", g.optString("note").trim())
            // Where the goal stood when this was drafted. If someone has recorded progress since (a note kept
            // offline for days), the server keeps the newer progress and puts this entry into the goal's history.
            .put("expected_status", g.optString("current_status")).put("expected_pct", g.optInt("current_pct"))
    })

    /** add_note's tasks: ticked and titled. */
    fun taskPayload(tasks: List<JSONObject>): JSONArray = JSONArray(sentTaskRows(tasks).map { i ->
        JSONObject().put("title", tasks[i].optString("title").trim()).put("due", tasks[i].optString("due"))
    })

    /** add_note's hours, or null when they are unticked or there are none. */
    fun hoursPayload(hours: JSONObject?): JSONObject? {
        if (hours == null || !hours.optBoolean("include")) return null
        val h = hours(hours.optString("hours")) ?: return null
        return JSONObject().put("hours", h).put("description", hours.optString("description").trim())
    }

    /**
     * The server's refusals of rows, each under its own row's key on this form. The server numbers
     * the rows it was sent from 1 (goal_pct_2); [goalRows] and [taskRows] are their rows here.
     */
    fun rowErrors(reply: JSONObject?, goalRows: List<Int>, taskRows: List<Int>): Map<String, String> {
        val errs = reply?.optJSONObject("errors") ?: return emptyMap()
        val out = linkedMapOf<String, String>()
        fun renumber(text: String, word: String, sent: Int, row: Int) =
            if (text.startsWith("$word $sent")) "$word ${row + 1}" + text.substring("$word $sent".length) else text
        for (k in errs.keys().asSequence().toList().sorted()) {
            val text = errs.optString(k)
            val m = Regex("^(goal_status|goal_pct|goal_note|goal|task_title|task_due)_(\\d+)$").find(k)
            if (m != null) {
                val n = m.groupValues[2].toInt()
                val isTask = m.groupValues[1].startsWith("task")
                val row = (if (isTask) taskRows else goalRows).getOrNull(n - 1) ?: continue
                out["${m.groupValues[1]}_$row"] = renumber(text, if (isTask) "Task" else "Goal", n, row)
            } else if (k == HOURS || k == HOURS_DESCRIPTION) out[k] = text
        }
        return out
    }

    /** What "Generate structured note" adds to its summary ("" when nothing was drafted). */
    fun drafted(goals: Int, tasks: Int, hours: JSONObject?, hoursNote: String?, updatesNote: String? = null): String {
        var s = ""
        // Why no goals or tasks were drafted (long notes), as the server says it.
        if (!updatesNote.isNullOrBlank()) s += " " + updatesNote.trim()
        if (goals > 0) s += " Progress drafted for $goals ${if (goals == 1) "goal" else "goals"}."
        if (tasks > 0) s += " $tasks follow-up ${if (tasks == 1) "task" else "tasks"} drafted."
        if (hours != null) s += " ${hours.optString("hours")} ${if (hours.optString("hours") == "1") "hour" else "hours"} suggested."
        // 4.49.0: a note can come with suggested hours (hours are already logged that day), and is said with them.
        if (!hoursNote.isNullOrBlank()) s += " " + hoursNote.trim()
        return s
    }

    /**
     * [payload] without the three drafts, as text: what the note's retry key is tied to. The drafts are left out
     * because they are not kept with the draft on the phone: a note restored after the app closed mid-save has the
     * same text and must go with the same key (the server then saves it once), with or without its rows.
     */
    fun retryContent(payload: JSONObject): String = JSONObject(payload.toString()).apply { remove("goal_updates"); remove("tasks"); remove("session_hours") }.toString()

    /** The lines an offline entry shows for these ([body] is add_note's). */
    fun readableLines(body: JSONObject): List<String> {
        val lines = mutableListOf<String>()
        body.optJSONArray("goal_updates").objects().forEach { g -> lines.add("Goal progress: ${g.optString("status")}, ${g.optInt("progress_pct")}%") }
        body.optJSONArray("tasks").objects().forEach { t -> t.optString("title").trim().takeIf { it.isNotEmpty() }?.let { lines.add("Task: $it") } }
        body.optJSONObject("session_hours")?.let { h -> if (h.has("hours")) lines.add("Hours: " + hoursText(h.optDouble("hours"))) }
        return lines
    }
}
