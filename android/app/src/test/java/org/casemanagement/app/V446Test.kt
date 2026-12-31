package org.casemanagement.app

import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.io.File

/** 4.46.0: one recording updates everything. The note form's drafts of goal progress, follow-up tasks and hours (SessionUpdates.kt). */
class V446Test {
    private val app = File("src/main/java/org/casemanagement/app")
    private fun code(name: String) = File(app, name).readText().replace(Regex("/\\*[\\s\\S]*?\\*/"), "").lines().joinToString("\n") { it.substringBefore("//") }

    private val reply = JSONObject("""{"format":"BIRP","sections":["B","I","R","P"],"questions":[],"homework":[],
        "goal_updates":[{"goal_id":7,"goal":"Read a web page by headings","track_id":3,"track":"Screen reader training","current_status":"In Progress","current_pct":40,"status":"In Progress","progress_pct":60,"note":"Found every heading."},
                        {"goal_id":9,"goal":"Send an email","track_id":3,"track":"Screen reader training","current_status":"Not Started","current_pct":0,"status":"Finished","progress_pct":10,"note":""},
                        {"goal_id":0,"goal":"No id"}],
        "tasks":[{"title":"Send the keystroke sheet","due":"2026-12-18"},{"title":"  ","due":""},{"title":"Call the counselor","due":""}],
        "hours":{"hours":1.25,"date":"2026-12-10","description":"Practised headings."},"hours_note":null}""")

    @Test fun typedNumbers() {
        assertEquals(60, SessionUpdateRules.percent(" 60 "))
        assertEquals(0, SessionUpdateRules.percent("0"))
        assertEquals(100, SessionUpdateRules.percent("100"))
        for (bad in listOf("", "101", "-1", "5.5", "50%", "1000", "ten")) assertNull(bad, SessionUpdateRules.percent(bad))
        // 4.49.0: a comma is never the decimal mark (TypedNumber).
        assertNull(SessionUpdateRules.hours("1,5")); assertEquals(1.5, SessionUpdateRules.hours("1.5")!!, 0.0)
        assertEquals(0.25, SessionUpdateRules.hours(".25")!!, 0.0)
        assertEquals(24.0, SessionUpdateRules.hours("24")!!, 0.0)
        for (bad in listOf("", "0", "24.01", "-1", "1h", "1.2.3", ".")) assertNull(bad, SessionUpdateRules.hours(bad))
        assertEquals("1.25", SessionUpdateRules.hoursText(1.25))
        assertEquals("1", SessionUpdateRules.hoursText(1.0))
        assertEquals("0.5", SessionUpdateRules.hoursText(0.5))
        assertEquals("10", SessionUpdateRules.hoursText(10.0))
    }

    @Test fun rowsFromTheReplyAreTickedAndSurviveTheSavedState() {
        val goals = SessionUpdateRules.goalRows(reply)
        assertEquals(2, goals.size)
        assertEquals("60", goals[0].optString("pct"))
        assertTrue(goals[0].optBoolean("include"))
        // A status the form cannot offer falls back to the goal's own.
        assertEquals("Not Started", goals[1].optString("status"))
        val tasks = SessionUpdateRules.taskRows(reply)
        assertEquals(listOf("Send the keystroke sheet", "Call the counselor"), tasks.map { it.optString("title") })
        val hours = SessionUpdateRules.hoursRow(reply)!!
        assertEquals("1.25", hours.optString("hours"))
        assertEquals("2026-12-10", hours.optString("date"))
        assertNull(SessionUpdateRules.hoursRow(JSONObject("""{"hours":null}""")))
        assertNull(SessionUpdateRules.hoursRow(JSONObject("{}")))
        // An older server sends none of the keys.
        assertTrue(SessionUpdateRules.goalRows(JSONObject("{}")).isEmpty() && SessionUpdateRules.taskRows(JSONObject("{}")).isEmpty())
        val back = SessionUpdateRules.fromText(SessionUpdateRules.toText(goals))
        assertEquals(goals.map { it.toString() }, back.map { it.toString() })
        assertTrue(SessionUpdateRules.fromText("not json").isEmpty())
        assertEquals(" Progress drafted for 2 goals. 2 follow-up tasks drafted. 1.25 hours suggested.", SessionUpdateRules.drafted(2, 2, hours, null))
        assertEquals(" Progress drafted for 1 goal. 1 follow-up task drafted. Hours are already logged.", SessionUpdateRules.drafted(1, 1, null, "Hours are already logged."))
        assertEquals("", SessionUpdateRules.drafted(0, 0, null, null))
        assertEquals(" These notes are long, so only the note was drafted.", SessionUpdateRules.drafted(0, 0, null, null, "These notes are long, so only the note was drafted."))
    }

    @Test fun onlyTickedRowsAreSentAndProblemsStopTheSave() {
        val goals = SessionUpdateRules.goalRows(reply).toMutableList()
        goals[0] = JSONObject(goals[0].toString()).put("include", false)
        goals[1] = JSONObject(goals[1].toString()).put("pct", "150")
        val tasks = SessionUpdateRules.taskRows(reply).toMutableList()
        tasks[0] = JSONObject(tasks[0].toString()).put("include", false)
        val hours = SessionUpdateRules.hoursRow(reply)!!
        assertEquals(listOf(1), SessionUpdateRules.sentGoalRows(goals))
        assertEquals(listOf(1), SessionUpdateRules.sentTaskRows(tasks))
        // The unticked goal's percent is not checked; the ticked one's is, on its own row.
        val bad = SessionUpdateRules.problems(goals, JSONObject(hours.toString()).put("hours", "lots").put("description", " "), true)
        assertEquals(setOf(SessionUpdateRules.goalPctKey(1), SessionUpdateRules.HOURS, SessionUpdateRules.HOURS_DESCRIPTION), bad.keys)
        assertTrue(bad.getValue(SessionUpdateRules.goalPctKey(1)).startsWith("Goal 2 percent complete: "))
        // Hours need the note's track; unticked hours need nothing.
        assertTrue(SessionUpdateRules.problems(emptyList(), hours, false).getValue(SessionUpdateRules.HOURS).startsWith("Hours worked: the hours are logged on the note's training track."))
        assertTrue(SessionUpdateRules.problems(emptyList(), JSONObject(hours.toString()).put("include", false).put("hours", ""), false).isEmpty())
        assertTrue(SessionUpdateRules.problems(emptyList(), null, false).isEmpty())
        goals[1] = JSONObject(goals[1].toString()).put("pct", "15").put("note", "  Wrote the address.  ")
        // (org.json keeps no key order, so each value is read by its name.)
        val sentGoals = SessionUpdateRules.goalPayload(goals)
        assertEquals(1, sentGoals.length())
        sentGoals.getJSONObject(0).let { g ->
            assertEquals(setOf("goal_id", "status", "progress_pct", "note", "expected_status", "expected_pct"), g.keys().asSequence().toSet())
            // Where the goal stood when it was drafted goes too, so the server can keep newer progress.
            assertEquals("Not Started", g.getString("expected_status")); assertEquals(0, g.getInt("expected_pct"))
            assertEquals(9, g.getInt("goal_id")); assertEquals("Not Started", g.getString("status"))
            assertEquals(15, g.getInt("progress_pct")); assertEquals("Wrote the address.", g.getString("note"))
        }
        val sentTasks = SessionUpdateRules.taskPayload(tasks)
        assertEquals(1, sentTasks.length())
        assertEquals("Call the counselor", sentTasks.getJSONObject(0).getString("title"))
        assertEquals("", sentTasks.getJSONObject(0).getString("due"))
        SessionUpdateRules.hoursPayload(hours)!!.let { h ->
            assertEquals(setOf("hours", "description"), h.keys().asSequence().toSet())
            assertEquals(1.25, h.getDouble("hours"), 0.0); assertEquals("Practised headings.", h.getString("description"))
        }
        assertNull(SessionUpdateRules.hoursPayload(JSONObject(hours.toString()).put("include", false)))
        assertNull(SessionUpdateRules.hoursPayload(null))
    }

    @Test fun aRefusalIsPutOnTheRowItIsAbout() {
        // The server numbers the rows it was sent from 1; rows 1 and 3 of the form were sent (0-based 0 and 2).
        val refused = JSONObject("""{"error":"x","errors":{"goal_pct_2":"Goal 2 percent complete: enter a whole number from 0 to 100.","task_due_1":"Task 1 due date: enter a valid date.","hours":"Hours: no more than 24.","subject":"Subject: required"}}""")
        val errs = SessionUpdateRules.rowErrors(refused, goalRows = listOf(0, 2), taskRows = listOf(1))
        assertEquals("Goal 3 percent complete: enter a whole number from 0 to 100.", errs[SessionUpdateRules.goalPctKey(2)])
        assertEquals("Task 2 due date: enter a valid date.", errs[SessionUpdateRules.taskDueKey(1)])
        assertEquals("Hours: no more than 24.", errs[SessionUpdateRules.HOURS])
        assertEquals(3, errs.size)
        assertTrue(SessionUpdateRules.rowErrors(null, emptyList(), emptyList()).isEmpty())
        // A number past the rows sent is left to the form's summary.
        assertTrue(SessionUpdateRules.rowErrors(JSONObject("""{"errors":{"goal_9":"Goal 9: not this client's."}}"""), listOf(0), emptyList()).isEmpty())
    }

    @Test fun theSavedMessageAndTheOfflineEntrySayWhatWentWithTheNote() {
        assertEquals("Case note saved. 1 homework item added to the client portal. Progress recorded on 2 goals. 1 task added to your tasks. 1.25 hours logged.",
            noteSavedMessage(JSONObject("""{"ok":true,"homework_created":1,"updates_summary":"Progress recorded on 2 goals. 1 task added to your tasks. 1.25 hours logged."}""")))
        assertEquals("Case note saved. Progress recorded on 1 goal. The hours were not logged: no rate.",
            noteSavedMessage(JSONObject("""{"ok":true,"updates_summary":"Progress recorded on 1 goal.","warning":"The hours were not logged: no rate.","hours_error":"The hours were not logged: no rate."}""")))
        // An older server's reply reads as before.
        assertEquals("Case note saved.", noteSavedMessage(JSONObject("""{"ok":true}""")))
        assertEquals("This was already saved from an earlier try, so it was not added twice. The hours were not logged: no rate.",
            noteSavedMessage(JSONObject("""{"ok":true,"deduplicated":true,"hours_error":"The hours were not logged: no rate."}""")))
        val body = JSONObject().put("client_id", 4).put("subject", "Session").put("note_format", "free").put("body", "Text")
            .put("goal_updates", JSONArray("""[{"goal_id":7,"status":"In Progress","progress_pct":60,"note":"x"}]"""))
            .put("tasks", JSONArray("""[{"title":"Send the sheet","due":""}]""")).put("session_hours", JSONObject("""{"hours":1.5,"description":"Training"}"""))
        val text = QueueRules.readable("add_note", body.toString(), "Case note: Session")
        assertTrue(text, text.contains("Goal progress: In Progress, 60%") && text.contains("Task: Send the sheet") && text.contains("Hours: 1.5"))
        // The lists are said once, in words, never as raw JSON.
        assertTrue(text, !text.contains("goal_id") && !text.contains("Goal updates") && !text.contains("Session hours") && !text.contains("[{"))
    }

    @Test fun theRetryKeyIsTiedToTheNoteNotToItsRows() {
        val note = JSONObject().put("client_id", 4).put("subject", "Session").put("body", "Text")
        val withRows = JSONObject(note.toString()).put("goal_updates", JSONArray("""[{"goal_id":7}]""")).put("tasks", JSONArray("""[{"title":"x"}]""")).put("session_hours", JSONObject("""{"hours":1}"""))
        // A note restored after the app closed mid-save has its text but not its rows: the same key, so the server saves it once.
        assertEquals(SessionUpdateRules.retryContent(note), SessionUpdateRules.retryContent(withRows))
        assertTrue(SessionUpdateRules.retryContent(withRows) != SessionUpdateRules.retryContent(JSONObject(withRows.toString()).put("body", "Changed")))
        // The payload itself is left whole.
        assertTrue(withRows.has("goal_updates") && withRows.has("tasks") && withRows.has("session_hours"))
        val form = code("ui/ClientsScreen.kt")
        assertTrue(form.contains("draft.idemFor(\"add_note\" + org.casemanagement.app.SessionUpdateRules.retryContent(payload), idem, lastTry)"))
        // The suggested hours go with their recording: deleting it, or recording again, clears them.
        assertTrue(form.contains("{ if (it != recordingId) { hoursRows = emptyList(); hoursNote = null;"))
    }

    @Test fun theNoteFormAsksForTheDraftsAndSendsThemWithTheNote() {
        val form = code("ui/ClientsScreen.kt")
        assertTrue(form.contains("request.put(\"updates\", true)"))
        assertTrue(form.contains("put(\"duration_seconds\", recorded.durationSeconds).put(\"recorded_at\", recorded.recordedAt)"))
        assertTrue(form.contains("payload.put(\"goal_updates\"") && form.contains("payload.put(\"tasks\"") && form.contains("payload.put(\"session_hours\", it)"))
        // Hours go only with a recording, a track and no scheduled session; nothing is sent from an edit or an addendum.
        assertTrue(form.contains("if (recorded != null && !forSession && noteTrack > 0) org.casemanagement.app.SessionUpdateRules.hoursPayload("))
        assertTrue(form.contains("SessionUpdateRows(goalUpdates"))
        val rows = code("ui/SessionUpdatesUi.kt")
        // Every row's tick box carries its own help; no text stop of its own explains a row.
        assertTrue(rows.contains("recorded when you save the note") && rows.contains("added when you save the note") && rows.contains("logged when you save the note"))
        assertTrue(rows.contains("Choice(\"Goal \$n status\"") && rows.contains("SessionUpdateRules.STATUSES.map { it to it }"))
    }
}
