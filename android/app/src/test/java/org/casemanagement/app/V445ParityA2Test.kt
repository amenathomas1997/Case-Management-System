package org.casemanagement.app

import org.casemanagement.app.ui.attachedText
import org.casemanagement.app.ui.closeIncidentTitle
import org.casemanagement.app.ui.convertedMessage
import org.casemanagement.app.ui.directionsTo
import org.casemanagement.app.ui.feeText
import org.casemanagement.app.ui.groupHeading
import org.casemanagement.app.ui.incidentSeverities
import org.casemanagement.app.ui.incidentStatuses
import org.casemanagement.app.ui.markOneReadLabel
import org.casemanagement.app.ui.messageDraftKey
import org.casemanagement.app.ui.messageFileAllowed
import org.casemanagement.app.ui.messageRestoredText
import org.casemanagement.app.ui.mySessions
import org.casemanagement.app.ui.referralSections
import org.casemanagement.app.ui.selfReferralLine
import org.casemanagement.app.ui.taskDraftKey
import org.casemanagement.app.ui.taskDraftToRestore
import org.casemanagement.app.ui.taskGroups
import org.casemanagement.app.ui.waitlistDraftKey
import org.casemanagement.app.ui.waitlistDraftToRestore
import org.casemanagement.app.ui.waitlistGroups
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.io.File

/** 4.45.0: the daily workspace brought level with the iPhone app (tasks, alerts, referrals, messages, schedule, waitlist, incidents). */
class V445ParityA2Test {
    private val ui = File("src/main/java/org/casemanagement/app/ui")
    private fun source(name: String) = File(ui, name).readText()

    private fun task(id: Int, days: Int?, status: String = "Open") =
        TaskItem(id, "Task $id", null, null, null, null, status, days, false)

    @Test fun tasksAreGroupedAsOnTheIphone() {
        val tasks = listOf(task(1, 3), task(2, -2), task(3, 0), task(4, null), task(5, -1, "Done"), task(6, 1))
        val open = taskGroups(tasks, showAll = false)
        assertEquals(listOf("Overdue", "Today", "Upcoming", "No due date"), open.map { it.first })
        assertEquals(listOf(1, 6), open[2].second.map { it.id })
        // Done only when all tasks are shown; a done task is never counted as overdue.
        val all = taskGroups(tasks, showAll = true)
        assertEquals("Done", all.last().first)
        assertEquals(listOf(2), all.first().second.map { it.id })
        // A group with nothing in it is left out.
        assertEquals(listOf("Today"), taskGroups(listOf(task(3, 0)), true).map { it.first })
        assertEquals("Overdue (2)", groupHeading("Overdue", 2))
    }

    @Test fun taskDraftUsesTheIphoneKeysAndIsNotTheSavedTask() {
        assertEquals("task-new", taskDraftKey(null))
        assertEquals("task-12", taskDraftKey(12))
        val loaded = Triple("Call the school", "", "2026-12-10")
        assertNull(taskDraftToRestore(emptyMap(), loaded))
        // Only a due date kept: nothing typed, nothing restored.
        assertNull(taskDraftToRestore(mapOf("due" to "2026-12-11"), Triple("", "", "")))
        assertNull(taskDraftToRestore(mapOf("title" to "Call the school", "details" to "", "due" to "2026-12-10"), loaded))
        assertEquals(Triple("Call the school today", "", "2026-12-10"),
            taskDraftToRestore(mapOf("title" to "Call the school today", "details" to "", "due" to "2026-12-10"), loaded))
        val form = source("V436Screens.kt")
        assertTrue(form.contains("draft.Keep(mapOf(\"title\" to title, \"details\" to details, \"due\" to due)"))
        assertTrue(form.contains("discardWhat = \"this task\""))
    }

    @Test fun selfReferralFeeIsSaidAsOnTheIphone() {
        assertEquals("$25.00 per hour", feeText("25"))
        assertEquals("Free", feeText("0.00"))
        assertEquals("", feeText(null))
        assertEquals("Self-referral, Free", selfReferralLine(JSONObject().put("referral_source", "self").put("quoted_fee", "0")))
        assertNull(selfReferralLine(JSONObject().put("referral_source", "school")))
    }

    @Test fun referralDetailShowsEveryField() {
        val school = JSONObject().put("status", "New").put("created_at", "2026-12-01 09:00:00").put("reason", "Screen reader training")
            .put("note_type", "Referral").put("referral_source", "school").put("counselor_name", "Pat Example").put("counselor_agency", "Example High School")
            .put("school", "Example High School").put("grade_level", "11").put("guardian_name", "Lee Example").put("guardian_phone", "555-0100")
            .put("preets_services", "Self-Advocacy Instruction").put("consent_confirmed", 0)
            .put("client_name", "Jordan Example").put("client_dob", "2009-05-04").put("client_address", "1 Example Street")
        val s = referralSections(school, emptyList())
        assertEquals(listOf("Duplicate check", "Referral", "School referral", "Prospective client"), s.map { it.first })
        assertEquals("No existing client or other referral matches this name, phone or email.", s[0].second.single())
        assertTrue(s[1].second.containsAll(listOf("Reason: Screen reader training", "Type: Referral", "Unassigned")))
        assertTrue(s[2].second.containsAll(listOf("Referred by: Pat Example, Example High School", "School: Example High School, grade 11",
            "Parent or guardian: Lee Example, 555-0100", "Pre-ETS services: Self-Advocacy Instruction", "Consent: Via guardian contact")))
        assertTrue(s[3].second.contains("Address: 1 Example Street"))
        assertTrue(s[3].second.any { it.startsWith("Date of birth: ") })

        val self = JSONObject().put("status", "Reviewed").put("referral_source", "self").put("income_bracket", "Under 200% of poverty").put("quoted_fee", "40").put("client_name", "Sam Example")
        val t = referralSections(self, listOf("Sam Example, Active"))
        assertEquals("Possible duplicate: check before converting", t[0].first)
        assertEquals(listOf("Source: Referred themselves", "Income: Under 200% of poverty", "Fee determination: $40.00 per hour"), t[2].second)

        val family = JSONObject().put("status", "New").put("referral_source", "family").put("relationship", "Parent").put("contact_first", "referrer").put("consent_confirmed", true)
        val f = referralSections(family, null).first { it.first == "Family referral" }.second
        assertTrue(f.containsAll(listOf("Relationship: Parent", "Contact first: The referrer", "Consent: Client or guardian aware and agreed to contact")))
        // The server did not check for duplicates, and a converted referral is never matched against its own client.
        assertFalse(referralSections(family, null).any { it.first.contains("uplicate") })
        assertFalse(referralSections(JSONObject().put("status", "Converted"), listOf("x")).any { it.first.contains("uplicate") })
        // No referral_source: a counselor's, as before it existed.
        assertTrue(referralSections(JSONObject().put("status", "New").put("counselor_name", "Pat Example"), null).any { it.first == "Counselor" })
    }

    @Test fun convertingSaysWhatWasHeld() {
        assertEquals("Client record made.", convertedMessage(JSONObject().put("ok", true).put("client_id", 7)))
        val m = convertedMessage(JSONObject().put("counselor_email_held", true).put("client_email_held", true))
        assertTrue(m.contains("The counselor's email is kept unconfirmed"))
        assertTrue(m.contains("was not one valid address"))
        assertTrue(source("ReferralScreen.kt").contains("Flash.pending = said"))
    }

    @Test fun messageDraftsAndPhotos() {
        assertEquals("message-12-client", messageDraftKey(12, "client"))
        assertEquals("Your unsent message to Jordan Example was restored in the message box.", messageRestoredText("client", "Jordan Example"))
        assertEquals("Your unsent message to the counselor was restored in the message box.", messageRestoredText("counselor", "Jordan Example"))
        assertTrue(messageFileAllowed("JPG", 26))
        assertTrue(messageFileAllowed("heic", 28))
        assertFalse(messageFileAllowed("heic", 27))
        assertFalse(messageFileAllowed("webp", 34))
        assertEquals("photo_1.jpg attached. It is saved to the client's documents and shared with Jordan Example when you send.", attachedText("photo_1.jpg", "client", "Jordan Example"))
        val t = source("TasksScreen.kt")
        // The camera and the photo library beside the file picker; a taken photo is removed once sent or dropped.
        listOf("SecondaryButton(TAKE_PHOTO_LABEL) { photos.take() }", "SecondaryButton(PHOTO_LIBRARY_LABEL) { photos.library() }", "SecondaryButton(CHOOSE_FILE_LABEL)")
            .forEach { assertTrue(it, t.contains(it)) }
        assertTrue(Regex("deleteTakenPhotos?\\(api").findAll(t).count() >= 3)
        // Each conversation keeps its own reply, cleared once sent.
        assertTrue(t.contains("draftClient.Keep(mapOf(\"body\" to textClient))"))
        // 4.45.0: the draft of the conversation it was sent on is cleared with the send itself (in the scope that
        // outlives the screen), then kept again for what is typed next.
        assertTrue(t.contains("val sentDraft = if (sentOn == \"counselor\") draftCounselor else draftClient"))
        assertTrue(t.contains("settled = { sentDraft.clear() }")); assertTrue(t.contains("sentDraft.reopen()"))
        // The phone's camera app takes the photo. 4.49.1: the app holds the camera permission for the label scanner
        // (V4491Test), and no device is left out of the store for it.
        val manifest = File("src/main/AndroidManifest.xml").readText()
        assertTrue(manifest.contains("<uses-feature android:name=\"android.hardware.camera.any\" android:required=\"false\" />"))
    }

    @Test fun oneAlertIsMarkedRead() {
        assertEquals("Mark as read: A new referral arrived", markOneReadLabel("A new referral arrived"))
        assertEquals(60, markOneReadLabel("x".repeat(200)).removePrefix("Mark as read: ").length)
        val t = source("TasksScreen.kt")
        assertTrue(t.contains("if (n.unread) SecondaryButton(markOneReadLabel(n.message)) { markOne(n) }"))
        assertTrue(t.contains("JSONObject().put(\"ids\", n.id.toString())"))
    }

    @Test fun scheduleFilterAndDirections() {
        fun s(id: Int, user: Any?) = SessionItem(id, null, null, "Jordan Example", 1, "Scheduled", null, false, null, null, 0, false, null,
            JSONObject().put("id", id).put("user_id", user ?: JSONObject.NULL))
        val all = listOf(s(1, 5), s(2, 9), s(3, null))
        assertEquals(listOf(1, 2, 3), mySessions(all, false, 5).map { it.id })
        assertEquals(listOf(1, 3), mySessions(all, true, 5).map { it.id })
        assertNull(directionsTo("12 Example Road", remote = true))
        assertNull(directionsTo("  ", remote = false))
        assertEquals("12 Example Road" to "geo:0,0?q=12%20Example%20Road", directionsTo(" 12 Example Road ", remote = false))
        val t = source("ScheduleScreen.kt")
        assertTrue(t.contains("Tick(\"My sessions only\", mineOnly)"))
        assertTrue(t.contains("if (api.can(\"clients\")) SecondaryButton(\"Log hours\") { nav.navigate(\"hours/0/0\") }"))
        assertTrue(t.contains("Text(\"Open \${s.optString(\"client\")}'s record\")"))
        assertTrue(source("DashboardScreen.kt").contains("nav.navigate(\"hours/0/0\")"))
    }

    @Test fun waitlistGroupsAndDraft() {
        assertEquals(listOf("Waiting", "Old status"), waitlistGroups(listOf("Waiting", "Contacted", "Scheduled"), listOf("Old status", "Waiting", "Waiting")))
        assertEquals("waitlist-31", waitlistDraftKey(31))
        val loaded = Triple("Waiting", "", "")
        assertNull(waitlistDraftToRestore(emptyMap(), loaded))
        assertNull(waitlistDraftToRestore(mapOf("status" to "Waiting", "followup_date" to "", "notes" to ""), loaded))
        assertEquals(Triple("Waiting", "2026-12-20", "Called once"), waitlistDraftToRestore(mapOf("status" to "", "followup_date" to "2026-12-20", "notes" to "Called once"), loaded))
        val t = source("ReportsScreens.kt")
        assertTrue(t.contains("\"Received \" + whenText(it)"))
        assertTrue(t.contains("discardWhat = \"the changes to this waitlist entry\""))
    }

    @Test fun incidentsUseTheServersListsAndAskBeforeClosing() {
        assertEquals(listOf("Open", "Under review", "Closed"), incidentStatuses(JSONObject()))
        assertEquals(listOf("Open", "Investigating", "Closed"), incidentStatuses(JSONObject().put("statuses", JSONArray(listOf("Open", "Investigating", "Closed")))))
        assertEquals(listOf("Minor", "Major"), incidentSeverities(JSONObject().put("severities", JSONArray(listOf("Minor", "Major")))))
        assertEquals("Low", incidentSeverities(null).first())
        assertEquals("Close the incident “Fall” of Monday, December 7, 2026?", closeIncidentTitle("Fall", "Monday, December 7, 2026"))
        val t = source("ReportsScreens.kt")
        assertTrue(t.contains("if (to == \"Closed\" && !showAll) closing = i else setStatus(i, to)"))
        assertTrue(t.contains("i.str(\"action_taken\")?.let { \"Action: \$it\" }"))
        assertTrue(t.contains("discardWhat = \"this incident report\""))
        assertFalse(t.contains("listOf(\"Low\", \"Medium\", \"High\", \"Critical\").map"))
    }

    @Test fun documentationReviewOpensTheNote() {
        val t = source("MoreTools.kt")
        assertTrue(t.contains("NoteFocus.open(i.optInt(\"client_id\"), i.optInt(\"note_id\"))"))
        org.casemanagement.app.ui.NoteFocus.open(4, 90, now = 1_000)
        assertEquals(0, org.casemanagement.app.ui.NoteFocus.take(5, now = 1_500))
        org.casemanagement.app.ui.NoteFocus.open(4, 90, now = 1_000)
        assertEquals(90, org.casemanagement.app.ui.NoteFocus.take(4, now = 1_500))
        assertEquals(0, org.casemanagement.app.ui.NoteFocus.take(4, now = 1_600))
    }

    @Test fun websitePagesOpenInsideTheApp() {
        val t = source("ActionCenter.kt")
        assertTrue(t.contains("CustomTabsIntent.Builder().setShowTitle(true).build().launchUrl(context, url.toUri())"))
        assertFalse(t.contains("open it in the browser"))
    }
}
