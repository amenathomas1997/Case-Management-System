package org.casemanagement.app.ui

import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.text.input.KeyboardType
import org.casemanagement.app.SessionUpdateRules
import org.json.JSONObject

/**
 * The note form's rows for what the session also changes (4.46.0; SessionUpdates.kt): progress on
 * the client's goals, follow-up tasks for the staff member, and a recording's hours. Each group has
 * a heading and is shown only when it has something. Every row starts with a tick box that says
 * what it does (and, for a goal, where the goal stands) in its own name; the row's fields are shown
 * while it is ticked, each named with its row ("Goal 2 status"), so nothing needs a stop of its own.
 * [errors] are the rows' own errors, by SessionUpdateRules' keys; changing a field clears its error.
 */
@Composable
fun SessionUpdateRows(
    goals: List<JSONObject>, onGoals: (List<JSONObject>) -> Unit,
    tasks: List<JSONObject>, onTasks: (List<JSONObject>) -> Unit,
    hours: JSONObject?, onHours: (JSONObject?) -> Unit,
    hoursNote: String?, hoursTrack: String?,
    errors: Map<String, String>, onErrors: (Map<String, String>) -> Unit,
) {
    fun copy(o: JSONObject, key: String, v: Any): JSONObject = JSONObject(o.toString()).put(key, v)
    if (goals.isNotEmpty()) {
        Heading("Goal progress from this session")
        goals.forEachIndexed { i, g ->
            val n = i + 1
            fun edit(key: String, v: Any, clears: String? = null) {
                onGoals(goals.toMutableList().also { it[i] = copy(it[i], key, v) })
                if (clears != null && clears in errors) onErrors(errors - clears)
            }
            val stands = "on ${g.optString("track")}, now ${g.optString("current_status")}, ${g.optInt("current_pct")} percent"
            Tick("Record progress on goal $n: ${g.optString("goal")}", g.optBoolean("include"), error = errors[SessionUpdateRules.goalKey(i)],
                spoken = "Record progress on goal $n: ${g.optString("goal")}, $stands, recorded when you save the note") { on ->
                onGoals(goals.toMutableList().also { it[i] = copy(it[i], "include", on) })
                if (!on) onErrors(errors - setOf(SessionUpdateRules.goalKey(i), SessionUpdateRules.goalStatusKey(i), SessionUpdateRules.goalPctKey(i), SessionUpdateRules.goalNoteKey(i)))
            }
            if (g.optBoolean("include")) {
                // Choosing Achieved fills in 100, as the goal's own progress form does.
                Choice("Goal $n status", g.optString("status"), SessionUpdateRules.STATUSES.map { it to it }, error = errors[SessionUpdateRules.goalStatusKey(i)]) { s ->
                    onGoals(goals.toMutableList().also { it[i] = copy(it[i], "status", s).apply { if (s == "Achieved") put("pct", "100") } })
                    onErrors(errors - (if (s == "Achieved") setOf(SessionUpdateRules.goalStatusKey(i), SessionUpdateRules.goalPctKey(i)) else setOf(SessionUpdateRules.goalStatusKey(i))))
                }
                Field("Goal $n percent complete", g.optString("pct"), { edit("pct", it, SessionUpdateRules.goalPctKey(i)) },
                    hint = "0 to 100", error = errors[SessionUpdateRules.goalPctKey(i)], keyboard = KeyboardType.Number)
                Field("Goal $n progress note", g.optString("note"), { edit("note", it, SessionUpdateRules.goalNoteKey(i)) },
                    hint = "optional", error = errors[SessionUpdateRules.goalNoteKey(i)], singleLine = false, minLines = 2)
            }
        }
    }
    if (tasks.isNotEmpty()) {
        Heading("Follow-up tasks for you")
        tasks.forEachIndexed { i, t ->
            val n = i + 1
            fun edit(key: String, v: Any, clears: String) {
                onTasks(tasks.toMutableList().also { it[i] = copy(it[i], key, v) })
                if (clears in errors) onErrors(errors - clears)
            }
            val named = t.optString("title").ifBlank { "task $n" }
            Tick("Add to my tasks: $named", t.optBoolean("include"), spoken = "Add to my tasks: $named, added when you save the note") { on ->
                onTasks(tasks.toMutableList().also { it[i] = copy(it[i], "include", on) })
                if (!on) onErrors(errors - setOf(SessionUpdateRules.taskTitleKey(i), SessionUpdateRules.taskDueKey(i)))
            }
            if (t.optBoolean("include")) {
                Field("Task $n title", t.optString("title"), { edit("title", it, SessionUpdateRules.taskTitleKey(i)) }, error = errors[SessionUpdateRules.taskTitleKey(i)])
                DateField("Task $n due date", t.optString("due"), { edit("due", it, SessionUpdateRules.taskDueKey(i)) },
                    extra = EMPTY_FOR_NONE, range = DateRange.years(2000, currentYear() + 5), error = errors[SessionUpdateRules.taskDueKey(i)])
            }
        }
    }
    if (hours != null) {
        Heading("Session hours")
        val whereTo = listOfNotNull(hoursTrack?.takeIf { it.isNotBlank() }?.let { "on $it" }, hours.optString("date").takeIf { it.isNotBlank() }?.let { "for " + showDate(it) }).joinToString(" ")
        Tick("Log this session's hours", hours.optBoolean("include"),
            spoken = "Log this session's hours" + (if (whereTo.isEmpty()) "" else ", $whereTo") + ", logged when you save the note") { on ->
            onHours(copy(hours, "include", on))
            if (!on) onErrors(errors - setOf(SessionUpdateRules.HOURS, SessionUpdateRules.HOURS_DESCRIPTION))
        }
        if (hours.optBoolean("include")) {
            Field("Hours worked", hours.optString("hours"), { onHours(copy(hours, "hours", it)); if (SessionUpdateRules.HOURS in errors) onErrors(errors - SessionUpdateRules.HOURS) },
                hint = "from the recording's length, to the quarter hour", error = errors[SessionUpdateRules.HOURS], keyboard = KeyboardType.Decimal)
            Field("Hours description", hours.optString("description"), { onHours(copy(hours, "description", it)); if (SessionUpdateRules.HOURS_DESCRIPTION in errors) onErrors(errors - SessionUpdateRules.HOURS_DESCRIPTION) },
                hint = "for the hours on the invoice", error = errors[SessionUpdateRules.HOURS_DESCRIPTION], singleLine = false, minLines = 2)
        }
        // 4.49.0: hours suggested with a note (hours are already logged that day): the note directly under them.
        if (!hoursNote.isNullOrBlank()) Text(hoursNote)
    } else if (!hoursNote.isNullOrBlank()) {
        Heading("Session hours")
        Text(hoursNote)
    }
}
