package org.casemanagement.app

import org.casemanagement.app.ui.ReplyRoute
import org.casemanagement.app.ui.VoicePhase
import org.casemanagement.app.ui.VoiceRules
import org.casemanagement.app.ui.atServicesShown
import org.casemanagement.app.ui.copyEntryLabel
import org.casemanagement.app.ui.discardEntryLabel
import org.casemanagement.app.ui.offlineEntryLines
import org.casemanagement.app.ui.webcalAddress
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.io.File
import java.util.TimeZone
import kotlin.math.pow

/** 4.45.0: the platform pieces brought level with the iPhone app (package A4): hands-free voice, the widget, offline entries and reads. */
class V445PlatformTest {
    private val main = File("src/main")
    private val app = File(main, "java/org/casemanagement/app")
    private fun source(name: String) = File(app, name).readText()
    private fun code(name: String) = source(name).replace(Regex("/\\*[\\s\\S]*?\\*/"), "").lines().joinToString("\n") { it.substringBefore("//") }
    private val day = 24L * 60 * 60 * 1000

    /* ---------- One rule for kept copies on every device ---------- */

    @Test fun keptCopiesAreThirtyClientRecordsAndFourteenDays() {
        assertEquals(30, CachePolicy.MAX_CLIENTS)
        assertEquals(14 * day, CachePolicy.MAX_AGE_MS)
        val now = 100 * day
        assertTrue(CachePolicy.usable(now - 14 * day, now))
        assertFalse(CachePolicy.usable(now - 14 * day - 1, now))
        assertFalse("no date", CachePolicy.usable(0, now))
        assertFalse("from the future", CachePolicy.usable(now + 2 * day, now))
        // A copy too old is refused when it is asked for, not only removed at start-up.
        assertTrue(code("Api.kt").contains("if (!CachePolicy.usable(o.optLong(\"savedAt\"), System.currentTimeMillis())) throw e"))
    }

    /* ---------- More lists readable with no signal ---------- */

    @Test fun moreListsAreKeptForReading() {
        assertEquals("notes_to_write", keptReadKey("notes_to_write", emptyMap()))
        assertEquals("tracks", keptReadKey("tracks", emptyMap()))
        assertEquals("clients", keptReadKey("clients", mapOf("with_filters" to "1", "who" to "mine")))
        // A search or any other filter needs the server; so does a write.
        assertNull(keptReadKey("clients", mapOf("who" to "mine", "q" to "Jordan")))
        assertNull(keptReadKey("clients", mapOf("with_filters" to "1")))
        assertNull(keptReadKey("tracks", mapOf("client_id" to "4")))
        assertNull(keptReadKey("client", mapOf("id" to "4")))
        assertFalse(keptReadSaysSo("notes_to_write"))
        assertTrue(keptReadSaysSo("tracks") && keptReadSaysSo("clients"))
        // Each caseload has its own copy: with no signal another caseload's list is never shown for it.
        assertEquals("clients.who.mine", caseloadCacheKey("clients", mapOf("who" to "mine"), "clients"))
        assertEquals("clients.who.12", caseloadCacheKey("clients", mapOf("who" to "12"), "clients"))
        assertEquals("clients", caseloadCacheKey("clients", emptyMap(), "clients"))
        assertEquals("schedule", caseloadCacheKey("schedule", mapOf("who" to "mine"), "schedule"))
        assertFalse(CachePolicy.isClientRecord("cache.7.clients.who.mine"))
        val api = code("Api.kt")
        assertTrue(api.contains("val kept = if (body == null) keptReadKey(action, query) else null"))
        // Kept copies go with the account, as every kept list does (cache.<owner>.), and the notice goes too.
        assertTrue(api.contains("val key = \"cache.\$owner.\" + caseloadCacheKey(action, query, cacheKey)"))
        assertTrue(api.contains("expiredNotice = null; keptCopyNotice = null"))
        assertTrue(code("ui/RootScreen.kt").contains("api.keptCopyNotice?.let"))
    }

    /* ---------- Offline entries: 30 days, said once; shown in full ---------- */

    private fun entry(id: String, owner: Int, savedAt: Long, label: String = "Case note: Jordan Example") =
        JSONObject().put("id", id).put("owner", owner).put("savedAt", savedAt).put("label", label).put("action", "add_note").put("body", "{}")

    @Test fun offlineEntriesExpireAfterThirtyDays() {
        val now = 400 * day
        assertEquals(30 * day, QueueRules.MAX_AGE_MS)
        val q = listOf(entry("a", 7, now - 31 * day), entry("b", 7, now - 30 * day), entry("c", 9, now - 40 * day), entry("d", 9, now - 45 * day),
            entry("e", 7, 0))
        val x = QueueRules.expire(q, 7, now)
        assertEquals(listOf("b", "e"), x.kept.map { it.optString("id") })
        assertEquals(listOf("Case note: Jordan Example"), x.ownLabels)
        // Another account's entries go too, and only how many is kept for it.
        assertEquals(mapOf(9 to 2), x.others)
        // An entry with no date gets the full time from now.
        assertEquals(now, x.kept[1].optLong("savedAt"))
        assertTrue(x.changed)
        assertFalse(QueueRules.expire(listOf(entry("b", 7, now - day)), 7, now).changed)
    }

    @Test fun whatWasRemovedIsSaidOnce() {
        assertNull(QueueRules.expiredNotice(emptyList(), 0))
        assertEquals("“Hours: Jordan Example” was not sent within 30 days, so it was removed from this phone. Enter it again if still needed.",
            QueueRules.expiredNotice(listOf("Hours: Jordan Example"), 0))
        assertEquals("3 offline entries were not sent within 30 days, so they were removed from this phone. Enter them again if still needed.",
            QueueRules.expiredNotice(listOf("A", "B"), 1))
        val api = code("Api.kt")
        // Only after a pass that reached the server, and still as the same session.
        assertTrue(api.contains("val left = if (reached && token == sessionToken) expireQueue(q, owner) else q"))
        assertTrue(api.contains("QueueRules.expiredNotice(x.ownLabels, earlier)?.let { expiredNotice = it }"))
        // Shown until dismissed, by a button that says what it dismisses.
        val root = code("ui/RootScreen.kt")
        assertTrue(root.contains("SecondaryButton(\"Dismiss the notice about removed offline entries\") { api.expiredNotice = null }"))
    }

    @Test fun anOfflineEntryIsShownInFull() {
        val long = "First visit. " + "She practised reading mail with the screen reader. ".repeat(20)
        val note = JSONObject().put("client_id", 4).put("subject", "Home visit").put("note_type", "Training").put("body", long).put("idem_key", "k-1")
        val text = QueueRules.readable("add_note", note.toString(), "Case note: Jordan Example")
        assertTrue("nothing is cut", text.contains(long.trim()))
        assertTrue(text.contains("Home visit"))
        assertFalse("no keys or ids", text.contains("k-1") || text.contains("client_id") || text.contains("idem"))
        val hours = QueueRules.readable("log_hours", JSONObject().put("track_id", 3).put("hours", 1.5).put("work_date", "2026-12-08").put("notes", "Keyboard practice").toString(), "Hours")
        assertTrue(hours.contains("1.5") && hours.contains("Keyboard practice"))
        // A drawn signature is said, never shown as its data.
        val signed = QueueRules.readable("sign", JSONObject().put("typed_name", "Jordan Example").put("signature_b64", "AAAA").toString(), "Signature")
        assertFalse(signed.contains("AAAA"))
        assertEquals("Signature", QueueRules.readable("x", "not json", "Signature"))
        assertEquals(listOf("Case note: Jordan Example", "Case note, kept on this phone Dec 8", "Not accepted: Closed case", "Body"),
            offlineEntryLines("Case note: Jordan Example", "Case note", "Dec 8", "Closed case", "Body"))
        assertEquals(listOf("Hours", "Hours", "Waiting to send"), offlineEntryLines("Hours", "Hours", null, null, "Hours"))
        // The buttons name the entry.
        assertEquals("Copy the text of “Hours”", copyEntryLabel("Hours"))
        assertEquals("Discard “Hours”", discardEntryLabel("Hours"))
        val more = code("ui/MoreScreen.kt")
        assertTrue(more.contains("ListRow(offlineEntryLines(label, QueueRules.kind(item.optString(\"action\")), saved, err, text))"))
    }

    /* ---------- The home-screen widget and "Today's sessions" ---------- */

    private val utc = TimeZone.getTimeZone("UTC")
    private fun session(id: Int, start: String, end: String?, checked: String? = null, user: Int? = null) = JSONObject()
        .put("id", id).put("start_at", start).put("end_at", end ?: JSONObject.NULL).put("client", "Jordan Example").put("client_id", 4)
        .put("status", "Scheduled").put("checked_in_at", checked ?: JSONObject.NULL).apply { if (user != null) put("user_id", user) }
    private fun at(text: String) = java.text.SimpleDateFormat("yyyy-MM-dd HH:mm", java.util.Locale.US).apply { timeZone = utc }.parse(text)!!.time
    private val clock: (Long) -> String = { t -> java.text.SimpleDateFormat("HH:mm", java.util.Locale.US).apply { timeZone = utc }.format(java.util.Date(t)) }

    @Test fun theWidgetCountsTodayAndNeverNamesAClient() {
        val now = at("2026-12-08 09:00")
        val list = parseSchedule(JSONObject().put("sessions", JSONArray(listOf(
            session(1, "2026-12-08 08:00:00", "2026-12-08 08:30:00", checked = "2026-12-08 08:01:00"),
            session(2, "2026-12-08 10:00:00", "2026-12-08 11:00:00", user = 7),
            session(3, "2026-12-08 13:00:00", null, user = 8),          // a colleague's
            session(4, "2026-12-09 10:00:00", null),                    // tomorrow
        ))))
        val snap = TodayRules.fromSchedule(list, 7, "UTC", now, utc)
        assertEquals(2, snap.sessions.size)
        assertEquals("2 sessions today", TodayRules.countText(snap))
        assertEquals("Next at 10:00", TodayRules.nextText(snap, now, clock))
        assertEquals("Not checked in", TodayRules.checkedInText(snap, now))
        assertEquals("2 sessions today. Next at 10:00. Not checked in", TodayRules.spoken(snap, now, clock))
        assertEquals("2 sessions are scheduled today. The next one starts at 10:00.", TodayRules.summary(snap, now, clock))
        assertEquals("Started at 08:00", TodayRules.nextText(snap, at("2026-12-08 08:10"), clock))
        assertEquals("2 sessions are scheduled today. The current one started at 08:00, and it is checked in.", TodayRules.summary(snap, at("2026-12-08 08:10"), clock))
        assertEquals("All sessions have ended", TodayRules.nextText(snap, at("2026-12-08 12:00"), clock))
        assertEquals("2 sessions are scheduled today, and the last one has ended.", TodayRules.summary(snap, at("2026-12-08 12:00"), clock))
        // Kept as times and marks only: no name, no place, no id.
        val kept = snap.toJson()
        assertFalse(kept.contains("Jordan") || kept.contains("client"))
        assertEquals(snap, TodaySnapshot.fromJson(kept))
        // Yesterday's day is not shown as today's.
        assertNull(TodayRules.current(snap, at("2026-12-09 00:05"), utc))
        assertEquals(TodayRules.NOT_LOADED, TodayRules.countText(null))
        assertNull(TodayRules.summary(null, now, clock))
        assertEquals("No sessions are scheduled today.", TodayRules.summary(TodaySnapshot("2026-12-08", emptyList(), now), now, clock))
        // It changes at the next start or end, or at midnight.
        assertEquals(at("2026-12-08 10:00"), TodayRules.nextChange(snap, now, utc))
        assertTrue(TodayRules.nextChange(snap, at("2026-12-08 12:00"), utc) > at("2026-12-08 23:59"))
    }

    @Test fun theWidgetOpensBehindTheLockAndGoesWithTheAccount() {
        val w = code("TodayWidget.kt")
        // Tapping it asks for "Today's sessions" through the same door as a shortcut: nothing opens until signed in and unlocked.
        assertTrue(w.contains("AppDestinations.intent(context, AppDestinations.TODAY)"))
        assertFalse(w.contains("clientName") || w.contains(".client"))
        val api = code("Api.kt")
        assertTrue(api.contains("TodayWidget.clear(appContext)"))
        assertTrue(api.substringAfter("fun clearIdentity").indexOf("TodayWidget.clear(appContext)") in 0..4000)
        assertTrue(api.contains("if (action == \"schedule\") try {"))
        val root = code("ui/RootScreen.kt")
        assertTrue(root.contains("org.casemanagement.app.TodayWidget.answer(appContext) ?: to.say"))
        val manifest = File(main, "AndroidManifest.xml").readText()
        val receiver = manifest.substringAfter("android:name=\".TodayWidgetProvider\"").substringBefore("</receiver>")
        assertTrue(receiver.contains("android:exported=\"false\""))
        assertTrue(receiver.contains("android.appwidget.action.APPWIDGET_UPDATE") && receiver.contains("@xml/widget_today_info"))
        val layout = File(main, "res/layout/widget_today.xml").readText()
        assertFalse("no invented sessions in the layout", Regex("android:text=\"[^@\"]").containsMatchIn(layout))
    }

    private fun colours(file: String): Map<String, String> = Regex("<color name=\"(\\w+)\">#([0-9A-Fa-f]{6,8})</color>").findAll(File(main, file).readText())
        .associate { it.groupValues[1] to it.groupValues[2].takeLast(6) }
    private fun luminance(hex: String): Double = listOf(0, 2, 4).map { hex.substring(it, it + 2).toInt(16) / 255.0 }
        .map { if (it <= 0.03928) it / 12.92 else ((it + 0.055) / 1.055).pow(2.4) }.let { (r, g, b) -> 0.2126 * r + 0.7152 * g + 0.0722 * b }
    private fun contrast(a: String, b: String): Double = (maxOf(luminance(a), luminance(b)) + 0.05) / (minOf(luminance(a), luminance(b)) + 0.05)

    @Test fun theWidgetTextIsSevenToOneInLightAndDark() {
        for (file in listOf("res/values/colors.xml", "res/values-night/colors.xml")) {
            val c = colours(file)
            for (name in listOf("widget_text", "widget_secondary", "widget_checked")) {
                val ratio = contrast(c.getValue(name), c.getValue("widget_background"))
                assertTrue("$name in $file is $ratio", ratio >= 7.0)
            }
        }
        // The widget's background is its own, opaque colour: the text never sits on the wallpaper.
        assertTrue(File(main, "res/drawable/widget_background.xml").readText().contains("@color/widget_background"))
    }

    /* ---------- The hands-free voice assistant ---------- */

    @Test fun thePauseAndTheTimeToStartTalking() {
        assertEquals(1800, VoiceRules.pauseMs(1800))
        assertEquals(0, VoiceRules.pauseMs(0))
        assertEquals(VoiceRules.DEFAULT_PAUSE_MS, VoiceRules.pauseMs(77))
        assertEquals(listOf("1800", "3000", "5000", "0"), VoiceRules.PAUSE_CHOICES.map { it.first })
        assertEquals(7000L, VoiceRules.startWindowMs(1800))
        assertEquals(15000L, VoiceRules.startWindowMs(5000))
        assertEquals("log two hours for Jordan", VoiceRules.joinHeard("log two hours ", " for Jordan"))
        assertEquals("yes", VoiceRules.joinHeard("", "yes"))
        assertEquals(180_000L, VoiceRules.UNATTENDED_MS)
    }

    @Test fun whoReadsAReplyAndWhenTheMicrophoneOpensAgain() {
        assertEquals(ReplyRoute.Reader, VoiceRules.replyRoute(speakAloud = true, screenReader = true, viaReader = true))
        assertEquals(ReplyRoute.Voice, VoiceRules.replyRoute(speakAloud = true, screenReader = true, viaReader = false))
        assertEquals(ReplyRoute.Reader, VoiceRules.replyRoute(speakAloud = false, screenReader = true, viaReader = false))
        assertEquals(ReplyRoute.Voice, VoiceRules.replyRoute(speakAloud = true, screenReader = false, viaReader = true))
        assertEquals(ReplyRoute.Shown, VoiceRules.replyRoute(speakAloud = false, screenReader = false, viaReader = true))
        // Hands-free listens again after a reply; a typed turn or an ended loop does not.
        assertTrue(VoiceRules.relisten(endLoop = false, typedTurn = false, awaiting = false, handsFree = true, viaReader = false))
        assertFalse(VoiceRules.relisten(endLoop = false, typedTurn = false, awaiting = false, handsFree = false, viaReader = false))
        assertFalse(VoiceRules.relisten(endLoop = false, typedTurn = true, awaiting = false, handsFree = true, viaReader = false))
        assertFalse(VoiceRules.relisten(endLoop = true, typedTurn = false, awaiting = true, handsFree = true, viaReader = false))
        // A yes or no is listened for, except when the screen reader read the question (the microphone would hear it).
        assertTrue(VoiceRules.relisten(endLoop = false, typedTurn = false, awaiting = true, handsFree = false, viaReader = false))
        assertFalse(VoiceRules.relisten(endLoop = false, typedTurn = false, awaiting = true, handsFree = true, viaReader = true))
        assertTrue(VoiceRules.readerWaitMs("Okay.") >= 2500L)
        assertEquals(60_000L, VoiceRules.readerWaitMs("x".repeat(5000)))
    }

    @Test fun theVoiceButtonsSayWhatTheyDoAndNeverAnAnswerWord() {
        assertEquals("Start listening", VoiceRules.micLabel(VoicePhase.Idle, awaiting = false))
        assertEquals("Stop listening and send", VoiceRules.micLabel(VoicePhase.Listening, awaiting = false))
        assertEquals("Stop speaking and listen", VoiceRules.micLabel(VoicePhase.Speaking, awaiting = false))
        val names = listOf(VoiceRules.acceptLabel(false), VoiceRules.acceptLabel(true), VoiceRules.DECLINE_LABEL,
            VoiceRules.micLabel(VoicePhase.Confirming, true), VoiceRules.micLabel(VoicePhase.Idle, true))
        // Read by TalkBack into an open microphone, none of them is heard as a yes or a no.
        names.forEach { assertNull(it, org.casemanagement.app.ui.yesOrNo(it)) }
        // "Stop", if it were heard, is never a yes: at worst a waiting write is cancelled, never saved.
        assertEquals("Stop", VoiceRules.STOP_LABEL)
        assertTrue(org.casemanagement.app.ui.yesOrNo(VoiceRules.STOP_LABEL) != "yes")
        assertEquals("You said: log an hour", VoiceRules.rowText("user", "log an hour"))
        assertEquals("Assistant said: Done.", VoiceRules.rowText("assistant", "Done."))
    }

    @Test fun theAssistantKnowsTheClientAndTheTrackItWasOpenedFrom() {
        assertNull(VoiceRules.contextParams(0, "-", 0, ""))
        assertNull(VoiceRules.contextSpoken(0, "-", ""))
        val p = VoiceRules.contextParams(4, "Jordan Example", 9, "Screen reader basics")!!
        assertEquals(4, p.optInt("client_id")); assertEquals(9, p.optInt("track_id")); assertEquals("Screen reader basics", p.optString("track_title"))
        assertFalse(VoiceRules.contextParams(4, "Jordan Example", 0, "")!!.has("track_id"))
        assertEquals("I'm looking at Jordan Example's record, on the training track Screen reader basics.", VoiceRules.contextSpoken(4, "Jordan Example", "Screen reader basics"))
        assertEquals("voice/4/Jordan+Example?track=9&title=Screen+reader+basics", VoiceRules.route(4, "Jordan Example", 9, "Screen reader basics") { it.replace(" ", "+") })
        assertEquals("voice/0/-", VoiceRules.route(0, "") { it })
        val voice = code("ui/VoiceScreen.kt")
        assertTrue(voice.contains("VoiceRules.contextParams(clientId, clientName, trackId, trackTitle)?.let { body.put(\"context\", it) }"))
        assertTrue(code("ui/RootScreen.kt").contains("composable(\"voice/{clientId}/{name}?track={track}&title={title}\""))
        assertTrue(code("ui/DashboardScreen.kt").contains("SecondaryButton(\"Voice assistant\") { nav.navigate(\"voice/0/-\") }"))
    }

    @Test fun theAssistantListensInTheAppAndAsksForTheMicrophoneOnlyOnATap() {
        val voice = code("ui/VoiceScreen.kt")
        // In the app: the phone's speech screen is not started any more.
        assertFalse(voice.contains("ACTION_RECOGNIZE_SPEECH") || voice.contains("StartActivityForResult"))
        // On the phone when it can be (as the iPhone app), and nothing is recorded or kept.
        assertTrue(voice.indexOf("SpeechRecognizer.createOnDeviceSpeechRecognizer(app)") in 1 until voice.indexOf("SpeechRecognizer.createSpeechRecognizer(app)"))
        assertTrue(voice.contains("OnDeviceSpeech.request(app, \"en-US\")"))
        assertFalse(voice.contains("MediaRecorder") || voice.contains("AudioRecord") || voice.contains("FileOutputStream"))
        // The phone asks once, from the app's own explanation, which only a press of the microphone button opens.
        assertEquals(1, Regex("permission\\.launch\\(").findAll(voice).count())
        assertTrue(voice.substringAfter("if (c.askPermission) Confirm(VoiceRules.PERMISSION_TITLE, VoiceRules.PERMISSION_TEXT").contains("permission.launch(Manifest.permission.RECORD_AUDIO)"))
        assertEquals(1, Regex("askPermission = true").findAll(voice).count())
        assertTrue(voice.contains("if (fromTap) askPermission = true"))
        assertTrue(voice.contains("if (!VoiceRules.opensWhenOpened(c.autoListen, spokenFeedbackOn(context)) || !c.micAllowed()"))
        // It stops when the app is left, when it locks, and when headphones go.
        assertTrue(voice.contains("Lifecycle.Event.ON_STOP) c.quiet()"))
        assertTrue(voice.contains("LaunchedEffect(locked) { if (locked) c.quiet() }"))
        assertTrue(voice.contains("AudioManager.ACTION_AUDIO_BECOMING_NOISY"))
        // A write goes only after a yes, and its outcome is never dropped with the screen.
        assertTrue(voice.contains("\"yes\" -> { pending = null; execute(p) }"))
        assertTrue(voice.contains("api.scope.launch {"))
        // The listening options are in My account too.
        assertTrue(code("ui/MoreScreen.kt").contains("if (api.aiHas(\"voice\") && api.can(\"clients\")) VoiceOptionsSection()"))
    }

    /* ---------- Smaller parity items ---------- */

    @Test fun atServicesTheCalendarLinkAndTheIntakeContext() {
        assertTrue(atServicesShown { it == "equipment" })
        assertTrue(atServicesShown { it == "billing" })
        assertFalse(atServicesShown { it == "referrals" })
        assertEquals("webcal://example.test/calendar.php?token=abc", webcalAddress("https://example.test/calendar.php?token=abc"))
        assertNull(webcalAddress("http://example.test/calendar.php"))
        assertNull(webcalAddress(""))
        val ai = code("ui/AiScreens.kt")
        assertTrue(ai.contains("Field(\"Work or education context\", workContext"))
        assertTrue(ai.contains(".put(\"context\", workContext.trim())"))
        assertTrue(ai.contains("var workContext by rememberSaveable"))
    }
}
