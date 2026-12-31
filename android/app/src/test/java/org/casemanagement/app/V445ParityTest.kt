package org.casemanagement.app

import org.casemanagement.app.ui.*
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.io.File

/** 4.45.0, the clients-and-tracks parity work: unsent text kept on the phone, photos, consent, hours, tracks, homework, signing. Made-up names only. */
class V445ParityTest {
    private val day = 24L * 60 * 60 * 1000
    private fun src(name: String): String {
        val f = listOf(File("src/main/java/org/casemanagement/app/$name"), File("app/src/main/java/org/casemanagement/app/$name")).first { it.exists() }
        return f.readText()
    }

    /* ---------- unsent text ---------- */

    @Test fun draftsAreKeptPerAccountUnderTheCacheRules() {
        assertEquals("cache.7.draft.note-12", DraftStore.storeKey(7, "note-12"))
        assertEquals("cache.7.draft.a_b_c", DraftStore.storeKey(7, "a/b c"))
        assertNull(DraftStore.storeKey(0, "note-12")); assertNull(DraftStore.storeKey(7, ""))
        // Removed with every kept list at sign-out, a wipe and a change of server (the cache. prefix), and never counted as a client record.
        assertTrue(DraftStore.storeKey(7, "note-12")!!.startsWith("cache."))
        assertFalse(CachePolicy.isClientRecord(DraftStore.storeKey(7, "note-12")!!))
        assertEquals(CachePolicy.MAX_AGE_MS, DraftStore.MAX_AGE_MS)
    }

    @Test fun draftsLastFourteenDaysAndNeedTypedText() {
        val now = 1_800_000_000_000L
        assertNull(DraftStore.encode(mapOf("body" to "  ", "subject" to ""), now))
        val kept = DraftStore.encode(mapOf("body" to "Practised the screen reader with Robin Sample.", "subject" to ""), now)!!
        assertEquals("Practised the screen reader with Robin Sample.", DraftStore.decode(kept, now + 13 * day)!!["body"])
        assertNull(DraftStore.decode(kept, now + 14 * day + 1))
        assertNull(DraftStore.decode(kept, now - 2 * day))
        assertNull(DraftStore.decode("not json", now)); assertNull(DraftStore.decode("", now))
        // The start-up prune reads the same top-level savedAt.
        assertEquals(now, JSONObject(kept).getLong("savedAt"))
        assertEquals(setOf("cache.7.draft.note-12"), CachePolicy.toDrop(mapOf("cache.7.draft.note-12" to now), now + 15 * day))
    }

    @Test fun draftsStayOutOfBackupsAndLeaveWithTheAccount() {
        val drafts = src("ui/Drafts.kt")
        // Round 2: through Api.drafts, which is the encrypted store behind the signed-in-account rule (KeptWrites).
        assertTrue(drafts.contains("api.drafts")); assertFalse(drafts.contains("api.store"))
        assertTrue(src("Api.kt").contains("override fun write(owner: Int, key: String, value: String): Boolean = store.putKept(owner, key, value)"))
        assertFalse(drafts.contains("getSharedPreferences")); assertFalse(drafts.contains("File("))
        assertTrue(src("Api.kt").contains("removePrefix(\"cache.\")"))
    }

    @Test fun noteDrafts() {
        assertEquals("note-4", noteDraftKey(4, 0, 0, 0)); assertEquals("note-4-session-9", noteDraftKey(4, 9, 0, 0))
        assertEquals("note-4-addendum-3", noteDraftKey(4, 0, 0, 3)); assertEquals("", noteDraftKey(4, 0, 8, 0))
        // A subject the form filled in itself keeps no draft.
        val auto = noteDraftFields("Session on Oct 3", "Session on Oct 3", "", listOf("", "", "", ""), "Training", "narrative", null)
        assertNull(DraftStore.encode(auto, 1L)); assertFalse(noteDraftTyped(auto))
        val typed = noteDraftFields("Session on Oct 3", "Session on Oct 3", "Robin used the braille display.", listOf("a"), "Training", "soap", "rec-1")
        assertEquals("Training", typed["note_type"]); assertEquals("soap", typed["note_format"]); assertEquals("a", typed["sec1"]); assertEquals("", typed["sec4"])
        assertEquals("rec-1", typed["recording_id"]); assertTrue(noteDraftTyped(typed))
    }

    /* ---------- photos ---------- */

    @Test fun photos() {
        assertEquals("photo_20261003_140509.jpg", photoFileName(java.util.GregorianCalendar(2026, 9, 3, 14, 5, 9).time))
        assertEquals("photo_20261003_140509.jpg attached. Ready to upload.", attachedWords("photo_20261003_140509.jpg"))
        assertEquals("Take a photo (scan)", TAKE_PHOTO_SCAN_LABEL); assertEquals("Choose from photo library", PHOTO_LIBRARY_LABEL)
        // The phone's camera app takes the photo; a taken photo is removed once sent or cancelled.
        // 4.49.1: the app has the camera permission now (the label scanner), so Android opens the camera app only once
        // it is allowed: "Take a photo" asks for it then, and a refusal is said in words (V4491Test).
        val pick = src("ui/PhotoPick.kt")
        assertTrue(pick.contains("TakePicture")); assertTrue(pick.contains("if (cameraAllowed(context)) open()"))
        val upload = src("ui/SignatureAndUpload.kt")
        assertTrue(upload.contains("rememberPhotoSource(")); assertTrue(Regex("deleteTakenPhotos?\\(api").findAll(upload).count() >= 3)
    }

    /* ---------- the client record ---------- */

    @Test fun guardianConsent() {
        assertEquals("No guardian consent on file.", consentSummary(null))
        assertEquals("No guardian consent on file.", consentSummary(JSONObject().put("state", "None")))
        val signed = JSONObject().put("state", "Signed").put("signed_name", "Morgan Sample").put("signed_at", "2026-10-03 09:00:00").put("expires", "2027-10-03")
        assertEquals("Signed by Morgan Sample on October 3, 2026, valid until October 3, 2027", consentSummary(signed))
        assertEquals("Signed by Morgan Sample on October 3, 2026, valid until October 3, 2027. Requested November 1, 2026, awaiting signature", consentSummary(signed.put("pending_sent_at", "2026-11-01")))
        assertTrue(consentCanRequest(JSONObject())); assertFalse(consentCanRequest(JSONObject().put("can_request", false))); assertFalse(consentCanRequest(null))
        assertEquals("Resend consent request", consentFormTitle(JSONObject().put("request_label", "Resend consent request")))
        assertEquals("consent-5", consentDraftKey(5))
        assertEquals("guardian_name", consentFormCheck(" ", "m@example.com")!!.first); assertEquals("guardian_email", consentFormCheck("Morgan Sample", "m.example.com")!!.first)
        assertNull(consentFormCheck("Morgan Sample", "m@example.com"))
        assertEquals("Email the consent form to m@example.com? Any earlier unsigned consent link stops working.", consentSendQuestion(" m@example.com "))
    }

    @Test fun contactLinksAndTheFlaggedNote() {
        assertEquals("geo:0,0?q=12%20Example%20Road%2C%20Testville", mapsLink(" 12 Example Road, Testville ")); assertNull(mapsLink(" "))
        assertEquals("tel:+15555550100", telLink("+1 (555) 555-0100")); assertNull(telLink("none")); assertNull(telLink(null))
        NoteFocus.open(4, 31, 1_000)
        assertEquals(0, NoteFocus.take(5, 2_000))
        assertEquals(31, NoteFocus.take(4, 2_000)); assertEquals(0, NoteFocus.take(4, 2_500))
        NoteFocus.open(4, 31, 1_000); assertEquals(0, NoteFocus.take(4, 20_000))
    }

    @Test fun staffListAndSmallDisplays() {
        assertEquals("Could not load the staff list, so an instructor can't be chosen. No connection.", staffListError("No connection."))
        assertEquals(listOf("0" to "Unassigned", "3" to "Jordan Example"), assignedChoices(listOf(3 to "Jordan Example"), 3))
        assertEquals(listOf("0" to "Unassigned", "9" to "The instructor now assigned"), assignedChoices(emptyList(), 9))
        assertEquals("October 3, 2026: Intake completed", timelineLine("2026-10-03", "Intake completed")); assertEquals("Intake completed", timelineLine("", "Intake completed"))
        assertNull(summaryPreview("  ")); assertEquals("Uses a screen reader daily.", summaryPreview("Uses a screen\n reader daily."))
        assertEquals(161, summaryPreview("x".repeat(400))!!.length)
        assertEquals("3 of 12 skills mastered", masteredHeading(3, 12))
        assertEquals("Typing, last rated October 3, 2026, changed", skillLabel("Typing", "2026-10-03 10:00:00", true)); assertEquals("Typing", skillLabel("Typing", null, false))
        assertEquals("1 skill level is not saved yet.", unsavedLevelsTitle(1)); assertEquals("2 skill levels are not saved yet.", unsavedLevelsTitle(2))
    }

    /* ---------- hours and expenses ---------- */

    @Test fun logItAnyway() {
        assertEquals("These hours go past the authorization.", authorizationIssue("These hours go past the authorization. Log it on the website to confirm."))
        // A server from 3.0.34 refuses until the amendment is recorded: no tick is offered for that.
        assertNull(authorizationIssue("These hours go past the authorization. Record the amendment on Edit track / authorization first; nothing was saved."))
        assertNull(authorizationIssue(null))
        assertFalse(withAuthorizationAck(JSONObject(), "problem", false).has("authorization_ack"))
        assertFalse(withAuthorizationAck(JSONObject(), null, true).has("authorization_ack"))
        assertTrue(withAuthorizationAck(JSONObject(), "problem", true).getBoolean("authorization_ack"))
        assertTrue(logAnywayHelp("Past the end date.", "these hours", "Log hours").startsWith("Past the end date. To log these hours anyway"))
        val hours = src("ui/ClientsScreen.kt"); val track = src("ui/TrackScreen.kt")
        assertTrue(hours.contains("withAuthorizationAck(")); assertTrue(track.contains("withAuthorizationAck("))
    }

    @Test fun hoursFromAnywhere() {
        val tracks = listOf(1 to 4, 2 to 5, 3 to 4)
        assertEquals(tracks, shownTracks(tracks, 0) { it.second })
        assertEquals(listOf(1 to 4, 3 to 4), shownTracks(tracks, 4) { it.second })
        assertEquals(emptyList<Pair<Int, Int>>(), shownTracks(tracks, 8) { it.second })
        assertEquals("hours-6", hoursDraftKey(6))
        // Hours, date and choices alone are not a draft; with typed text they travel with it.
        val untouched = hoursDraftFields("", "", "", "1.5", "2026-10-03", "Training", "A", "0")
        assertNull(DraftStore.encode(untouched, 1L)); assertFalse(hoursDraftUsable(untouched))
        val typed = hoursDraftFields("Keyboard practice", "", "", "1.5", "2026-10-03", "Training", "A", "0")
        assertEquals("1.5", typed["hours"]); assertEquals("", typed["goal_id"]); assertTrue(hoursDraftUsable(typed))
        assertEquals("2026-10-03", restoredHoursDate("2026-10-03", "2026-12-08")); assertNull(restoredHoursDate("2026-12-09", "2026-12-08"))
        assertNull(restoredHoursDate("1999-12-31", "2026-12-08")); assertNull(restoredHoursDate("2026-02-30", "2026-12-08")); assertNull(restoredHoursDate(null))
        assertEquals(Triple(1.5, 0.0, emptyMap<String, String>()), correctLogCheck("1.5", ""))
        // 4.49.0: a comma only groups thousands: "1,000" miles is 1000, and "1,5" hours is refused in the one sentence.
        assertEquals(Triple(null, 1000.0, mapOf("hours" to "Hours: enter 0 to 24 hours in digits, like 1.5 or 2.75. Use a period for the decimal point.")), correctLogCheck("25", "1,000"))
        assertEquals(mapOf("hours" to "Hours: Use a period for decimals, for example 12.50.", "miles" to "Miles: Use a period for decimals, for example 12.50."), correctLogCheck("1,5", "12,5").third)
    }

    /* ---------- tracks ---------- */

    @Test fun trackGoalsAndNumbers() {
        assertEquals("Rate: $85.00 per hour", rateLine(85.0))
        assertEquals("Mark “Goal 1 of 2: Type 30 words a minute” achieved? Its progress is recorded as 100%.", goalStatusQuestion(shortGoal(1, 2, "Type 30 words a minute"), "In Progress", "Achieved", 40))
        assertTrue(goalStatusQuestion("G", "In Progress", "Not Started", 40).contains("from 40% to 0%"))
        assertTrue(goalStatusQuestion("G", "Achieved", "In Progress", 100).startsWith("Reopen"))
        assertTrue(goalStatusOpensProgress("Achieved", "In Progress")); assertFalse(goalStatusOpensProgress("Not Started", "In Progress"))
        assertEquals("{\"id\":7,\"status\":\"Achieved\"}", goalStatusBody(7, "Achieved").toString()); assertEquals("Goal marked achieved.", goalStatusSaved("Achieved"))
        assertTrue(shortGoal(1, 1, "x".repeat(80)).endsWith("…"))
        assertEquals(mapOf("authorized_hours" to "Authorized hours: Use a period for decimals, for example 12.50.", "hourly_rate" to "Hourly billing rate: Use a period for decimals, for example 12.50.", "authorized_amount" to "Authorized dollar amount: Use a period for decimals, for example 12.50.", "mileage_rate" to "Mileage rate: Use a period for decimals, for example 12.50."),
            trackNumbers("12,5", "85,5", "4500,5", "0,65").second)
        assertEquals("1000", trackNumbers("1,000", "", "", "").first["authorized_hours"])
        val (ok, bad) = trackNumbers("40", "$1,250.00", "4500.5", "0.655")
        assertTrue(bad.isEmpty()); assertEquals("1250.00", ok["hourly_rate"]); assertEquals("4500.5", ok["authorized_amount"]); assertEquals("0.655", ok["mileage_rate"])
        assertEquals(setOf("authorized_hours", "hourly_rate", "authorized_amount", "mileage_rate"), trackNumbers("forty", "-5", "1e3", "0.6555").second.keys)
        assertEquals("", numberText(" ", 5, 2)); assertNull(numberText("1,2,3", 5, 2))
    }

    @Test fun trackDrafts() {
        assertEquals("track-edit-6", trackDraftKey(6, 4)); assertEquals("track-new-4", trackDraftKey(0, 4))
        val name = TRACK_FIELD_NAMES.keys.first()
        val opened = mapOf(name to "old")
        assertTrue(trackDraftFields(opened, opened, "").isEmpty())
        val draft = trackDraftFields(mapOf(name to "new"), opened, "Rate rose")
        assertEquals("new", draft[name]); assertEquals("old", draft["was.$name"]); assertEquals("Rate rose", draft["amendment_reason"])
        // Opened again unchanged: put back, nothing to check.
        val (same, none) = trackDraftRestore(draft, opened)
        assertEquals("new", same[name]); assertTrue(none.isEmpty()); assertEquals(TRACK_RESTORED, trackRestoredMessage(none))
        // Someone else changed it since: put back, and the field is named.
        val (_, moved) = trackDraftRestore(draft, mapOf(name to "theirs"))
        assertEquals(listOf(TRACK_FIELD_NAMES[name]), moved); assertTrue(trackRestoredMessage(moved).contains("Someone else has changed"))
        assertEquals("a, b and c", wordsList(listOf("a", "b", "c"))); assertEquals("a and b", wordsList(listOf("a", "b")))
    }

    /* ---------- homework, letters, signing ---------- */

    @Test fun homework() {
        val b = homeworkDraftBody("instructions", "6", "Practice", "", "Make it shorter", 0)
        assertEquals("homework", b.getString("kind")); assertEquals("instructions", b.getString("field")); assertEquals(0, b.getInt("id"))
        assertEquals("6", b.getJSONObject("values").getString("track_id")); assertEquals("Practice", b.getJSONObject("values").getString("title"))
        assertEquals("Make it shorter", b.getString("instruction"))
        assertEquals("Title", homeworkDraftTarget("title"))
        // Restore gives back the person's own text: kept on the first draft and after a correction by hand.
        assertTrue(homeworkDraftKeeps(null, null, "mine")); assertFalse(homeworkDraftKeeps("mine", "draft", "draft")); assertTrue(homeworkDraftKeeps("mine", "draft", "draft, corrected"))
        assertEquals("Client reported done October 8, 2026", clientReportText("Assigned", "2026-10-08 12:00:00")); assertNull(clientReportText("Completed", "2026-10-08")); assertNull(clientReportText("Assigned", null))
        assertEquals("edit it", homeworkRowAction(true, false)); assertEquals("complete it or edit it", homeworkRowAction(true, true)); assertEquals("mark it completed", homeworkRowAction(false, true))
        HomeworkTracks.note(JSONObject().put("homework", JSONArray().put(JSONObject().put("id", 901).put("track_id", 6))))
        assertEquals("6", HomeworkTracks.of(901)); assertEquals("", HomeworkTracks.of(902))
        // Both forms offer the draft (owner rule: an AI draft on every staff-written report, edited by staff before it goes).
        assertEquals(3, Regex("HomeworkAiDraft\\(").findAll(src("ui/DocumentsScreen.kt")).count())
    }

    @Test fun lettersAndSigning() {
        val doc = letterBody(3, "doc", " Welcome ", "Dear Robin,", "en", true, "welcome")
        assertEquals("welcome", doc.getString("key")); assertTrue(doc.getBoolean("to_portal"))
        assertFalse(letterBody(3, "note", "Welcome", "Dear Robin,", "en", true, "welcome").getBoolean("to_portal"))
        assertEquals("Copy letter", COPY_LETTER_LABEL)
        assertEquals("Email the release to r@example.com to sign?", releaseEmailQuestion(" r@example.com "))
        assertEquals("Stop without signing? The document stays ready to sign later.", stopSigningQuestion(false, true))
        assertEquals("¿Salir sin firmar? El documento se retira y ya no se puede firmar.", stopSigningQuestion(true, false))
        assertNotNull(signerLine("Robin Sample", "r@example.com", "2026-10-03 09:00:00", "2026-10-04 10:30:00", "Robin Sample"))
        val line = signerLine("Robin Sample", "r@example.com", "2026-10-03 09:00:00", "2026-10-04 10:30:00", "Robin Sample")
        assertTrue(line.startsWith("Signer: Robin Sample, r@example.com. Sent ")); assertTrue(line.contains(". Signed ")); assertTrue(line.endsWith(" as Robin Sample"))
        assertEquals("Signer: Robin Sample", signerLine("Robin Sample", null, null, null, null))
        val sign = src("ui/SignaturesScreen.kt")
        assertTrue(sign.contains("releaseEmailQuestion(email)")); assertTrue(sign.contains("w.stopQuestion(prepared)"))
    }

    /** Forms that could lose typed work ask before Back discards it. */
    @Test fun formsAskBeforeDiscarding() {
        val a = src("ui/AssessmentScreens.kt")
        assertTrue(a.contains("FormScreen(\"this assessment\")")); assertTrue(a.contains("FormScreen(\"the skill levels you changed\")")); assertTrue(a.contains("unsavedLevelsTitle("))
        assertTrue(src("ui/TrackScreen.kt").contains("FormScreen(\"this report\")"))
        assertTrue(src("ui/SignaturesScreen.kt").contains("FormScreen(\"this release request\")"))
    }
}
