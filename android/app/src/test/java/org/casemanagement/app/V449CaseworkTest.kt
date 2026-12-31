package org.casemanagement.app

import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.io.File

/** 4.49.0: the daily casework on the server's new actions (inc/api_449.php): what is asked, sent and read. Made-up names only. */
class V449CaseworkTest {
    private val main = File("src/main/java/org/casemanagement/app")
    private fun source(name: String): String = File(main, name).readText()
    /** What a body sends, whatever order its keys are written in. */
    private fun sent(o: JSONObject): Map<String, String> = o.keys().asSequence().associateWith { o.get(it).toString() }
    private fun code(name: String): String = source(name).lines().filterNot { it.trim().startsWith("//") || it.trim().startsWith("*") || it.trim().startsWith("/*") }.joinToString("\n")

    @Test fun aListIsReadAPageAtATime() {
        // The server's paging fields; an older server sends no "more", and then its count decides.
        assertEquals(PageInfo(140, true), Paging.info(JSONObject("""{"total":140,"limit":30,"offset":0,"more":true}"""), 30))
        assertEquals(PageInfo(60, false), Paging.info(JSONObject("""{"total":60,"limit":30,"offset":30,"more":false}"""), 60))
        assertEquals(PageInfo(75, true), Paging.info(JSONObject("""{"notes_total":75}"""), 50, "notes_total"))
        assertEquals(PageInfo(50, false), Paging.info(JSONObject("""{"notes_total":50}"""), 50, "notes_total"))
        assertEquals(PageInfo(12, false), Paging.info(JSONObject("{}"), 12))
        // The count is never below what is shown (a row added meanwhile).
        assertEquals(31, Paging.info(JSONObject("""{"total":30,"more":false}"""), 31).total)
        assertEquals(mapOf("track_id" to "7", "offset" to "200"), Paging.next(mapOf("track_id" to "7"), 200))
        assertEquals(mapOf("id" to "3", "notes_offset" to "50"), Paging.next(mapOf("id" to "3"), 50, offsetKey = "notes_offset"))
        assertEquals(mapOf("offset" to "30", "limit" to "30"), Paging.next(emptyMap(), 30, 30))
        // A page that repeats a row already shown (one was added on the server meanwhile) adds it once.
        assertEquals(listOf(4, 5), Paging.fresh(listOf(1, 2, 3), listOf(3, 4, 5)) { it })
    }

    @Test fun closedSessionsAreAskedForWithTheirFiltersAndRead() {
        assertEquals(emptyMap<String, String>(), ClosedFilters().query()); assertFalse(ClosedFilters().any)
        val f = ClosedFilters("12", "3", "No Show", "2026-12-01", "2026-12-31", true)
        assertTrue(f.any)
        assertEquals(mapOf("client_id" to "12", "office_id" to "3", "status" to "No Show", "from" to "2026-12-01", "to" to "2026-12-31", "mine" to "1"), f.query())
        val r = JSONObject("""{"ok":true,"sessions":[
            {"id":41,"start_at":"2026-12-28 10:00:00","end_at":"2026-12-28 11:00:00","status":"Completed","client_id":12,"client":"Jordan Example","user_id":2,
             "instructor":"Sam Teacher","track_id":7,"track_title":"Screen reader training","location":null,"is_remote":true,"notes":null,"group_uid":null,
             "checked_in_at":null,"client_time":"10:00 AM MST","note_pending":true,"can_write_note":true,"work_log_id":88},
            {"id":40,"start_at":"2026-12-27 09:00:00","end_at":"2026-12-27 10:00:00","status":"Cancelled","client_id":13,"client":"Riley Sample","user_id":2,
             "instructor":null,"track_id":null,"track_title":null,"location":"Office","is_remote":false,"notes":"Rescheduled","group_uid":null,
             "checked_in_at":null,"client_time":null,"note_pending":false,"can_write_note":false,"work_log_id":null}],
            "total":45,"limit":30,"offset":0,"more":true,"statuses":["Completed","No Show","Cancelled"],"offices":[{"id":3,"name":"North office"}],
            "filtered":false,"empty_text":"No closed sessions yet."}""")
        val c = Casework.closedSessions(r)
        assertEquals(2, c.sessions.size); assertEquals(PageInfo(45, true), c.page)
        assertEquals(listOf("Completed", "No Show", "Cancelled"), c.statuses); assertEquals(listOf("3" to "North office"), c.offices)
        assertEquals("No closed sessions yet.", c.emptyText); assertFalse(c.filtered)
        val first = c.sessions[0]
        assertEquals(41, first.id); assertEquals("Jordan Example", first.client); assertEquals(7, first.trackId); assertEquals(88, first.workLogId)
        assertTrue(first.notePending); assertTrue(first.canWriteNote); assertTrue(first.remote); assertEquals("10:00 AM MST", first.clientTime)
        val second = c.sessions[1]
        assertNull(second.trackId); assertNull(second.workLogId); assertNull(second.instructor); assertEquals("Rescheduled", second.notes); assertFalse(second.canWriteNote)
        // The next page counts on from what is shown.
        assertEquals(PageInfo(45, false), Casework.closedSessions(JSONObject("""{"sessions":[{"id":1,"status":"Completed","client":"A"}],"total":45,"more":false}"""), before = 44).page)
    }

    @Test fun severalEndedSessionsAreRecordedInTheServersWords() {
        val c = Casework.closeChoices(JSONObject("""{"ok":true,"sessions":[
            {"id":5,"client_id":12,"client":"Jordan Example","start_at":"2026-12-28 10:00:00","end_at":"2026-12-28 11:00:00","label":"Jordan Example, Mon Dec 28, 10:00 AM"},
            {"id":6,"client_id":13,"client":"Riley Sample","start_at":"2026-12-29 10:00:00","end_at":"2026-12-29 11:00:00","label":"Riley Sample, Tue Dec 29, 10:00 AM"}],
            "offered":true,"title":"Record several as no-show or cancelled","sessions_label":"Sessions","to_label":"Record them as",
            "to_choices":[{"value":"No Show","label":"No show"},{"value":"Cancelled","label":"Cancelled"}],"to_default":"No Show",
            "button":"Record the chosen sessions","confirm":"Record the chosen sessions? Each client's counselor is emailed about a no-show."}"""))
        assertTrue(c.offered); assertEquals(listOf(CloseChoice(5, "Jordan Example, Mon Dec 28, 10:00 AM"), CloseChoice(6, "Riley Sample, Tue Dec 29, 10:00 AM")), c.sessions)
        assertEquals("Record several as no-show or cancelled", c.title); assertEquals("Sessions", c.sessionsLabel); assertEquals("Record them as", c.toLabel)
        assertEquals(listOf("No Show" to "No show", "Cancelled" to "Cancelled"), c.toChoices); assertEquals("No Show", c.toDefault)
        assertEquals("Record the chosen sessions", c.button); assertEquals("Record the chosen sessions? Each client's counselor is emailed about a no-show.", c.confirm)
        assertFalse(Casework.closeChoices(JSONObject("""{"sessions":[{"id":5,"label":"One"}],"offered":false}""")).offered)
        assertEquals(mapOf("session_ids" to "[5,6]", "to" to "No Show"), sent(Casework.closeBody(setOf(6, 5), "No Show")))
        // The result: the server's sentence, then every skipped session with why, read out once.
        val done = Casework.closeResult(JSONObject("""{"ok":true,"recorded":2,"recorded_ids":[5,6],"to":"No Show",
            "skipped":[{"id":7,"name":"Morgan Test, Mon Dec 28, 2:00 PM","why":"Its outcome was already recorded."}],
            "message":"2 sessions recorded as No Show. 1 could not be (already recorded, or not on your caseload)."}"""))
        assertEquals(2, done.recorded); assertEquals(listOf(5, 6), done.recordedIds)
        assertEquals(listOf("Morgan Test, Mon Dec 28, 2:00 PM: Its outcome was already recorded."), done.skippedLines)
        assertEquals("2 sessions recorded as No Show. 1 could not be (already recorded, or not on your caseload). Morgan Test, Mon Dec 28, 2:00 PM: Its outcome was already recorded.", done.said)
        // None recorded is a 409 that still names what it skipped.
        val refused = ApiException("Nothing was recorded: 1 could not be (already recorded, or not on your caseload).", 409, reply = JSONObject(
            """{"ok":false,"error":"Nothing was recorded: 1 could not be (already recorded, or not on your caseload).","recorded":0,"recorded_ids":[],"to":"Cancelled","skipped":[{"id":9,"name":"Session #9","why":"It is not on your caseload."}]}"""))
        val none = Casework.closeRefusal(refused)!!
        assertEquals(0, none.recorded); assertEquals("Nothing was recorded: 1 could not be (already recorded, or not on your caseload). Session #9: It is not on your caseload.", none.said)
        assertNull(Casework.closeRefusal(ApiException("Record them as: choose No show or Cancelled.", 422, reply = JSONObject("""{"ok":false,"errors":{"to":"x"}}"""))))
    }

    @Test fun homeworkPracticeAndFeedback() {
        assertEquals(mapOf("client_id" to "12"), Casework.practiceQuery(12, 0)); assertEquals(mapOf("homework_id" to "4"), Casework.practiceQuery(12, 4))
        val p = Casework.practiceUpdates(JSONObject("""{"ok":true,"client_id":12,"client_name":"Jordan Example","homework_id":null,"homework_title":null,"updates":[
            {"id":31,"homework_id":4,"homework_title":"Practice headings","minutes":15,"difficulty":"Hard","notes":"Lost my place twice.","created_at":"2026-12-29 18:00:00",
             "line":"15 minutes — Hard","staff_feedback":null,"feedback_at":null,"feedback_by":null},
            {"id":30,"homework_id":4,"homework_title":"Practice headings","minutes":20,"difficulty":"Easy","notes":"","created_at":"2026-12-28 18:00:00",
             "line":"20 minutes — Easy","staff_feedback":"Good work.","feedback_at":"2026-12-29 09:00:00","feedback_by":"Sam Teacher"}],
            "total":2,"limit":100,"offset":0,"more":false,"note":"Client reports do not mark homework complete.","empty_text":"No practice updates for this client yet.",
            "feedback_label":"Feedback for the client","feedback_max":2000}"""))
        assertEquals("Jordan Example", p.clientName); assertNull(p.homeworkId); assertEquals(2, p.updates.size); assertEquals(PageInfo(2, false), p.page)
        assertEquals("15 minutes — Hard", p.updates[0].line); assertNull(p.updates[0].staffFeedback)
        assertEquals("Good work.", p.updates[1].staffFeedback); assertEquals("Sam Teacher", p.updates[1].feedbackBy)
        assertEquals("Client reports do not mark homework complete.", p.note); assertEquals("No practice updates for this client yet.", p.emptyText)
        assertEquals("Feedback for the client", p.feedbackLabel); assertEquals(2000, p.feedbackMax)
        assertEquals(2000, Casework.practiceUpdates(JSONObject("""{"updates":[]}""")).feedbackMax)
        assertEquals(mapOf("practice_id" to "31", "feedback" to "Try the rotor."), sent(Casework.feedbackBody(31, "  Try the rotor. ")))
    }

    @Test fun aHomeworkDraftFromANoteFillsTheFormAndSavesNothing() {
        assertEquals(mapOf("track_id" to "7", "note_id" to "55"), sent(Casework.homeworkDraftBody(7, 55)))
        val d = Casework.homeworkDraft(JSONObject("""{"ok":true,"track_id":7,"note_id":55,"title":"Practice headings","instructions":"Open three pages.\n\nPractice time: about 15 minutes a day.",
            "minutes":15,"due_days":7,"due_date":"2027-01-07","usage_id":9,
            "message":"Draft from the note \"Session 4\": review and change it before assigning. The AI suggests it is due in 7 days. Nothing is saved until you choose Assign.",
            "warning":"The draft still says he or she: change it to the client."}"""))
        assertEquals("Practice headings", d.title); assertEquals("2027-01-07", d.dueDate); assertEquals(7, d.dueDays); assertEquals(15, d.minutes)
        assertTrue(d.instructions.endsWith("Practice time: about 15 minutes a day."))
        assertEquals(d.message + " The draft still says he or she: change it to the client.", d.said)
        val plain = Casework.homeworkDraft(JSONObject("""{"title":"T","instructions":"I","due_date":null,"message":"M","warning":null}"""))
        assertNull(plain.dueDate); assertNull(plain.warning); assertEquals("M", plain.said)
        assertNull(Casework.homeworkDraft(JSONObject("""{"due_date":"next week"}""")).dueDate)
        // The draft only fills the Assign homework form: the one thing that saves is the form's own Assign.
        val docs = code("ui/DocumentsScreen.kt")
        assertEquals(1, Regex("\"assign_homework\"").findAll(docs).count())
        assertFalse(code("ui/V449Screens.kt").contains("\"assign_homework\""))
    }

    @Test fun theSmallBodiesAndTheirAnswers() {
        assertEquals(mapOf("note_id" to "8", "fingerprint" to "abc123", "rationale" to "Reviewed with the counselor."), sent(Casework.reviewAckBody(8, "abc123", " Reviewed with the counselor. ")))
        assertTrue(Casework.reviewStale(ApiException("This note was edited after the page was opened, so the review was not recorded. Read the note text again, then record the review.", 409, reply = JSONObject("""{"ok":false,"stale":true}"""))))
        assertFalse(Casework.reviewStale(ApiException("x", 409, reply = JSONObject("""{"ok":false,"idem_conflict":true}"""))))
        assertFalse(Casework.reviewStale(ApiException("x", 422, reply = JSONObject("""{"ok":false,"stale":true}"""))))
        assertEquals(mapOf("name" to "Jordan Example", "reason" to "Low vision"), sent(Casework.referralBody(" Jordan Example ", " Low vision ")))
        assertEquals(mapOf("name" to "Jordan Example"), sent(Casework.referralBody("Jordan Example", "  ")))
        assertEquals(mapOf("request_ids" to "[3,5]", "to" to "Done"), sent(Casework.requestsCloseBody(listOf(5, 3), "Done")))
        assertEquals(mapOf("usage_id" to "9", "rating" to "Helpful", "comment" to "Clear."), sent(Casework.rateBody(9, "Helpful", " Clear. ")))
        val rows = listOf(JSONObject("""{"id":1,"can_bulk_close":true}"""), JSONObject("""{"id":2,"can_bulk_close":false,"can_publish":true}"""), JSONObject("""{"id":3}"""))
        assertEquals(listOf(1), Casework.bulkClosable(rows).map { it.optInt("id") })
    }

    @Test fun anInvoiceIsOfferedOnlyWithTheServersButtonAndQuestion() {
        val p = Casework.invoicePreview(JSONObject("""{"ok":true,"track_id":7,"track_title":"Screen reader training","client_id":12,"client_name":"Jordan Example",
            "summary":"$100.00 is unbilled on this track.","billable":true,"can_generate":true,"button":"Generate invoice for $100.00 unbilled (2 hours)",
            "confirm":"Create a draft invoice for $100.00?","billable_total":300,"unbilled_total":100,"no_charge":false}"""))
        assertTrue(p.canGenerate); assertEquals("Generate invoice for $100.00 unbilled (2 hours)", p.button); assertEquals("Create a draft invoice for $100.00?", p.confirm)
        assertEquals("$100.00 is unbilled on this track.", p.summary)
        assertFalse(Casework.invoicePreview(JSONObject("""{"summary":"Nothing is unbilled.","billable":true,"can_generate":false,"button":"Generate invoice"}""")).canGenerate)
        assertFalse(Casework.invoicePreview(JSONObject("""{"summary":"S","can_generate":true}""")).canGenerate)
    }

    @Test fun earlierVersionsAndAiQualityAndASignature() {
        val v = Casework.noteVersions(JSONObject("""{"ok":true,"note_id":8,"client_id":12,"subject":"Session 4","created_at":"2026-12-20 10:00:00","versions":[
            {"id":2,"subject":"Session 4","note_type":"Case Note","note_format":"free","body":"Second text.","written_at":"2026-12-21 10:00:00","written_by":"Sam Teacher",
             "replaced_at":"2026-12-22 10:00:00","replaced_by":"Sam Teacher","line":"Written Dec 21 by Sam Teacher · replaced Dec 22 by Sam Teacher · Case Note"},
            {"id":1,"subject":"Session four","note_type":"Case Note","note_format":"free","body":"First text.","written_at":null,"written_by":null,"replaced_at":"2026-12-21 10:00:00","replaced_by":null,"line":"Replaced Dec 21 · Case Note"}],
            "total":2,"heading":"Earlier versions (2)"}"""))
        assertEquals("Earlier versions (2)", v.heading); assertEquals(2, v.versions.size); assertEquals("First text.", v.versions[1].body)
        assertEquals("Written Dec 21 by Sam Teacher · replaced Dec 22 by Sam Teacher · Case Note", v.versions[0].line)
        assertEquals("Earlier versions (3)", Casework.versionsLabel(3)); assertEquals("Earlier versions (0)", Casework.noteVersions(JSONObject("{}")).heading)
        assertEquals(3, parseNote(JSONObject("""{"id":8,"subject":"S","versions":3}""")).versions); assertEquals(0, parseNote(JSONObject("""{"id":8}""")).versions)

        val q = Casework.aiQuality(JSONObject("""{"ok":true,"requests":[{"id":9,"feature":"note","created_at":"2026-12-30 10:00:00","outcome":"Succeeded","cut_off":false,
            "title":"Structured note","provider":"anthropic","model":"m","chars_in":1200,"chars_out":800,"detail":"1,200 characters in, 800 out","rating":null,"comment":""},
            {"id":8,"feature":"letter","created_at":"2026-12-29 10:00:00","outcome":"Failed","cut_off":true,"title":"Letter","provider":"p","model":"m","chars_in":10,"chars_out":0,"detail":"d","rating":"Incorrect","comment":"Wrong date."}],
            "intro":"Rate what the AI wrote.","ratings":["Helpful","Incorrect","Missing information","Accessibility issue"],"rating_label":"Rating",
            "comment_label":"Feedback (no client information)","comment_max":1000,"button":"Save feedback","is_admin":true,
            "summary":["note: 12 calls, 1 failures, 0 cut off, 0 unknown"],"staff_feedback":["Sam Teacher: Helpful"]}"""))
        assertEquals(2, q.requests.size); assertNull(q.requests[0].rating); assertEquals("Incorrect", q.requests[1].rating); assertTrue(q.requests[1].cutOff)
        assertEquals(listOf("Helpful", "Incorrect", "Missing information", "Accessibility issue"), q.ratings)
        assertEquals("Rating", q.ratingLabel); assertEquals("Feedback (no client information)", q.commentLabel); assertEquals(1000, q.commentMax); assertEquals("Save feedback", q.button)
        assertTrue(q.isAdmin); assertEquals(1, q.summary.size); assertEquals(listOf("Sam Teacher: Helpful"), q.staffFeedback)
        val mine = Casework.aiQuality(JSONObject("""{"requests":[],"is_admin":false}"""))
        assertFalse(mine.isAdmin); assertTrue(mine.summary.isEmpty()); assertTrue(mine.staffFeedback.isEmpty())

        val png = java.util.Base64.getEncoder().encodeToString(byteArrayOf(1, 2, 3, 4))
        val s = Casework.signature(JSONObject("""{"ok":true,"id":88,"track_id":7,"signed_name":"Jordan Example","text":"Signed by Jordan Example (work log #88).",
            "alt":"Signature of Jordan Example","name":"signature-88.png","mime":"image/png","data":"$png"}"""))
        assertNotNull(s); assertEquals("Signed by Jordan Example (work log #88).", s!!.text); assertEquals("Signature of Jordan Example", s.alt); assertEquals(4, s.image.size)
        assertNull(Casework.signature(JSONObject("""{"id":88,"data":""}"""))); assertNull(Casework.signature(JSONObject("""{"id":88,"data":"not base64 !"}""")))
        val log = parseWorkLogs(JSONObject("""{"logs":[{"id":88,"work_date":"2026-12-28","hours":2,"mileage":0,"description":"Training","is_billed":false,"has_signature":true,"signed_name":"Jordan Example"},
            {"id":89,"work_date":"2026-12-29","hours":1,"mileage":0,"description":"Training","is_billed":false}]}"""))
        assertTrue(log[0].hasSignature); assertEquals("Jordan Example", log[0].signedName); assertFalse(log[1].hasSignature)
    }

    @Test fun whoWasPresentAndAWarningWithADraft() {
        assertEquals(listOf("Present: Jordan Example, Riley Sample.", "Absent: Morgan Test."),
            Casework.attendanceLines(JSONObject("""{"present_names":["Jordan Example","Riley Sample"],"absent_names":["Morgan Test"]}""")))
        assertEquals(listOf("Present: Jordan Example."), Casework.attendanceLines(JSONObject("""{"present_names":["Jordan Example"],"absent_names":[]}""")))
        assertEquals(listOf("Present: nobody.", "Absent: Morgan Test."), Casework.attendanceLines(JSONObject("""{"present_names":[],"absent_names":["Morgan Test"]}""")))
        assertTrue(Casework.attendanceLines(JSONObject("{}")).isEmpty())
        assertEquals(mapOf("to" to "To: choose a day on or after the From day."),
            Casework.fieldErrors(ApiException("To: choose a day on or after the From day.", 422, reply = JSONObject("""{"ok":false,"errors":{"to":"To: choose a day on or after the From day."}}"""))))
        assertTrue(Casework.fieldErrors(ApiException("x", 500)).isEmpty())
        assertEquals("Change he to the client.", Casework.warning(JSONObject("""{"warning":" Change he to the client. "}""")))
        assertNull(Casework.warning(JSONObject("""{"warning":null}"""))); assertNull(Casework.warning(JSONObject("""{"warning":""}"""))); assertNull(Casework.warning(null))
        assertEquals("Draft ready. Change he to the client.", Casework.withWarning("Draft ready.", JSONObject("""{"warning":"Change he to the client."}""")))
        assertEquals("Draft ready.", Casework.withWarning("Draft ready.", JSONObject("{}")))
    }

    @Test fun noneOfTheNewChangesIsKeptToSendLater() {
        // Each is sent with Api.call or Api.callOnce, never through saveOrQueue, and none is named in the offline queue's rules.
        val all = main.walkTopDown().filter { it.extension == "kt" }.map { it.readText() }.joinToString("\n")
        for (action in Casework.POSTS) {
            assertFalse(action, Regex("saveOrQueue\\(api, \"$action\"").containsMatchIn(all))
            assertFalse(action, source("OfflineEntries.kt").contains("\"$action\""))
            assertFalse(action, source("CachePolicy.kt").contains("\"$action\""))
        }
        assertEquals(setOf("close_sessions", "homework_feedback", "ai_homework_draft", "doc_review_ack", "add_referral", "generate_invoice",
            "portal_request_publish", "portal_requests_close", "ai_quality_rate"), Casework.POSTS)
    }

    @Test fun theWordsAreTheOnesTheOtherAppsUse() {
        assertEquals("Show more closed sessions", CaseworkWords.showMore(CaseworkWords.NOUN_CLOSED))
        assertEquals(listOf("Show more practice updates", "Show more notes", "Show more hours", "Show more history", "Show more service history", "Show more sessions",
            "Show more referrals", "Show more incidents", "Show more device requests"),
            listOf(CaseworkWords.NOUN_PRACTICE, CaseworkWords.NOUN_NOTES, CaseworkWords.NOUN_HOURS, CaseworkWords.NOUN_HISTORY, CaseworkWords.NOUN_SERVICE, CaseworkWords.NOUN_SESSIONS,
                CaseworkWords.NOUN_REFERRALS, CaseworkWords.NOUN_INCIDENTS, CaseworkWords.NOUN_DEVICE_REQUESTS).map { CaseworkWords.showMore(it) })
        assertEquals("30 more shown.", CaseworkWords.added(30)); assertEquals("1 more shown.", CaseworkWords.added(1)); assertEquals("No more to show.", CaseworkWords.added(0))
        assertEquals("Hours logged (200 of 412)", CaseworkWords.counted(CaseworkWords.HOURS_LOGGED, 200, 412)); assertEquals("Hours logged (412)", CaseworkWords.counted(CaseworkWords.HOURS_LOGGED, 412, 412))
        assertEquals("Case notes for this track (50 of 75)", CaseworkWords.counted(CaseworkWords.TRACK_NOTES, 50, 75))
        assertEquals("1 closed session.", CaseworkWords.closedCount(1)); assertEquals("45 closed sessions.", CaseworkWords.closedCount(45))
        assertEquals("Write it now: the case note for Jordan Example, Dec 28, 2026 at 10:00 AM", CaseworkWords.writeNow("Jordan Example", "Dec 28, 2026 at 10:00 AM"))
        assertEquals("Open the track for Jordan Example: Screen reader training", CaseworkWords.openTrack("Jordan Example", "Screen reader training"))
        assertEquals("Open the client record for Jordan Example", CaseworkWords.openClient("Jordan Example"))
        assertEquals("Practice updates: Practice headings", CaseworkWords.practiceFor("Practice headings")); assertEquals("Practice updates", CaseworkWords.practiceFor(""))
        assertEquals("Draft homework from this note: Session 4", CaseworkWords.draftHomework("Session 4"))
        assertEquals("Record why this note is acceptable: Jordan Example, Session 4", CaseworkWords.recordWhy("Jordan Example", "Session 4"))
        assertEquals("Publish a copy to the portal for Jordan Example, Records request", CaseworkWords.publishCopy("Jordan Example", "Records"))
        assertEquals("Earlier versions (2): Session 4", CaseworkWords.versionsButton(2, "Session 4"))
        assertEquals("View signature: Dec 28, 2 hours", CaseworkWords.viewSignature("Dec 28, 2 hours"))
        assertEquals("AI requests (2)", CaseworkWords.aiRequests(2)); assertEquals("AI request #9", CaseworkWords.aiRequestTitle(9))
        // Nobody is called he or she in the app's own sentences.
        val words = source("Casework449.kt").substringAfter("object CaseworkWords")
        assertFalse(Regex("\\b(he|him|his|she|her|hers)\\b", RegexOption.IGNORE_CASE).containsMatchIn(words.lines().filterNot { it.trim().startsWith("*") || it.trim().startsWith("/") }.joinToString("\n")))
    }

    @Test fun theRowsAreOneStopEach() {
        val c = Casework.closedSessions(JSONObject("""{"sessions":[
            {"id":41,"start_at":"2026-12-28 10:00:00","end_at":"2026-12-28 11:00:00","status":"Completed","client_id":12,"client":"Jordan Example","instructor":"Sam Teacher",
             "track_id":7,"track_title":"Screen reader training","location":null,"is_remote":true,"notes":"Bring the display.","checked_in_at":"2026-12-28 09:58:00",
             "client_time":"10:00 AM MST","note_pending":true,"can_write_note":true,"work_log_id":88},
            {"id":40,"status":"Cancelled","client":"Riley Sample","location":"Office","is_remote":false}]}"""))
        assertEquals(listOf("Jordan Example, Completed, Dec 28, 2026 at 10:00 AM to 11:00 AM",
            "client's time 10:00 AM MST, with Sam Teacher, Screen reader training, Remote, checked in at 9:58 AM, Note not written yet", "Session notes: Bring the display."),
            CaseworkWords.closedRow(c.sessions[0], "Dec 28, 2026 at 10:00 AM to 11:00 AM", "9:58 AM"))
        assertEquals(listOf("Riley Sample, Cancelled", "Office"), CaseworkWords.closedRow(c.sessions[1], "", null))
        // The times are the phone's: the start alone for a button's name, the start to the end for the row.
        val zone = java.util.TimeZone.getTimeZone("America/Denver")
        assertEquals("Monday, December 28, 2026, 10:00 AM" to "Monday, December 28, 2026, 10:00 AM to 11:00 AM", org.casemanagement.app.ui.closedWhen("2026-12-28 10:00:00", "2026-12-28 11:00:00", zone, "America/Denver"))
        assertEquals("Monday, December 28, 2026, 11:00 PM to Tuesday, December 29, 2026, 1:00 AM", org.casemanagement.app.ui.closedWhen("2026-12-28 23:00:00", "2026-12-29 01:00:00", zone, "America/Denver").second)
        // The phone's zone, as every time in the app: a site two hours east shows the phone's own clock time.
        assertEquals("Monday, December 28, 2026, 8:00 AM", org.casemanagement.app.ui.closedWhen("2026-12-28 10:00:00", null, zone, "America/New_York").first)
        assertEquals("Monday, December 28, 2026, 10:00 AM", org.casemanagement.app.ui.closedWhen("2026-12-28 10:00:00", null, zone, "America/Denver").second)

        val waiting = PracticeUpdate(31, 4, "Practice headings", 15, "Hard", "Lost my place twice.", "2026-12-29 18:00:00", "15 minutes — Hard", null, null, null)
        assertEquals(listOf("Practice headings, 15 minutes — Hard", "reported Dec 29, 6:00 PM", "Lost my place twice.", "No feedback yet"), CaseworkWords.practiceRow(waiting, "Dec 29, 6:00 PM", null))
        assertEquals("Give feedback on Practice headings, reported Dec 29, 6:00 PM", CaseworkWords.feedbackButton(waiting, "Dec 29, 6:00 PM"))
        val answered = waiting.copy(notes = "", staffFeedback = "Good work.", feedbackAt = "2026-12-30 09:00:00", feedbackBy = "Sam Teacher")
        assertEquals(listOf("Practice headings, 15 minutes — Hard", "reported Dec 29, 6:00 PM", "Feedback: Good work. by Sam Teacher, Dec 30, 9:00 AM"), CaseworkWords.practiceRow(answered, "Dec 29, 6:00 PM", "Dec 30, 9:00 AM"))
        assertEquals("Update feedback on Practice headings, reported Dec 29, 6:00 PM", CaseworkWords.feedbackButton(answered, "Dec 29, 6:00 PM"))

        val q = Casework.aiQuality(JSONObject("""{"requests":[{"id":9,"title":"Structured note","detail":"1,200 characters in, 800 out","rating":null,"comment":""},
            {"id":8,"title":"Letter","detail":"d","rating":"Incorrect","comment":"Wrong date."}],"ratings":["Helpful","Incorrect"]}"""))
        assertEquals(listOf("Structured note", "1,200 characters in, 800 out", "Not rated yet"), CaseworkWords.aiRow(q.requests[0]))
        assertEquals(listOf("Letter", "d", "Rated Incorrect. Feedback: Wrong date."), CaseworkWords.aiRow(q.requests[1]))
        assertEquals("Rate AI request #9", CaseworkWords.rateButton(q.requests[0])); assertEquals("Change the rating of AI request #8", CaseworkWords.rateButton(q.requests[1]))
    }

    @Test fun showMoreAddsEachRowOnceAndSaysHowMany() {
        val m = org.casemanagement.app.ui.MoreRows(listOf(1, 2, 3), PageInfo(7, true)) { it }
        assertEquals(listOf(1, 2, 3), m.rows.toList()); assertEquals(7, m.total); assertTrue(m.more); assertEquals(-1, m.firstNew); assertNull(m.said)
        // A row added on the server meanwhile moved row 3 onto the next page: it is listed once.
        m.add(listOf(3, 4, 5), PageInfo(7, true))
        assertEquals(listOf(1, 2, 3, 4, 5), m.rows.toList()); assertEquals(3, m.firstNew); assertEquals("2 more shown.", m.said); assertTrue(m.more); assertEquals(1, m.adds)
        m.add(listOf(6, 7), PageInfo(7, false))
        assertEquals(5, m.firstNew); assertFalse(m.more); assertEquals("2 more shown.", m.said); assertEquals(7, m.total); assertEquals(2, m.adds)
        // A page with nothing new ends the list even when the server still says more: the button never asks for the same rows again.
        val stuck = org.casemanagement.app.ui.MoreRows(listOf(1, 2), PageInfo(5, true)) { it }
        stuck.add(listOf(1, 2), PageInfo(5, true))
        assertFalse(stuck.more); assertEquals("No more to show.", stuck.said); assertEquals(-1, stuck.firstNew)
        // The count is never below what is listed.
        val grew = org.casemanagement.app.ui.MoreRows(listOf(1), PageInfo(2, true)) { it }
        grew.add(listOf(2, 3), PageInfo(2, false)); assertEquals(3, grew.total)
        // A row the server changed (feedback saved on it) is shown in its place.
        val rows = org.casemanagement.app.ui.MoreRows(listOf(10 to "a", 11 to "b"), PageInfo(2, false)) { it.first }
        rows.replace(11 to "B"); assertEquals(listOf(10 to "a", 11 to "B"), rows.rows.toList())
    }

    @Test fun theSessionNoteSubjectAndTheHoursNote() {
        // The subject goes only with a session note, cut to what the server takes.
        assertEquals("Week 4", Casework.sessionSubject("Worked on headings.", " Week 4 "))
        assertNull(Casework.sessionSubject("", "Week 4")); assertNull(Casework.sessionSubject("  ", "Week 4")); assertNull(Casework.sessionSubject("A note.", "  "))
        assertEquals(255, Casework.sessionSubject("A note.", "x".repeat(300))!!.length)
        val hours = code("ui/ClientsScreen.kt")
        assertTrue(hours.contains("Field(org.casemanagement.app.CaseworkWords.SESSION_SUBJECT, sessionSubject, { sessionSubject = it.take(org.casemanagement.app.Casework.SUBJECT_MAX) }, hint = \"optional\", error = fieldErrors[\"session_subject\"])"))
        assertTrue(hours.indexOf("CaseworkWords.SESSION_SUBJECT") < hours.indexOf("Field(\"Session note\", sessionNote"))
        assertTrue(hours.contains("Casework.sessionSubject(sessionNote, sessionSubject)?.let { payload.put(\"session_subject\", it) }"))
        assertEquals("Session note subject", CaseworkWords.SESSION_SUBJECT)
        // Suggested hours can come with a note (hours are already logged that day): both are said, and the note is shown under the hours.
        val note = "2 hours are already logged on this track for that day. These hours would be added to them."
        assertEquals(" 1.5 hours suggested. $note", SessionUpdateRules.drafted(0, 0, JSONObject().put("hours", "1.5"), note))
        assertEquals(" 1.5 hours suggested.", SessionUpdateRules.drafted(0, 0, JSONObject().put("hours", "1.5"), null))
        assertEquals(" $note", SessionUpdateRules.drafted(0, 0, null, note))
        val ui = code("ui/SessionUpdatesUi.kt")
        assertTrue(ui.substringAfter("if (hours != null) {").substringBefore("} else if (!hoursNote.isNullOrBlank())").contains("if (!hoursNote.isNullOrBlank()) Text(hoursNote)"))
        assertTrue(hours.contains("hoursRows = listOf(row); hoursNote = r.str(\"hours_note\")"))
    }

    @Test fun eachFeatureIsOfferedWhereTheOtherAppsOfferIt() {
        val screens = code("ui/V449Screens.kt")
        // Offered on a 4.49 server only.
        assertEquals("4.49", Casework.SERVER)
        assertTrue(screens.contains("fun caseworkOffered(api: Api): Boolean = serverAtLeast(api.serverVersion, Casework.SERVER)"))
        // 1 and 16: the Schedule screen, under "My sessions only", with the schedule permission.
        val schedule = code("ui/ScheduleScreen.kt")
        assertTrue(schedule.contains("val casework = caseworkOffered(api) && api.can(\"schedule\")"))
        assertTrue(schedule.indexOf("Tick(\"My sessions only\"") < schedule.indexOf("nav.navigate(\"closedSessions\")"))
        assertTrue(schedule.contains("closeChoices.data?.takeIf { it.offered && savedAt == null }"))
        assertTrue(schedule.contains("CloseSeveralDialog(api, c, onDone = { said -> closingSeveral = false; error = null; notice = said; state.reload()"))
        // The question before anything is recorded is the server's, and nothing is sent without it.
        val close = screens.substringAfter("fun CloseSeveralDialog").substringBefore("fun PracticeScreen")
        assertTrue(close.contains("if (asking) Confirm(choices.confirm.ifEmpty"))
        assertEquals(1, Regex("\"close_sessions\"").findAll(close).count())
        assertTrue(close.indexOf("if (asking) Confirm(") < close.indexOf("\"close_sessions\""))
        // 2: the client's homework list.
        val docs = code("ui/DocumentsScreen.kt")
        assertTrue(docs.contains("val practice = nav != null && caseworkOffered(api) && api.can(\"clients\")"))
        assertTrue(docs.contains("nav?.navigate(\"practice/\$clientId/\${h.id}\")")); assertTrue(docs.contains("nav?.navigate(\"practice/\$clientId/0\")"))
        // 3, 8, 9, 10, 14 and 6: the track screen.
        val track = code("ui/TrackScreen.kt")
        assertTrue(track.contains("val canDraftHomework = paged && api.can(\"clients\") && api.aiHas(\"homework_draft\") && t.active"))
        assertTrue(track.contains("AssignHomeworkDialog(api, clientId, onDone = { m -> homeworkDraft = null; notice = m }, onCancel = { homeworkDraft = null }, draft = d, draftTrack = trackId)"))
        assertTrue(track.contains("offsetKey = \"notes_offset\"")); assertTrue(track.contains("if (paged && n.versions > 0)"))
        assertTrue(track.contains("if (paged && l.hasSignature && api.can(\"clients\"))"))
        assertTrue(track.contains("if (paged && api.can(\"clients\")) TrackInvoiceSection("))
        // The sentences that sent people to the website for older rows stay only for an older server.
        assertTrue(track.contains("!paged && t.logsTotal > logs.size -> Text(\"The older entries are on the website's track page.\")"))
        assertTrue(track.contains("if (!paged && total > list.size) Text(\"Showing the latest"))
        // 6: the button and the question are the server's; the invoice is created once, with a key.
        val invoice = screens.substringAfter("fun TrackInvoiceSection").substringBefore("fun NoteVersionsScreen")
        assertTrue(invoice.contains("if (p.canGenerate) SecondaryButton(if (busy) BUSY_WAIT else p.button)"))
        assertTrue(invoice.contains("api.callOnce(\"generate_invoice\", JSONObject().put(\"track_id\", trackId), idem, { idem = it }, \"the invoice\")"))
        // 5: one key for the life of the form.
        assertTrue(screens.contains("api.callOnce(\"add_referral\", Casework.referralBody(name, reason), idem, { idem = it }, \"the referral\")"))
        assertTrue(code("ui/TasksScreen.kt").contains("if (casework && api.can(\"referrals\")) PrimaryButton(org.casemanagement.app.CaseworkWords.ADD_REFERRAL)"))
        // 4 and 7: the documentation review and the client requests.
        val tools = code("ui/MoreTools.kt")
        assertTrue(tools.contains("CaseworkWords.recordWhy(i.optString(\"client_name\"), i.str(\"subject\") ?: \"Case note\")"))
        assertTrue(tools.contains("if (casework && q.optBoolean(\"can_publish\"))"))
        assertTrue(tools.contains("if (casework && org.casemanagement.app.Casework.bulkClosable(list).size > 1)"))
        // A review of a note edited meanwhile keeps what was typed while the note is still listed.
        val review = screens.substringAfter("fun ReviewAckDialog")
        assertTrue(review.contains("if (Casework.reviewStale(e))")); assertTrue(review.contains("list()?.let { onStale(message, it) }"))
        assertTrue(review.contains("Casework.reviewAckBody(noteId, item.optString(\"fingerprint\"), text)"))
        // 13: the AI tools screen's last row; 12 is on Log hours; 11 on the cohort's session rows.
        val ai = code("ui/AiScreens.kt")
        assertTrue(ai.contains("ListRow(listOf(org.casemanagement.app.CaseworkWords.AI_QUALITY, org.casemanagement.app.CaseworkWords.AI_QUALITY_HINT), action = \"open it\", onClick = { nav.navigate(\"aiQuality\") })"))
        assertTrue(code("ui/ProgramsScreens.kt").contains("+ org.casemanagement.app.Casework.attendanceLines(s)"))
        // 14: the signature is decoded in memory and never written to the phone; it closes when the app locks.
        val signature = screens.substringAfter("fun SignatureDialog").substringBefore("fun AddReferralDialog")
        assertTrue(signature.contains("BitmapFactory.decodeByteArray(s.image, 0, s.image.size)")); assertTrue(signature.contains("contentDescription = s.alt.ifBlank { s.text }"))
        assertTrue(signature.contains("LaunchedEffect(locked) { if (locked) onClose() }"))
        for (never in listOf("java.io.File", "openFileOutput", "FileOutputStream", "cacheDir", "filesDir", "cachedCall", "Log.", "println(", "api.store", "SharedPreferences"))
            assertFalse(never, screens.contains(never))
        assertFalse(source("CachePolicy.kt").contains("work_log_signature"))
        // The routes.
        val root = code("ui/RootScreen.kt")
        for (route in listOf("composable(\"closedSessions\")", "composable(\"practice/{clientId}/{homeworkId}\")", "composable(\"noteVersions/{id}\")", "composable(\"aiQuality\")"))
            assertTrue(route, root.contains(route))
        // An AI draft's warning is shown and said with it.
        assertTrue(ai.contains("Announce(listOfNotNull(\"Result ready.\", warning).joinToString(\" \"), key = text)"))
        for (file in listOf("ui/V437Screens.kt", "ui/ActionCenter.kt", "ui/AtServicesScreen.kt", "ui/DocumentsScreen.kt"))
            assertTrue(file, code(file).contains("org.casemanagement.app.Casework.warning("))
    }
}
