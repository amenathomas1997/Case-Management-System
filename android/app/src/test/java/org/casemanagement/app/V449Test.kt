package org.casemanagement.app

import org.casemanagement.app.ui.CLIENT_STATE_NEEDED
import org.casemanagement.app.ui.COMPLETED_OFFLINE
import org.casemanagement.app.ui.COMPLETION_REFUSED
import org.casemanagement.app.ui.DRAFT_DRAFTED_RECORDING
import org.casemanagement.app.ui.DRAFT_GOALS
import org.casemanagement.app.ui.DRAFT_HOURS
import org.casemanagement.app.ui.DRAFT_HOURS_NOTE
import org.casemanagement.app.ui.DRAFT_HOURS_TRACK_ASKED
import org.casemanagement.app.ui.DRAFT_TASKS
import org.casemanagement.app.ui.DRAFT_TRACK
import org.casemanagement.app.ui.PASSWORD_SIGNS_OUT
import org.casemanagement.app.ui.QUEUED_OUTCOME_HIDES
import org.casemanagement.app.ui.amountFormatMessage
import org.casemanagement.app.ui.atMoney
import org.casemanagement.app.ui.authSoonCut
import org.casemanagement.app.ui.authSoonHeading
import org.casemanagement.app.ui.authSoonNone
import org.casemanagement.app.ui.commaProblem
import org.casemanagement.app.ui.correctLogCheck
import org.casemanagement.app.ui.dayText
import org.casemanagement.app.ui.groupCompleteBody
import org.casemanagement.app.ui.groupConfirmText
import org.casemanagement.app.ui.groupHoursRule
import org.casemanagement.app.ui.hoursRule
import org.casemanagement.app.ui.moneyInput
import org.casemanagement.app.ui.noteDraftHoursApply
import org.casemanagement.app.ui.noteDraftRows
import org.casemanagement.app.ui.noteDraftTrackUsable
import org.casemanagement.app.ui.noteDraftWithUpdates
import org.casemanagement.app.ui.noteUpdatesRestored
import org.casemanagement.app.ui.number
import org.casemanagement.app.ui.numberText
import org.casemanagement.app.ui.offerTimeText
import org.casemanagement.app.ui.phoneDateTime
import org.casemanagement.app.ui.phoneDay
import org.casemanagement.app.ui.phoneToday
import org.casemanagement.app.ui.plainNumber
import org.casemanagement.app.ui.queuedSessionOutcomes
import org.casemanagement.app.ui.sessionCompletedMessage
import org.casemanagement.app.ui.siteDateLines
import org.casemanagement.app.ui.siteDateTime
import org.casemanagement.app.ui.timeText
import org.casemanagement.app.ui.whenText
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.io.File
import java.util.TimeZone

/** 4.49.0: the findings of the 2026-12-31 audit fixed in the Android app, as the iPhone and Mac apps (same rules, same words). */
class V449Test {
    private val app = File("src/main/java/org/casemanagement/app")
    private fun code(name: String) = File(app, name).readText().replace(Regex("/\\*[\\s\\S]*?\\*/"), "").lines().joinToString("\n") { it.substringBefore("//") }
    private fun raw(name: String) = File(app, name).readText()

    private val site = "America/Chicago"
    private val chicago = TimeZone.getTimeZone("America/Chicago")
    private val newYork = TimeZone.getTimeZone("America/New_York")
    private val comma = "Use a period for decimals, for example 12.50."

    /* ---------- 1: a reply that is not the server's is never a save ---------- */

    @Test fun aReplyThatCannotBeReadIsNotASave() {
        assertEquals("Unexpected response from the server. Nothing was saved. Try again.", Api.UNEXPECTED_REPLY)
        val api = code("Api.kt")
        assertTrue(api.contains("catch (e: Exception) { JSONObject().put(UNREADABLE, true) }"))
        assertTrue(api.contains("if (status in 200..299 && json.optBoolean(UNREADABLE)) throw ApiException(UNEXPECTED_REPLY, status, reply = JSONObject())"))
        // The offline queue keeps the entry, and the signing loop stops.
        assertTrue(api.contains("status in 200..299 && json.optBoolean(UNREADABLE) -> {"))
        assertTrue(api.contains("could not sync yet and is still saved on this phone. \$UNEXPECTED_REPLY"))
        assertTrue(api.contains("status >= 500 || status == 429 || json.optBoolean(UNREADABLE) -> break"))
        // The save may have happened all the same, so its retry key is kept: sending it again saves it once.
        val unread = ApiException(Api.UNEXPECTED_REPLY, 200)
        assertTrue(unreadableSuccess(unread)); assertTrue(outcomeUnknown(unread))
        assertFalse(unreadableSuccess(ApiException("Something else.", 200))); assertFalse(unreadableSuccess(ApiException(Api.UNEXPECTED_REPLY, 500)))
        assertFalse(outcomeUnknown(ApiException("Refused.", 422))); assertTrue(outcomeUnknown(ApiException("No signal.", network = true)))
        assertEquals(2, Regex("unreadableSuccess\\(e\\)").findAll(code("ui/SignaturesScreen.kt")).count())
    }

    /* ---------- 2: every sign-out names the recordings it deletes ---------- */

    @Test fun signingOutSaysTheRecordingsGo() {
        assertNull(RecordingRules.signOutWarning(0, 0))
        assertEquals("The 1 session recording on this phone is deleted too.", RecordingRules.signOutWarning(1, 0))
        assertEquals("The 4 session recordings on this phone are deleted too.", RecordingRules.signOutWarning(4, 0))
        assertEquals("The 1 session recording on this phone is deleted too, and its note is not saved yet. Write its note first if you need it.", RecordingRules.signOutWarning(1, 1))
        assertEquals("The 2 session recordings on this phone are deleted too, and 1 of them has no saved note yet. Write its note first if you need it.", RecordingRules.signOutWarning(2, 1))
        assertEquals("The 3 session recordings on this phone are deleted too, and 2 of them have no saved note yet. Write their notes first if you need them.", RecordingRules.signOutWarning(3, 2))
        assertEquals("Changing your password signs you out on this phone.", PASSWORD_SIGNS_OUT)
        // Sign out, Sign out everywhere and the password change (My account), the lock screen's Sign out, Sign in
        // as someone else, and the phone handed over with no screen lock.
        val account = code("ui/MoreScreen.kt")
        assertTrue(account.contains("val recordingsGo = recordingsSignOutWarning(api)")); assertTrue(account.contains("recordingsGo?.let { \"\$PASSWORD_SIGNS_OUT \$it\" }"))
        assertEquals(2, Regex("recordingsSignOutWarning\\(api\\)").findAll(account).count()); assertTrue(Regex("recordingsGo\\b").findAll(account).count() >= 3)
        assertTrue(code("ui/RootScreen.kt").contains("Confirm(\"Sign out?\", listOfNotNull(api.unsentSignaturesWarning, recordingsGo,"))
        assertTrue(code("ui/LoginScreen.kt").contains("\"Documents prepared to sign on this phone are removed.\", recordingsGo).joinToString(\" \")"))
        assertTrue(code("ui/SignaturesScreen.kt").contains("recordingsSignOutWarning(api)).joinToString(\" \")"))
    }

    /* ---------- 3, 4: what the server adds to a save is said ---------- */

    @Test fun theServersNotesAboutASaveAreSaid() {
        assertTrue(code("ui/ClientEditScreen.kt").contains("r.str(\"sms_note\")"))
        assertEquals("The hours were not logged.", QueueRules.replyWarning(JSONObject().put("ok", true).put("warning", " The hours were not logged. ")))
        assertEquals("Saved without the session. The hours were not logged.",
            QueueRules.replyWarning(JSONObject().put("warning", "Saved without the session.").put("hours_error", "The hours were not logged.")))
        assertEquals("Same.", QueueRules.replyWarning(JSONObject().put("warning", "Same.").put("hours_error", "Same.")))
        assertNull(QueueRules.replyWarning(JSONObject().put("ok", true))); assertNull(QueueRules.replyWarning(JSONObject().put("warning", "  ")))
        assertTrue(code("Api.kt").contains("QueueRules.replyWarning(json)?.let { warned.add("))
        assertTrue(code("Api.kt").contains("syncNotice = (listOfNotNull(problem) + warned).joinToString(\" \").ifEmpty { null }"))
    }

    /* ---------- 5: a session completed with no signal shows it, and is not offered again ---------- */

    @Test fun aKeptCompletionShowsOnTheSchedule() {
        fun item(action: String, body: String, refused: Boolean = false) =
            JSONObject().put("id", "q").put("action", action).put("body", body).put("label", "x").apply { if (refused) put("lastError", "Refused.") }
        val found = queuedSessionOutcomes(listOf(
            item("complete_session", """{"session_id":5,"outcome":"Completed"}"""), item("complete_session", """{"session_id":8}""", refused = true),
            item("log_hours", """{"session_id":9}"""), item("complete_session", "not json"), item("complete_session", """{"session_id":0}""")))
        assertEquals(mapOf(5 to COMPLETED_OFFLINE, 8 to COMPLETION_REFUSED), found)
        assertEquals("Completed offline — will sync when connected", COMPLETED_OFFLINE)
        assertEquals("The completion saved on this phone was not accepted by the server. Open Offline entries to read why. Discard it there to complete the session again.", COMPLETION_REFUSED)
        assertTrue(QUEUED_OUTCOME_HIDES.containsAll(listOf("complete", "no_show", "cancel", "move")))
        assertTrue(code("ui/ScheduleScreen.kt").contains("queuedSessionOutcomes("))
    }

    /* ---------- 6: what the session also changes is kept with the note's draft ---------- */

    @Test fun goalProgressTasksAndHoursAreKeptWithTheNoteDraft() {
        val goals = listOf(JSONObject().put("goal_id", 7).put("progress_pct", "60").put("on", true))
        val hours = listOf(JSONObject().put("hours", "1.5").put("description", "Practised headings."))
        val typed = mapOf("body" to "Typed so far", "recording_id" to "rec-1")
        val kept = noteDraftWithUpdates(typed, goals, emptyList(), hours, "From the recording's length.", 3, true, 3)
        assertEquals(7, noteDraftRows(kept, DRAFT_GOALS).single().optInt("goal_id")); assertEquals("60", noteDraftRows(kept, DRAFT_GOALS).single().optString("progress_pct"))
        assertTrue(noteDraftRows(kept, DRAFT_TASKS).isEmpty()); assertEquals("1.5", noteDraftRows(kept, DRAFT_HOURS).single().optString("hours"))
        assertEquals("From the recording's length.", kept[DRAFT_HOURS_NOTE]); assertEquals("3", kept[DRAFT_TRACK])
        assertEquals("1", kept[DRAFT_DRAFTED_RECORDING]); assertEquals("3", kept[DRAFT_HOURS_TRACK_ASKED]); assertEquals("Typed so far", kept["body"])
        // Nothing typed, or no rows: the draft is as it was (rows alone are never a draft).
        val untyped = mapOf("subject" to " ")
        assertEquals(untyped, noteDraftWithUpdates(untyped, goals, emptyList(), hours, null, 3, true, 3))
        assertEquals(typed, noteDraftWithUpdates(typed, emptyList(), emptyList(), emptyList(), null, 3, false, 0))
        // The hours belong to the recording the draft names.
        assertTrue(noteDraftHoursApply(kept, null)); assertTrue(noteDraftHoursApply(kept, "rec-1")); assertFalse(noteDraftHoursApply(kept, "rec-2"))
        assertFalse(noteDraftHoursApply(mapOf("body" to "x"), null))
        assertEquals("Also restored: goal progress.", noteUpdatesRestored(1, 0, false))
        assertEquals("Also restored: follow-up tasks.", noteUpdatesRestored(0, 2, false))
        assertEquals("Also restored: goal progress and suggested hours.", noteUpdatesRestored(2, 0, true))
        assertEquals("Also restored: goal progress, follow-up tasks and suggested hours.", noteUpdatesRestored(1, 1, true))
        assertNull(noteUpdatesRestored(0, 0, false))
        // The track kept with the draft comes back only while the client's tracks still offer it.
        assertTrue(noteDraftTrackUsable(3, listOf(2, 3))); assertFalse(noteDraftTrackUsable(3, listOf(2))); assertFalse(noteDraftTrackUsable(0, listOf(0)))
        assertTrue(code("ui/ClientsScreen.kt").contains("if (trackFromDraft && !noteDraftTrackUsable(noteTrack, active.map { it.optInt(\"id\") })) noteTrack = 0"))
        // Log hours: the hours box is empty again after an entry is logged or kept to send later.
        assertTrue(code("ui/ClientsScreen.kt").contains("hours = \"\"; description = \"\"; miles = \"\"; sessionNote = \"\"; signature.clear(); signedName = \"\""))
        assertTrue(code("ui/ClientsScreen.kt").contains("noteDraftWithUpdates("))
    }

    /* ---------- 9: a session's time is this phone's, and the site's on the server ---------- */

    @Test fun timesAreShownInThePhonesZoneAndSentInTheSites() {
        // In the site's own zone nothing moves.
        assertEquals("Tuesday, October 20, 2:30 PM", whenText("2026-10-20 14:30:00", chicago, site))
        assertEquals("2026-10-20" to "14:30", siteDateTime("2026-10-20", "14:30", chicago, site))
        assertEquals("2026-10-20" to "14:30", phoneDateTime("2026-10-20 14:30:00", chicago, site))
        // An hour east: shown an hour later, and what is typed is sent an hour earlier.
        assertEquals("Tuesday, October 20, 3:30 PM", whenText("2026-10-20 14:30:00", newYork, site))
        assertEquals("3:30 PM", timeText("2026-10-20 14:30:00", newYork, site))
        assertEquals("2026-10-21" to "00:30", phoneDateTime("2026-10-20 23:30:00", newYork, site))
        assertEquals("2026-10-21", phoneDay("2026-10-20 23:30:00", newYork, site)); assertEquals("2026-10-20", phoneDay("2026-10-20 23:30:00", chicago, site))
        assertEquals("2026-10-20" to "23:30", siteDateTime("2026-10-21", "00:30", newYork, site))
        assertEquals("2026-10-20" to "13:30", siteDateTime("2026-10-20", "14:30", newYork, site))
        // What is typed comes back as typed.
        val sent = siteDateTime("2027-03-14", "09:15", TimeZone.getTimeZone("Pacific/Honolulu"), site)!!
        assertEquals("2027-03-14" to "09:15", phoneDateTime("${sent.first} ${sent.second}:00", TimeZone.getTimeZone("Pacific/Honolulu"), site))
        // A date alone is a calendar day, never moved.
        assertEquals("Tuesday, October 20, 2026", dayText("2026-10-20", newYork, site)); assertEquals("2026-10-20", phoneDay("2026-10-20", newYork, site))
        assertNull(phoneDateTime("2026-10-20", newYork, site)); assertNull(phoneDateTime(null, newYork, site))
        assertEquals("", timeText("soon", newYork, site)); assertEquals("soon", whenText("soon", newYork, site))
        // Not a real date or time: nothing is sent.
        for ((d, t) in listOf("2026-02-30" to "10:00", "2026-10-21" to "24:00", "2026-10-21" to "9:00", "10/21/2026" to "09:00", "" to "09:00"))
            assertNull("$d $t", siteDateTime(d, t, newYork, site))
        assertEquals(listOf("2026-11-03", "2026-11-03 13:30", "not a date 14:30"), siteDateLines(listOf("2026-11-03", "2026-11-03 14:30", "not a date 14:30"), newYork, site))
        assertEquals("2026-11-20 13:30", offerTimeText("2026-11-20 14:30", newYork, site)); assertEquals("2026-11-20 14:30", offerTimeText("2026-11-20 2:30 PM", chicago, site))
        assertNull(offerTimeText("2026-11-20", newYork, site))
        assertEquals("2027-01-15", phoneToday(newYork, 1_800_000_000_000L)); assertEquals("2027-01-14", phoneToday(TimeZone.getTimeZone("Pacific/Honolulu"), 1_800_000_000_000L))
        // The forms send the site's date and time.
        assertEquals(2, Regex("siteDateTime\\(date, it\\)").findAll(code("ui/NewSessionScreen.kt")).count())
        assertTrue(code("ui/GroupSessions.kt").contains("siteDateTime(date, it)")); assertTrue(code("ui/ProgramsScreens.kt").contains("siteDateTime(date, t ?: \"09:00\")"))
        assertTrue(code("ui/ScheduleScreen.kt").contains("phoneDay(it.startAt)"))
    }

    /* ---------- 11: the client's time zone can be chosen ---------- */

    @Test fun theClientsTimeZoneIsAChoice() {
        assertTrue("time_zone" in CLIENT_FORM_KEYS)
        assertEquals("Time zone for the client's emails and portal", CLIENT_ZONE_LABEL)
        val choices = clientZoneChoices(null)
        assertEquals("" to "The state's usual zone, or the office's", choices.first()); assertEquals(11, choices.size)
        assertEquals(listOf("America/New_York", "America/Chicago", "America/Denver", "America/Phoenix", "America/Los_Angeles", "America/Anchorage",
            "Pacific/Honolulu", "America/Puerto_Rico", "Pacific/Guam", "Pacific/Pago_Pago"), CLIENT_TIME_ZONES.map { it.first })
        assertEquals("Central", CLIENT_TIME_ZONES.first { it.first == "America/Chicago" }.second)
        assertEquals(11, clientZoneChoices("America/Chicago").size); assertEquals(11, clientZoneChoices(" ").size)
        // A zone the server holds that is not on the list stays a choice, so saving does not change it unseen.
        assertEquals("America/Detroit" to "America/Detroit", clientZoneChoices("America/Detroit").last())
        val form = code("ui/ClientEditScreen.kt")
        // The server stores the zone only with the state, so a changed zone needs the state.
        assertTrue(form.contains("if (zoneChanged && usState.isNotEmpty()) b.put(\"time_zone\", zone)"))
        assertTrue(form.contains("if (usState.isEmpty() && (stateRequired || zoneChanged)) \"state\" to CLIENT_STATE_NEEDED"))
        assertEquals("State: choose the state the client lives in. It sets their time zone for reminders and texts.", CLIENT_STATE_NEEDED)
    }

    /* ---------- 17, 18: a recording cut short is told once, and a second note can be written ---------- */

    private fun meta() = RecordingMeta("rec-1", 7, "https://example.test", 12, "Jordan Example", 3, null, "2026-12-08 10:00:00", 1_800_000_000_000L,
        consentConfirmedAt = "2026-12-08 09:59:58", soundKey = RecordingMeta.newSoundKey())

    @Test fun aRecordingCutShortIsToldOnce() {
        assertEquals("A recording ended early", RecordingRules.CUT_SHORT_TITLE)
        assertEquals("Your recording with Jordan Example ended early because the app closed. 12 minutes of it is kept. It is under My account, Recordings on this phone.",
            RecordingRules.cutShortMessage(1, "Jordan Example", 754))
        assertEquals("Your recording ended early because the app closed. Under a minute of it is kept. It is under My account, Recordings on this phone.",
            RecordingRules.cutShortMessage(1, "", 20))
        assertEquals("Your recording with Jordan Example ended early because the app closed. 1 hour 1 minute of it is kept. It is under My account, Recordings on this phone.",
            RecordingRules.cutShortMessage(1, "Jordan Example", 3700))
        assertEquals("3 of your recordings ended early because the app closed. What was recorded is kept. They are under My account, Recordings on this phone.",
            RecordingRules.cutShortMessage(3, "Jordan Example", 754))
        // The mark that it is still to be told is kept with the recording, and a recording from an earlier build has none.
        val cut = meta().copy(finished = true, closedEarly = true, closedEarlyUntold = true)
        assertTrue(RecordingMeta.fromJson(cut.toJson())!!.closedEarlyUntold)
        assertFalse(RecordingMeta.fromJson(cut.toJson().apply { remove("closed_early_untold") })!!.closedEarlyUntold)
        assertFalse(meta().closedEarlyUntold)
        val store = code("Recording.kt")
        assertTrue(store.contains("save(meta.copy(finished = true, closedEarly = true, closedEarlyUntold = true,"))
        assertTrue(store.contains("all(owner, server).filter { it.closedEarlyUntold }.filter { save(it.copy(closedEarlyUntold = false)) }"))
        // Said in a dialog, once, never over the app lock, a phone handed over, or Sign in, and only after the start-up look.
        val root = code("ui/RootScreen.kt")
        assertTrue(root.contains("CutShortNotice(api, waiting = hidden || handedOver || api.reauthRequired)"))
        assertTrue(root.contains("if (message != null || waiting || !api.recordingsRecovered || api.userId <= 0) return@LaunchedEffect"))
        assertEquals(1, Regex("takeCutShort\\(").findAll(root).count())
        assertTrue(code("Api.kt").contains("recordingsRecovered = true"))
    }

    @Test fun aSecondNoteCanBeWrittenFromARecording() {
        assertEquals("A note from this recording was already saved. Write another note from it?", RecordingRules.WRITE_ANOTHER_TITLE)
        assertEquals("Write another", RecordingRules.WRITE_ANOTHER_YES)
        val list = code("ui/RecordingScreens.kt")
        assertTrue(list.contains("if (api.recordingAllowed) SecondaryButton(\"Write the note: \$which\") {"))
        assertTrue(list.contains("if (m.noteSaved) another = m else writeNote(m)"))
        assertTrue(list.contains("Confirm(RecordingRules.WRITE_ANOTHER_TITLE, \"\", RecordingRules.WRITE_ANOTHER_YES, { writeNote(m) }, { another = null })"))
        assertFalse(list.contains("if (!m.noteSaved && api.recordingAllowed)"))
    }

    /* ---------- 19: the microphone is named, and the phone's own is used beside a Bluetooth headset ---------- */

    @Test fun theMicrophoneIsNamedAndTheHeadsetsIsNotUsed() {
        val own = MicRules.Mic(1, MicRules.Kind.OWN, "Pixel 9"); val headset = MicRules.Mic(2, MicRules.Kind.BLUETOOTH, "Made-up Buds")
        val wired = MicRules.Mic(3, MicRules.Kind.WIRED); val usb = MicRules.Mic(4, MicRules.Kind.USB, " Desk Mic ")
        assertEquals("Phone microphone", MicRules.name(own)); assertEquals("Made-up Buds", MicRules.name(headset)); assertEquals("Bluetooth headset", MicRules.name(headset.copy(product = " ")))
        assertEquals("Wired headset microphone", MicRules.name(wired)); assertEquals("Desk Mic", MicRules.name(usb)); assertEquals("USB microphone", MicRules.name(usb.copy(product = "")))
        assertEquals("Another microphone", MicRules.name(MicRules.Mic(5, MicRules.Kind.OTHER)))
        // Asked for only when a headset's microphone could be chosen and nothing is plugged in.
        assertEquals(own, MicRules.preferred(listOf(headset, own))); assertNull(MicRules.preferred(listOf(own)))
        assertNull(MicRules.preferred(listOf(headset, own, wired))); assertNull(MicRules.preferred(listOf(headset, own, usb))); assertNull(MicRules.preferred(listOf(headset)))
        assertEquals(own, MicRules.expected(listOf(headset, own))); assertEquals(wired, MicRules.expected(listOf(own, usb, wired))); assertEquals(usb, MicRules.expected(listOf(own, usb)))
        assertEquals(headset, MicRules.expected(listOf(headset))); assertNull(MicRules.expected(emptyList()))
        // The consent question's last sentence.
        assertEquals("Microphone: Phone microphone.", MicRules.consentLine(listOf(own), null))
        assertEquals("Microphone: Phone microphone. The phone's own microphone is used so the sound in Made-up Buds stays at full quality.", MicRules.consentLine(listOf(headset, own), "Made-up Buds"))
        assertEquals("Microphone: Wired headset microphone.", MicRules.consentLine(listOf(own, wired), "Made-up Buds")); assertEquals("", MicRules.consentLine(emptyList(), null))
        assertTrue(RecordingRules.consentText(30, "Microphone: Phone microphone.").endsWith(" Microphone: Phone microphone."))
        assertEquals(RecordingRules.consentText(30), RecordingRules.consentText(30, " "))
        // A change is said once, by name.
        assertEquals("Now recording from Desk Mic.", MicRules.changedMessage("Desk Mic"))
        assertTrue(MicRules.changed("Phone microphone", "Desk Mic")); assertFalse(MicRules.changed("Desk Mic", "Desk Mic")); assertFalse(MicRules.changed("Desk Mic", null)); assertTrue(MicRules.changed(null, "Desk Mic"))
        // The notification can show on a locked phone: it names no device.
        assertEquals("Recording: the microphone changed. Open the app to hear which one is used.", RecordingRules.MIC_CHANGED)
        assertTrue(RecordingAlerts.isOwn(RecordingRules.MIC_CHANGED, 0)); assertEquals(RecordingAlerts.GENERIC, RecordingAlerts.text(MicRules.changedMessage("Made-up Buds")))
        val service = code("RecordingService.kt")
        assertTrue(service.contains("rec.setPreferredDevice(want?.let { w -> inputs.firstOrNull { it.id == w.id } })"))
        assertTrue(service.contains("if (!inFront()) alert(RecordingAlerts.text(RecordingRules.MIC_CHANGED))"))
        assertEquals(1, Regex("MicRules\\.changedMessage\\(").findAll(service).count())
        // Nothing switches a headset's hands-free microphone on, and the sound still goes nowhere but the phone.
        for (never in listOf("startBluetoothSco", "setCommunicationDevice", "isBluetoothScoOn = true", "MODE_IN_COMMUNICATION"))
            assertFalse(never, raw("RecordingService.kt").contains(never) || raw("Recording.kt").contains(never))
        assertTrue(code("ui/RecordingScreens.kt").contains("RecordingRules.consentText(api.recordingKeepDays, remember { RecordingService.consentMicrophone(context) })"))
    }

    /* ---------- 25: one rule for a comma in hours, miles and money ---------- */

    @Test fun aCommaOnlyGroupsThousands() {
        assertEquals(comma, TypedNumber.COMMA_SENTENCE)
        assertEquals("1000", TypedNumber.plain("1,000")); assertEquals("1000.50", TypedNumber.plain("1,000.50")); assertEquals("1234567", TypedNumber.plain("1,234,567"))
        assertEquals("12.5", TypedNumber.plain(" 12.5 ")); assertEquals("", TypedNumber.plain("")); assertEquals("abc", TypedNumber.plain("abc"))
        for (bad in listOf("12,50", "1,5", "1,00", "1,0000", ",5", "1,000,5", "1.000,50", "1,2,3", "1000,000", "1,000,")) assertNull(bad, TypedNumber.plain(bad))
        assertEquals("Hours: $comma", TypedNumber.commaProblem("1,5", "Hours")); assertNull(TypedNumber.commaProblem("1,000", "Miles")); assertNull(commaProblem("12.5", "Miles"))
        assertEquals("1000", plainNumber("1,000")); assertNull(plainNumber("12,50"))
        // Hours, miles and lengths.
        assertEquals(1000.0, number("1,000")!!, 0.0); assertEquals(1.5, number("1.5")!!, 0.0); assertNull(number("1,5")); assertNull(number("12,50"))
        assertEquals("Hours: $comma", hoursRule("1,5", 0.0, "")); assertNull(hoursRule("1.5", 0.0, ""))
        assertNull(SessionUpdateRules.hours("1,5")); assertEquals(1.5, SessionUpdateRules.hours("1.5")!!, 0.0)
        assertEquals("Hours for each client who attended: $comma", groupHoursRule("1,5")); assertNull(groupHoursRule("1.5"))
        assertTrue(groupConfirmText(2, 3, 2, "1.5").contains("1.5 hours")); assertTrue(groupConfirmText(2, 3, 2, "0").contains("with no hours logged"))
        assertEquals("1.5", groupCompleteBody("g", listOf(1), listOf(1), " 1.5 ").optString("hours"))
        assertEquals(mapOf("hours" to "Hours: $comma", "miles" to "Miles: $comma"), correctLogCheck("1,5", "12,5").third)
        assertEquals(1000.0, correctLogCheck("1", "1,000").second!!, 0.0)
        // Money.
        assertEquals("1250.50", numberText(moneyInput("$1,250.50"), 6, 2)); assertNull(numberText("12,50", 6, 2)); assertEquals("1000", numberText("1,000", 5, 2))
        assertEquals("Cost: $comma", amountFormatMessage("Cost", 7, "12,50"))
        assertEquals("Cost: enter the amount in digits, up to 7 before the decimal point and at most 2 after it (the cents), like 12.50. Use a period for the cents; no signs or currency symbols.",
            amountFormatMessage("Cost", 7, "abc"))
        assertNull(atMoney("12,50")); assertEquals("1234.50", atMoney("1,234.5")); assertEquals("12.50", atMoney("12.5"))
        // No screen reads a comma as the decimal mark, or says it may be one.
        val sources = app.walkTopDown().filter { it.extension == "kt" }.toList()
        assertTrue(sources.size > 40)
        for (f in sources) {
            val text = f.readText()
            assertFalse(f.name, text.contains("replace(',', '.')") || text.contains("replace(\",\", \".\")") || text.contains("period or comma"))
        }
        for ((file, times) in listOf("ui/ScheduleScreen.kt" to 2, "ui/NewSessionScreen.kt" to 2, "ui/GroupSessions.kt" to 1, "ui/TrackScreen.kt" to 1, "ui/EquipmentScreen.kt" to 2,
            "ui/ProgramsScreens.kt" to 4, "ui/ProcurementScreens.kt" to 1, "ui/V437Screens.kt" to 2, "ui/ClientEditScreen.kt" to 2, "ui/ClientsScreen.kt" to 1))
            assertEquals(file, times, Regex("commaProblem\\(").findAll(code(file)).count())
    }

    /* ---------- 26, 28, 29: the iPhone app's words on the schedule and the dashboard ---------- */

    @Test fun completingASessionSaysTheHoursLogged() {
        assertEquals("Session completed — 1.50 hours logged for Jordan Example.", sessionCompletedMessage(1.5, "Jordan Example", null))
        assertEquals("Session completed.", sessionCompletedMessage(0.0, "Jordan Example", " "))
        assertEquals("Session completed — 2.00 hours logged for Jordan Example. The authorization has 1 hour left.", sessionCompletedMessage(2.0, "Jordan Example", " The authorization has 1 hour left. "))
        assertEquals("Session completed. No hours were logged.", sessionCompletedMessage(0.0, "", "No hours were logged."))
        assertTrue(code("ui/ScheduleScreen.kt").contains("sessionCompletedMessage(r.optDouble(\"hours_logged\", 0.0), s.optString(\"client\"), r.str(\"warning\"))"))
    }

    @Test fun theDashboardSaysItsAuthorizationWindow() {
        assertEquals("Expired or expiring within 45 days (3)", authSoonHeading(45, 3)); assertEquals("Expired or expiring within 45 days", authSoonHeading(45, 0))
        assertEquals("Authorizations ending soon (2)", authSoonHeading(null, 2)); assertEquals("Authorizations ending soon", authSoonHeading(null, 0))
        assertEquals("No authorizations have expired or expire in the next 45 days.", authSoonNone(45)); assertEquals("No authorizations have expired or are ending soon.", authSoonNone(null))
        assertEquals("Showing the 10 soonest of 14. Compliance lists them all.", authSoonCut(10, 14)); assertNull(authSoonCut(10, 10)); assertNull(authSoonCut(3, 0))
        assertEquals(45, parseDashboard(JSONObject("""{"ok":true,"auth_soon_days":45}""")).authSoonDays)
        assertNull(parseDashboard(JSONObject("""{"ok":true}""")).authSoonDays); assertNull(parseDashboard(JSONObject("""{"ok":true,"auth_soon_days":0}""")).authSoonDays)
    }

    @Test fun aRefusedNoShowReloadsTheSchedule() {
        // After the try and its catch, so the list is read again whether the change was taken or refused.
        val schedule = code("ui/ScheduleScreen.kt")
        val at = schedule.indexOf("api.call(\"set_session_status\"")
        assertTrue(at > 0)
        val after = schedule.substring(at)
        val caught = after.indexOf("catch (e: ApiException)"); val reload = after.indexOf("state.reload()")
        assertTrue(caught in 1 until reload)
    }
}
