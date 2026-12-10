package org.casemanagement.app

import org.casemanagement.app.ui.ownFollowupsDue
import org.casemanagement.app.ui.reminderSessions
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.io.File
import java.util.TimeZone

/** 4.45.0: reminders on this phone and the launcher's shortcuts, as the iPhone app has them. */
class V445RemindersTest {
    private val main = File("src/main")
    private val app = File(main, "java/org/casemanagement/app")
    private fun code(name: String) = File(app, name).readText().replace(Regex("/\\*[\\s\\S]*?\\*/"), "").lines().joinToString("\n") { it.substringBefore("//") }
    private val minute = 60_000L

    @Test fun aSessionIsRemindedThirtyMinutesBefore() {
        val now = 1_000_000_000_000L
        val sessions = listOf(
            ReminderSession(1, now + 90 * minute, "Scheduled", false, 7),
            ReminderSession(2, now + 20 * minute, "Scheduled", false, 7),      // sooner than 30 minutes: none
            ReminderSession(3, now + 120 * minute, "Completed", false, 7),
            ReminderSession(4, now + 120 * minute, "Scheduled", true, 7),      // waiting for an outcome
            ReminderSession(5, now + 60 * minute, "Scheduled", false, 9),      // someone else's
            ReminderSession(6, now + 45 * minute, "", false, null),            // no instructor named
            ReminderSession(8, null, "Scheduled", false, 7),
        )
        val plan = ReminderRules.plan(sessions, 7, now)
        assertEquals(listOf(6, 1), plan.map { it.id })
        assertEquals(now + 15 * minute, plan[0].fireAt)
        assertEquals(40, ReminderRules.plan(List(60) { ReminderSession(it, now + (40 + it) * minute, "Scheduled", false, 7) }, 7, now).size)
        assertEquals(plan, ReminderRules.fromJson(ReminderRules.toJson(plan)))
        assertEquals(emptyList<SessionReminder>(), ReminderRules.fromJson("not json"))
        assertEquals(now + 15 * minute, ReminderRules.nextAlarm(plan, now + 500 * minute))
        assertNull(ReminderRules.nextAlarm(emptyList(), 0))
    }

    @Test fun theWordsNeverNameAClient() {
        assertEquals("Session reminder", ReminderRules.SESSION_TITLE)
        assertEquals("A session starts in 30 minutes.", ReminderRules.sessionText(0, 30 * minute))
        assertEquals("A session starts in 30 minutes.", ReminderRules.sessionText(0, 28 * minute))
        assertEquals("A session starts in about 18 minutes.", ReminderRules.sessionText(0, 18 * minute))
        assertNull("the session has started", ReminderRules.sessionText(10, 10))
        assertEquals("1 device follow-up is due today.", ReminderRules.followupsText(1))
        assertEquals("3 device follow-ups are due today.", ReminderRules.followupsText(3))
        val r = code("Reminders.kt")
        // What is kept and shown: a session's number and times, and a count. Never a name.
        listOf("clientName", "client_name", "location", "optString(").forEach { assertFalse(it, r.substringAfter("object Reminders {").substringBefore("class ReminderReceiver").contains(it)) }
        assertTrue(File(app, "ui/RemindersUi.kt").readText().contains("s.id, s.startAt"))
    }

    @Test fun eightInTheMorningOnThePhonesClock() {
        val zone = TimeZone.getTimeZone("America/Chicago")
        // 2026-12-08 07:00 Central is 13:00 UTC.
        val seven = 1_796_734_800_000L
        assertEquals(seven + 60 * minute, ReminderRules.nextEight(seven, zone))
        assertEquals(seven + 25 * 60 * minute, ReminderRules.nextEight(seven + 60 * minute, zone))
    }

    @Test fun ownSessionsAndFollowupsOnly() {
        val r = JSONObject("""{"due":[{"id":1,"assigned_to":7},{"id":2,"assigned_to":9},{"id":3,"assigned_to":null},{"id":4}],"upcoming":[{"id":5,"assigned_to":7}]}""")
        assertEquals(3, ownFollowupsDue(r, 7))
        val s = parseSchedule(JSONObject("""{"sessions":[{"id":1,"start_at":"2026-12-08 10:00:00","status":"Scheduled","user_id":7,"client":"Jordan Example"},{"id":2,"start_at":"bad","status":"Scheduled"}]}"""))
        val got = reminderSessions(s, "America/Chicago")
        assertEquals(ReminderSession(1, 1_796_745_600_000L, "Scheduled", false, 7), got[0])
        assertEquals(ReminderSession(2, null, "Scheduled", false, null), got[1])
    }

    @Test fun permissionIsAskedOnlyWhenTurnedOnAndNoExactAlarm() {
        val manifest = File(main, "AndroidManifest.xml").readText()
        assertFalse(manifest.contains("SCHEDULE_EXACT_ALARM") || manifest.contains("USE_EXACT_ALARM"))
        assertTrue(manifest.contains("android.permission.RECEIVE_BOOT_COMPLETED"))
        val receiver = manifest.substringAfter("<receiver").substringBefore("</receiver>")
        assertTrue(receiver.contains(".ReminderReceiver") && receiver.contains("android:exported=\"false\"") && receiver.contains("BOOT_COMPLETED"))
        val r = code("Reminders.kt")
        assertTrue(r.contains("setAndAllowWhileIdle(") && !r.contains("setExact") && !r.contains("setAlarmClock"))
        // Off until turned on; nothing shown without the phone's leave.
        assertTrue(r.contains("getBoolean(\"on\", false)") && r.contains("if (enabled(app) && systemAllows(app))"))
        val ui = code("ui/RemindersUi.kt")
        assertEquals(1, Regex("permission\\.launch\\(").findAll(ui).count())
        assertTrue(ui.substringAfter("if (explaining) Confirm(ReminderRules.PERMISSION_TITLE, ReminderRules.PERMISSION_TEXT").contains("permission.launch(Manifest.permission.POST_NOTIFICATIONS)"))
        assertTrue(ui.contains("Settings.ACTION_APP_NOTIFICATION_SETTINGS"))
        // Signing out and a wipe remove what was scheduled.
        assertTrue(code("Api.kt").substringAfter("private fun clearIdentity").substringBefore("store.remove(\"userPerms\"").contains("Reminders.clearScheduled(appContext)"))
        assertTrue(ReminderRules.TICK_LABEL.startsWith("Reminders on this phone ("))
    }

    @Test fun shortcutsAreTheIphonesFourAndLandWhereAllowed() {
        assertEquals(listOf("Log hours", "Add a note", "Voice assistant", "Today's sessions"), AppDestinations.SHORTCUTS.map { it.second })
        assertTrue(AppDestinations.SHORTCUTS.all { it.first in AppDestinations.ALL && it.second.length <= 25 })
        val all: (String) -> Boolean = { true }
        val none: (String) -> Boolean = { false }
        assertEquals(Landing("schedule", true), AppDestinations.landing(AppDestinations.TODAY, all, true))
        assertEquals(Landing("schedule", true), AppDestinations.landing(AppDestinations.SCHEDULE, all, false))
        assertEquals(Landing("followups", false), AppDestinations.landing(AppDestinations.FOLLOWUPS, all, false))
        assertEquals(Landing("voice/0/-", false), AppDestinations.landing(AppDestinations.VOICE, all, true))
        assertNull(AppDestinations.landing(AppDestinations.VOICE, all, false))
        assertEquals("clients", AppDestinations.landing(AppDestinations.LOG_HOURS, all, false)?.route)
        assertEquals("clients", AppDestinations.landing(AppDestinations.ADD_NOTE, all, false)?.route)
        AppDestinations.ALL.forEach { assertNull(it, AppDestinations.landing(it, none, true)) }
        assertNull(AppDestinations.landing("anything", all, true))
        // Only { schedule } may be opened by an account with only the schedule.
        val scheduleOnly: (String) -> Boolean = { it == "schedule" }
        assertEquals(setOf(AppDestinations.SCHEDULE, AppDestinations.TODAY), AppDestinations.ALL.filter { AppDestinations.landing(it, scheduleOnly, true) != null }.toSet())
    }

    @Test fun nothingOpensBeforeSignInAndUnlock() {
        val root = code("ui/RootScreen.kt")
        assertTrue(root.contains("if (asked == null || locked || !api.isSignedIn || api.reauthRequired) return@LaunchedEffect"))
        // The request is only kept by the activity; the one place it is acted on is behind that check.
        assertEquals(1, Regex("AppDestinations\\.take\\(\\)").findAll(root).count())
        val activity = code("MainActivity.kt")
        assertTrue(activity.contains("AppDestinations.request(intent.getStringExtra(AppDestinations.EXTRA))") && activity.contains("intent.removeExtra(AppDestinations.EXTRA)"))
        AppDestinations.request("somewhere else")
        assertNull(AppDestinations.pending)
    }
}
