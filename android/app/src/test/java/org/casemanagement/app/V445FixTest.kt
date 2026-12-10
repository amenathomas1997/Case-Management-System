package org.casemanagement.app

import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancelAndJoin
import kotlinx.coroutines.launch
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.withTimeout
import org.casemanagement.app.ui.AdminNav
import org.casemanagement.app.ui.CHANGED_ELSEWHERE
import org.casemanagement.app.ui.CHECK_IN_TEXT
import org.casemanagement.app.ui.CONSENT_NOT_LOADED
import org.casemanagement.app.ui.DRAFT_BASE_PREFIX
import org.casemanagement.app.ui.DraftStore
import org.casemanagement.app.ui.Flash
import org.casemanagement.app.ui.FocusRingRules
import org.casemanagement.app.ui.FOCUS_RING_INNER_DP
import org.casemanagement.app.ui.FOCUS_RING_OUTER_DP
import org.casemanagement.app.ui.LoadWords
import org.casemanagement.app.ui.ScreenTitles
import org.casemanagement.app.ui.SpokenRules
import org.casemanagement.app.ui.VoiceRules
import org.casemanagement.app.ui.checkInTitle
import org.casemanagement.app.ui.consentReadFailed
import org.casemanagement.app.ui.finishTogether
import org.casemanagement.app.ui.fullMonths
import org.casemanagement.app.ui.hoursDraftMovesFrom
import org.casemanagement.app.ui.leftOutcomeText
import org.casemanagement.app.ui.mergeDraft
import org.casemanagement.app.ui.momentWords
import org.casemanagement.app.ui.referralYes
import org.casemanagement.app.ui.removeReplacedPhoto
import org.casemanagement.app.ui.sendToSignTitle
import org.casemanagement.app.ui.shortDate
import org.casemanagement.app.ui.signableUntilWords
import org.casemanagement.app.ui.takenPhotoName
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Test
import java.io.File
import java.util.TimeZone
import java.util.concurrent.atomic.AtomicInteger

/** 4.45.0, after the first audit round: the rules behind the fixes, each as it is used by the screens. Made-up names only. */
class V445FixTest {
    private val app = File("src/main/java/org/casemanagement/app")
    private fun source(name: String) = File(app, name).readText()
    private fun code(text: String) = text.replace(Regex("/\\*[\\s\\S]*?\\*/"), "").lines().joinToString("\n") { it.substringBefore("//") }

    /* ---------- A form left while it saves leaves no draft to save twice ---------- */

    @Test fun aSaveAndItsDraftFinishTogetherWhenTheFormStays() = runBlocking {
        val outlives = CoroutineScope(SupervisorJob() + Dispatchers.Default)
        val cleared = AtomicInteger()
        val left = AtomicInteger()
        val r = finishTogether(outlives, { "saved" }, { cleared.incrementAndGet() }) { _, _ -> left.incrementAndGet() }
        assertEquals("saved", r)
        // The draft was removed by the time the form hears the result, and nothing is said twice: the form says it itself.
        assertEquals(1, cleared.get()); assertEquals(0, left.get())
    }

    @Test fun leavingTheFormNeitherStopsTheSaveNorKeepsItsDraft() = runBlocking {
        val outlives = CoroutineScope(SupervisorJob() + Dispatchers.Default)
        val started = CompletableDeferred<Unit>()
        val serverAnswers = CompletableDeferred<Unit>()
        val cleared = AtomicInteger()
        val told = CompletableDeferred<Pair<String?, Throwable?>>()
        // The screen's own coroutine: it goes when the person leaves (Back and "Leave", a tab, a reminder).
        val screen = launch(Dispatchers.Default) {
            finishTogether(outlives, { started.complete(Unit); serverAnswers.await(); "saved" }, { cleared.incrementAndGet() }) { r, f -> told.complete(r to f) }
            fail("the form was left: it does not hear the result")
        }
        started.await()
        screen.cancelAndJoin()
        // Still on its way: the draft is still there (it is what a retry would send, with its key).
        assertEquals(0, cleared.get()); assertFalse(told.isCompleted)
        serverAnswers.complete(Unit)
        val (result, failure) = withTimeout(5_000) { told.await() }
        // Saved: the draft went with it, once, and the outcome is said where the person is now.
        assertEquals("saved", result); assertNull(failure); assertEquals(1, cleared.get())
    }

    @Test fun aSaveThatFailsKeepsItsDraft() = runBlocking {
        val outlives = CoroutineScope(SupervisorJob() + Dispatchers.Default)
        val cleared = AtomicInteger()
        try {
            finishTogether<String>(outlives, { throw ApiException("Refused: the track is closed.", 422) }, { cleared.incrementAndGet() })
            fail("a refusal reaches the form")
        } catch (e: ApiException) { assertEquals(422, e.status) }
        assertEquals(0, cleared.get())
        // Left before a failure: the draft stays, and the failure is said where the person is now.
        val started = CompletableDeferred<Unit>()
        val serverAnswers = CompletableDeferred<Unit>()
        val told = CompletableDeferred<Pair<String?, Throwable?>>()
        val screen = launch(Dispatchers.Default) {
            finishTogether<String>(outlives, { started.complete(Unit); serverAnswers.await(); throw ApiException("No answer.", 0, network = true) },
                { cleared.incrementAndGet() }) { r, f -> told.complete(r to f) }
        }
        started.await(); screen.cancelAndJoin(); serverAnswers.complete(Unit)
        val (result, failure) = withTimeout(5_000) { told.await() }
        assertNull(result); assertTrue(failure is ApiException); assertEquals(0, cleared.get())
        // The scope that outlives the screen is still usable after a failed save.
        assertEquals("next", finishTogether(outlives, { "next" }, { }))
    }

    @Test fun whatIsSaidAboutASaveWhoseFormWasLeft() {
        assertEquals("“Case note: Pat Example”: Saved.", leftOutcomeText("Case note: Pat Example", "Saved.", null))
        assertEquals("“Case note: Pat Example” was not saved: The track is closed.", leftOutcomeText("Case note: Pat Example", null, ApiException("The track is closed.", 422)))
        val lost = leftOutcomeText("Case note: Pat Example", null, ApiException(unknownOutcome("the note"), 0, network = true))!!
        assertTrue(lost.startsWith("“Case note: Pat Example”: The connection dropped")); assertTrue(lost.contains("it will not be saved twice"))
        assertNull(leftOutcomeText("Case note: Pat Example", "", null))
        // Said by itself, it never takes focus, and it stays when the next screen opens in the same moment.
        Flash.say("“Case note: Pat Example”: Saved.", now = 10_000, here = true)
        assertTrue(Flash.live); assertTrue(Flash.keptOnOpen(10_000 + Flash.SAID_JUST_NOW_MS - 1)); assertFalse(Flash.keptOnOpen(10_000 + Flash.SAID_JUST_NOW_MS))
        Flash.message = null; Flash.live = false
    }

    @Test fun theRetryKeyStaysWithTheDraftForTheSameContentOnly() {
        val now = 1_800_000_000_000L
        val fields = mapOf("subject" to "Session on Oct 20", "body" to "Pat used the cane on the stairs.")
        // The same content sent again (the form was left mid-save, or the app closed): the same key, so the server saves it once.
        val first = retryKey("", "add_note" + fields) { "key-1" }
        assertEquals("key-1", retryKeyId(first))
        val stored = DraftStore.encode(fields, now, first)!!
        assertEquals(fields, DraftStore.decode(stored, now + 60_000))
        val kept = DraftStore.retryOf(stored, now + 60_000)
        assertEquals(first, kept)
        assertEquals(first, retryKey(kept, "add_note" + fields) { "key-2" })
        // Anything changed first: a new key (it is a different entry now).
        val changed = retryKey(kept, "add_note" + (fields + ("body" to "Pat used the cane on the stairs and the kerb."))) { "key-2" }
        assertEquals("key-2", retryKeyId(changed)); assertNotEquals(first, changed)
        // No key is kept with a draft that has none, or with a draft too old to restore; nothing typed and no key keeps nothing.
        assertEquals("", DraftStore.retryOf(DraftStore.encode(fields, now)!!, now))
        assertNull(DraftStore.encode(mapOf("body" to " "), now))
        // Round 2: with nothing typed, a retry key is kept alone (a renewal sent with the details already on record): no text is restored from it.
        val alone = DraftStore.encode(mapOf("body" to " "), now, first)!!
        assertEquals(first, DraftStore.retryOf(alone, now + 60_000)); assertNull(DraftStore.decode(alone, now + 60_000))
        assertEquals("", DraftStore.retryOf(stored, now + DraftStore.MAX_AGE_MS + 1))
        assertEquals("", DraftStore.retryOf("not json", now))
    }

    @Test fun everyFormThatKeepsADraftClearsItWithTheSave() {
        // The draft is removed by the save itself (settled), never by the screen after the save returned.
        val afterSave = Regex("(saveOrQueue|writeAndSettle|callOnce|api\\.call)\\([^\\n]*\\)\\s*\\n\\s*(draft|entry|mine|sentDraft)\\.clear\\(\\)")
        File(app, "ui").listFiles()!!.filter { it.name.endsWith(".kt") }.forEach { f ->
            assertFalse(f.name + " clears a draft after its save returned", afterSave.containsMatchIn(code(f.readText())))
        }
        val saving = source("ui/Saving.kt")
        assertTrue(saving.contains("return finishTogether(api.scope, { sendOrKeep("))
        assertTrue(saving.contains("return finishTogether(scope, write, settled)"))
        // "Still saving. Leave anyway?" only leaves: it stops nothing.
        val hold = saving.substringAfter("fun HoldBackWhileSaving")
        assertFalse(hold.contains(".cancel(")); assertEquals("The save will finish even if you leave this screen.", org.casemanagement.app.ui.STILL_SAVING_TEXT)
        listOf("ui/ClientsScreen.kt", "ui/EquipmentScreen.kt", "ui/ReportsScreens.kt", "ui/V436Screens.kt", "ui/TrackScreen.kt", "ui/ClientQuizzes.kt", "ui/TasksScreen.kt").forEach { name ->
            assertTrue(name, source(name).contains("settled = {"))
        }
    }

    @Test fun aDraftOfAnEditDoesNotUndoAChangeMadeElsewhereUnsaid() {
        val was = DRAFT_BASE_PREFIX
        // Typed in "details" only, while the title was "Call the school"; meanwhile the title was changed on the website.
        val draft = mapOf("title" to "Call the school", "details" to "Ask for the timetable", was + "title" to "Call the school", was + "details" to "")
        val m = mergeDraft(draft, mapOf("title" to "Call the school office", "details" to ""))
        assertEquals("Call the school office", m.fields["title"])       // not put back to the old title
        assertEquals("Ask for the timetable", m.fields["details"])      // typed text is never dropped
        assertFalse(m.conflict)
        // The same box changed here and elsewhere: what was typed is shown, and the form says so, each time it opens.
        val both = mergeDraft(mapOf("title" to "Call the school today", was + "title" to "Call the school"), mapOf("title" to "Call the school office"))
        assertEquals("Call the school today", both.fields["title"]); assertTrue(both.conflict)
        assertEquals("Call the school", both.base[was + "title"])
        assertTrue(mergeDraft(both.fields + both.base, mapOf("title" to "Call the school office")).conflict)
        // Nothing changed elsewhere, or the same change made in both places: no warning.
        assertFalse(mergeDraft(mapOf("title" to "New", was + "title" to "Old"), mapOf("title" to "Old")).conflict)
        assertFalse(mergeDraft(mapOf("title" to "New", was + "title" to "Old"), mapOf("title" to "New")).conflict)
        // A draft from before this version (no "as it was" values) is put back as it is.
        val old = mergeDraft(mapOf("title" to "Typed"), mapOf("title" to "Saved", "details" to "Saved details"))
        assertEquals("Typed", old.fields["title"]); assertEquals("Saved details", old.fields["details"]); assertFalse(old.conflict)
        assertTrue(CHANGED_ELSEWHERE.contains("changed somewhere else"))
        listOf("ui/V436Screens.kt", "ui/ReportsScreens.kt", "ui/ClientsScreen.kt").forEach { assertTrue(it, source(it).contains("if (merged.conflict) CHANGED_ELSEWHERE")) }
    }

    @Test fun logHoursRemovesTheEntryOfTheTrackItReallyLeft() {
        assertEquals(4, hoursDraftMovesFrom(before = 4, last = 4, now = 9))
        // By way of "Choose…" (0): the track chosen before that.
        assertEquals(4, hoursDraftMovesFrom(before = 0, last = 4, now = 9))
        assertEquals(0, hoursDraftMovesFrom(before = 0, last = 4, now = 4))
        assertEquals(0, hoursDraftMovesFrom(before = 0, last = 0, now = 9))
    }

    /* ---------- Photos ---------- */

    @Test fun aPhotoTakenAgainKeepsTheNewPhoto() {
        val folder = File(System.getProperty("java.io.tmpdir"), "cms-camera-" + System.nanoTime()).apply { mkdirs() }
        try {
            val first = File(folder, "photo_20261208_143005.jpg").apply { writeText("one") }
            val second = File(folder, "photo_20261208_143110.jpg").apply { writeText("two") }
            assertEquals("photo_20261208_143005.jpg", takenPhotoName("/docs/camera/photo_20261208_143005.jpg"))
            assertTrue(removeReplacedPhoto(folder, "/docs/camera/" + first.name, "/docs/camera/" + second.name))
            assertFalse(first.exists()); assertTrue(second.exists()); assertEquals("two", second.readText())
            // The same photo again, a file that is not one of the app's photos, or a path that climbs out: nothing is removed.
            assertFalse(removeReplacedPhoto(folder, "/docs/camera/" + second.name, "/docs/camera/" + second.name))
            assertFalse(removeReplacedPhoto(folder, "/storage/emulated/0/Download/report.pdf", "/docs/camera/" + second.name))
            assertNull(takenPhotoName("/docs/camera/photo_../../secret.jpg")); assertNull(takenPhotoName("/docs/camera/photo_1.jpg/../x")); assertNull(takenPhotoName(null))
            assertTrue(second.exists())
            // A refused photo (no replacement) is removed by itself.
            assertTrue(removeReplacedPhoto(folder, "/docs/camera/" + second.name, null)); assertFalse(second.exists())
        } finally { folder.deleteRecursively() }
        val upload = source("ui/SignatureAndUpload.kt")
        assertTrue(upload.contains("deleteTakenPhoto(api, fileUri, replacedBy = uri)"))
    }

    /* ---------- Administration ---------- */

    @Test fun softwareUpdateSendsTheVersionThatWasConfirmed() {
        val confirmed = UpdateRules.confirmedStep("install", " 9.9.9 ", haveBackup = true)
        assertEquals(ConfirmedStep("install", "9.9.9", true), confirmed)
        val body = UpdateRules.stepBody(confirmed)
        assertEquals("9.9.9", body.getString("version")); assertTrue(body.getBoolean("have_backup")); assertTrue(body.getBoolean("confirm"))
        // A restore names no version and no tick.
        val restore = UpdateRules.stepBody(UpdateRules.confirmedStep("restore", "9.9.9", haveBackup = true))
        assertFalse(restore.has("version")); assertFalse(restore.has("have_backup")); assertEquals("restore", restore.getString("step"))
        val s = source("ui/AdminUpdateScreen.kt")
        // Taken at the yes and carried through the proof of identity: never read again from a screen the lock emptied.
        assertTrue(s.contains("m.start(api, \"install\", pkg.version)"))
        assertTrue(s.contains("val confirmed = UpdateRules.confirmedStep(step, version, haveBackup)"))
        assertTrue(s.contains("proved = { np -> noteProof(np); run(api, confirmed, retried = true) }"))
        assertFalse(code(s).substringAfter("private fun run(").substringBefore("fun lock()").contains("update?.pkg?.version"))
        assertEquals("Checking for a new version…", UpdateRules.simpleWait("check")); assertEquals(UpdateRules.DOWNLOADING, UpdateRules.simpleWait("download"))
        assertNull(UpdateRules.simpleWait("install")); assertNull(UpdateRules.simpleWait(null))
    }

    @Test fun administrationSmallRules() {
        // A link's number starts somewhere else each time the app starts, and never overflows.
        val a = AdminNav.base(1_800_000_123_000L); val b = AdminNav.base(1_800_000_124_000L)
        assertNotEquals(a, b); assertTrue(a > 0 && a % 100 == 0); assertTrue(AdminNav.base(Long.MAX_VALUE) in 0..2_000_000_000)
        // A time typed before the date waits; a date alone is midnight.
        assertEquals("", AdminRules.dateTime("", "14:30")); assertEquals("2026-12-08T14:30", AdminRules.dateTime("2026-12-08", "14:30"))
        assertEquals("2026-12-08T00:00", AdminRules.dateTime("2026-12-08", ""))
        assertFalse(source("ui/AdminScreens.kt").contains("rememberSaveable"))
        // Each tick box of a group says which field it belongs to.
        assertEquals("Reminder days: Monday", AdminRules.tickSpoken("Reminder days:", "Monday", required = false))
        assertEquals("Reminder days (required): Monday", AdminRules.tickSpoken("Reminder days", "Monday", required = true))
        // A destructive action with no question of its own names what it is about.
        val plain = AdminAction("Delete", "delete", "1", "danger", null, false, false, false, null, null)
        assertEquals("Delete: Front desk tablet?", AdminRules.confirmTitle(plain, "Front desk tablet"))
        assertEquals("Delete?", AdminRules.confirmTitle(plain))
        val named = AdminAction("Delete Front desk tablet", "delete", "1", "danger", null, false, false, false, null, null)
        assertEquals("Delete Front desk tablet?", AdminRules.confirmTitle(named, "Front desk tablet"))
    }

    /* ---------- The voice assistant ---------- */

    @Test fun theMicrophoneWaitsForItsButtonWhileAScreenReaderSpeaks() {
        // With TalkBack (or any service that speaks) on, the microphone never opens by itself, whatever the setting.
        assertFalse(VoiceRules.opensWhenOpened(autoListen = true, spokenFeedback = true))
        assertFalse(VoiceRules.opensWhenOpened(autoListen = false, spokenFeedback = true))
        // Without one, the person's setting decides.
        assertTrue(VoiceRules.opensWhenOpened(autoListen = true, spokenFeedback = false))
        assertFalse(VoiceRules.opensWhenOpened(autoListen = false, spokenFeedback = false))
        // After a reply the screen reader read, it never reopens on a guess of when the reading ended: not for a question, not hands-free.
        assertFalse(VoiceRules.relisten(endLoop = false, typedTurn = false, awaiting = true, handsFree = true, viaReader = true))
        assertTrue(VoiceRules.relisten(endLoop = false, typedTurn = false, awaiting = true, handsFree = false, viaReader = false))
        assertTrue(VoiceRules.relisten(endLoop = false, typedTurn = false, awaiting = false, handsFree = true, viaReader = false))
        assertFalse(VoiceRules.relisten(endLoop = true, typedTurn = false, awaiting = true, handsFree = true, viaReader = false))
        assertFalse(VoiceRules.relisten(endLoop = false, typedTurn = true, awaiting = true, handsFree = true, viaReader = false))
        // Both settings say so in their own label (no extra stop).
        assertTrue(VoiceRules.AUTO_LISTEN_LABEL.contains("with a screen reader on, it waits for the microphone button"))
        assertTrue(VoiceRules.VIA_READER_LABEL.contains("waits for its button"))
        val voice = source("ui/VoiceScreen.kt")
        // Checked when the assistant opens and again after its short wait; "I didn't hear anything" is said, and takes no focus.
        assertEquals(2, Regex("VoiceRules\\.opensWhenOpened\\(c\\.autoListen, spokenFeedbackOn\\(context\\)\\)").findAll(voice).count())
        assertTrue(voice.contains("quietNote"))
        val aaa = source("ui/Aaa.kt")
        assertTrue(aaa.contains("isTouchExplorationEnabled")); assertTrue(aaa.contains("FEEDBACK_SPOKEN"))
    }

    /* ---------- Recording ---------- */

    @Test fun aRecordingThatPausesOrStopsIsSaidOnceWhereverThePersonIs() {
        val stop = RecorderEvent(3, "rec-1", "stopped", "Recording stopped because the 6-hour limit was reached.", done = false, byPanel = true)
        // On another screen: said there, once.
        assertTrue(RecordingNewsRules.saysHere(stop, saidKey = 2, panelFor = null))
        assertFalse(RecordingNewsRules.saysHere(stop, saidKey = 3, panelFor = null))
        // On the note form, its own panel says it; another recording's panel does not count.
        assertFalse(RecordingNewsRules.saysHere(stop, saidKey = 2, panelFor = "rec-1"))
        assertTrue(RecordingNewsRules.saysHere(stop, saidKey = 2, panelFor = "rec-2"))
        // A notification already said it while the app was away, or the person pressed Pause on the notification: nothing more.
        assertFalse(RecordingNewsRules.saysHere(stop.copy(done = true), saidKey = 2, panelFor = null))
        assertTrue(RecordingNewsRules.doneWhenRaised(away = true, alertIfAway = true, posted = true))
        assertFalse(RecordingNewsRules.doneWhenRaised(away = true, alertIfAway = true, posted = false))   // notifications are off: said on return
        assertTrue(RecordingNewsRules.doneWhenRaised(away = true, alertIfAway = false, posted = false))
        assertFalse(RecordingNewsRules.doneWhenRaised(away = false, alertIfAway = true, posted = false))
        val service = source("RecordingService.kt")
        // The alert names no client, and every stop says why.
        assertTrue(service.contains("session_recording_alerts"))
        assertTrue(RecordingRules.INTERRUPTED.contains("because a call or another app took the microphone"))
        assertTrue(source("ui/RootScreen.kt").contains("RecordingNews()"))
    }

    @Test fun theSixHourLimitIsSaidBeforeAndWarnedAbout() {
        assertEquals("One recording can be up to 6 hours long.", RecordingRules.LIMIT_TEXT)
        assertTrue(RecordingRules.consentText(30).endsWith("deleted after 30 days. " + RecordingRules.LIMIT_TEXT))
        val limit = RecordingRules.MAX_SECONDS
        assertFalse(RecordingRules.warnNow(limit - 601)); assertTrue(RecordingRules.warnNow(limit - 600)); assertTrue(RecordingRules.warnNow(limit - 1))
        assertFalse(RecordingRules.warnNow(limit))
        assertTrue(RecordingRules.RECORD_MORE.contains("save this note, then record again in a new note"))
        // "Recording started." waits for the spoken notice only when a screen reader would talk over it.
        assertTrue(RecordingRules.waitsForNotice(spokenNotice = true, screenReader = true))
        assertFalse(RecordingRules.waitsForNotice(spokenNotice = false, screenReader = true)); assertFalse(RecordingRules.waitsForNotice(spokenNotice = true, screenReader = false))
        // One player at a time: a play that was overtaken stops.
        assertTrue(PlayTurns.mine(4, 4)); assertFalse(PlayTurns.mine(5, 4))
        // Nothing about the recording goes anywhere new: still no upload of sound.
        val service = code(source("RecordingService.kt"))
        assertFalse(service.contains("api.call(") || service.contains("postWithFile") || service.contains("HttpURLConnection"))
    }

    /* ---------- What is said, once ---------- */

    @Test fun finishedLoadingOnlyAfterAWaitThatWasSaid() {
        assertTrue(LoadWords.saysFinished(firstLoad = true, waitSaid = true, ok = true))
        assertFalse(LoadWords.saysFinished(firstLoad = true, waitSaid = false, ok = true))    // quick: nothing was said, nothing to finish
        assertFalse(LoadWords.saysFinished(firstLoad = false, waitSaid = true, ok = true))    // a read again after an action: its own result only
        assertFalse(LoadWords.saysFinished(firstLoad = true, waitSaid = true, ok = false))    // the error is said instead
        assertEquals("Loading clients…", LoadWords.wait("clients")); assertEquals("Finished loading clients.", LoadWords.finished("clients"))
    }

    @Test fun oneStatusLineSaysEachMessageOnceInTheWindowInFront() {
        val screen = Any(); val dialog = Any()
        // Said while the dialog is in front: read there, and not again by the screen under it when the dialog closes.
        assertTrue(SpokenRules.shows(dialog, front = dialog, saidIn = dialog))
        assertFalse(SpokenRules.shows(screen, front = dialog, saidIn = dialog))
        assertFalse(SpokenRules.shows(screen, front = screen, saidIn = dialog))
        assertEquals("Saved.", SpokenRules.words("  Saved. ")); assertNull(SpokenRules.words("  ")); assertNull(SpokenRules.words(null))
        // Round 2 (W2-4): no message leaves the line after a fixed time any more; the next one waits long enough for it to be read.
        assertTrue(SpokenRules.GAP_MS > 0 && SpokenRules.MIN_SHOWN_MS >= 300 && SpokenRules.HOLD_LEAST_MS >= 2_000)
        // The deprecated announcement call is gone from the app, and every window has the line.
        app.walkTopDown().filter { it.isFile && it.name.endsWith(".kt") }.forEach { f -> assertFalse(f.name, f.readText().contains("announceForAccessibility(")) }
        listOf("ui/RootScreen.kt", "ui/LockAware.kt", "ui/LoginScreen.kt", "ui/SignaturesScreen.kt").forEach { assertTrue(it, source(it).contains("SpokenLine(")) }
        val aaa = source("ui/Aaa.kt")
        assertTrue(aaa.contains("liveRegion = LiveRegionMode.Polite"))
    }

    @Test fun theTitleWaitsForARecordsOwnName() {
        assertTrue(ScreenTitles.waitsForName("client/{id}"))
        assertFalse(ScreenTitles.waitsForName("clients")); assertFalse(ScreenTitles.waitsForName(null))
        assertTrue(ScreenTitles.NAME_WAIT_MS in 1000L..2000L)
    }

    @Test fun theFocusRingStaysOffTheWords() {
        val outer = FOCUS_RING_OUTER_DP.toFloat(); val inner = FOCUS_RING_INNER_DP.toFloat()
        // Text and fields: the ring is outside on every side, so it covers nothing of the control.
        assertEquals((outer + inner) to (outer + inner), FocusRingRules.outerEdge(outer, inner, outX = true, outY = true, width = 200f, height = 48f))
        assertEquals(0f, FocusRingRules.covers(outer, inner, outside = true))
        // A row in a list: outside to the left and right (where the words start), inside above and below (rows touch).
        assertEquals((outer + inner) to 0f, FocusRingRules.outerEdge(outer, inner, outX = true, outY = false, width = 200f, height = 48f))
        // Inside (a button, a tab): it takes the ring's whole width from each edge, and is not drawn in a control too small for it.
        assertEquals(outer + inner, FocusRingRules.covers(outer, inner, outside = false))
        assertNull(FocusRingRules.outerEdge(outer, inner, outX = false, outY = false, width = 2 * (outer + inner), height = 48f))
        // At least 2dp of each colour: the size 2.4.13 asks for.
        assertTrue(outer >= 2f && inner >= 2f)
        val common = source("ui/Common.kt")
        assertTrue(common.contains(".focusRingRow()"))
    }

    /* ---------- Languages ---------- */

    @Test fun typedTextCarriesItsLanguageAndTheLabelStaysInTheAppLanguage() {
        val common = source("ui/Common.kt")
        assertTrue(common.contains("valueLang: String? = null")); assertTrue(common.contains("data class InLanguage(val lang: String)"))
        val quizzes = source("ui/ClientQuizzes.kt")
        // Title, introduction, question, each answer and the explanation of a Spanish quiz.
        assertTrue(Regex("valueLang = ").findAll(quizzes).count() >= 5)
        assertTrue(source("ui/V437Screens.kt").contains("valueLang = if (lang == \"es\") \"es\" else null"))
        assertTrue(source("ui/AdminScreens.kt").contains("valueLang = f.lang"))
    }

    /* ---------- Dates in full words ---------- */

    @Test fun datesAreWrittenAndReadInFull() {
        assertEquals("October 3, 2026", shortDate("2026-10-03")); assertEquals("May 9, 2026", shortDate("2026-05-09 14:30:00"))
        assertEquals("soon", shortDate("soon")); assertEquals("", shortDate(null))
        val utc = TimeZone.getTimeZone("UTC")
        // Tuesday 8 December 2026, 14:05 UTC.
        val at = 1_796_738_700_000L
        assertEquals("Tuesday, December 8, 2026, 2:05 PM", momentWords(at, utc))
        assertEquals("Can be signed for two days after it was prepared: until Thursday, December 10, 2026, 2:05 PM", signableUntilWords(at, utc))
        // The note's title says the month in full; the subject saved with the note keeps its form.
        assertEquals("Session on Oct 20", sessionNoteSubject(null, "2026-10-20"))
        assertEquals("Case note for Pat Example, session on October 20", sessionNoteTitle("Pat Example", "Session on Oct 20"))
        assertEquals("Session on September 5", fullMonths("Session on Sept. 5")); assertEquals("20 October", fullMonths("20 Oct"))
        assertEquals("Session on May 5", fullMonths("Session on May 5"))
        // Only a month beside its day: a name or a word is left alone.
        assertEquals("Jan Example", fullMonths("Jan Example")); assertEquals("Mar the surface", fullMonths("Mar the surface"))
        assertEquals("Decide by October 3", fullMonths("Decide by Oct 3"))
        // No short month or "medium" date is built anywhere in the app any more, except the saved subject.
        app.walkTopDown().filter { it.isFile && it.name.endsWith(".kt") }.forEach { f ->
            val text = code(f.readText())
            assertFalse(f.name, text.contains("DateFormat.MEDIUM"))
            if (f.name != "SessionNote.kt") assertFalse(f.name, Regex("\"[^\"\\n]*\\bMMM\\b[^\"\\n]*\"").containsMatchIn(text))
        }
    }

    /* ---------- Asked first, by name ---------- */

    @Test fun whatCannotBeTakenBackAsksFirstAndNamesIt() {
        assertEquals("Check in Pat Example for the 2:30 PM session now?", checkInTitle("Pat Example", "2:30 PM"))
        assertEquals("Check in this client now?", checkInTitle("", ""))
        assertTrue(CHECK_IN_TEXT.contains("cannot be taken back"))
        val schedule = source("ui/ScheduleScreen.kt")
        assertTrue(schedule.contains("TextButton(onClick = { chosen = null; confirmCheckIn = s }) { Text(\"Check in now\") }"))
        assertEquals("Email the document “Loan agreement” to Morgan Sample at morgan@example.invalid to sign?",
            sendToSignTitle("the document “Loan agreement”", "Morgan Sample", "morgan@example.invalid"))
        assertTrue(source("ui/SignaturesScreen.kt").contains("if (askSend) Confirm(sendToSignTitle("))
        // The confirming button says what it does.
        assertEquals("Assign", referralYes("Assign this referral to Avery Madeup?")); assertEquals("Unassign", referralYes("Unassign this referral?"))
        assertEquals("Make a client", referralYes("Make Pat Example a client?")); assertEquals("Add to the record", referralYes("Add this referral to Pat Example?"))
        assertEquals("Close the referral", referralYes("Close the referral for Pat Example?"))
        assertFalse(source("ui/ReferralScreen.kt").contains("Confirm(title, text, \"Yes\""))
    }

    /* ---------- Small ones ---------- */

    @Test fun smallRules() {
        // The assistant opened from a shortcut waits for the server's answer about the account, then says why it cannot open.
        assertTrue(AppDestinations.waitsForAccount(AppDestinations.VOICE, meAnswered = false))
        assertFalse(AppDestinations.waitsForAccount(AppDestinations.VOICE, meAnswered = true))
        assertFalse(AppDestinations.waitsForAccount(AppDestinations.SCHEDULE, meAnswered = false))
        assertTrue(AppDestinations.NOT_ANSWERED.contains("the server has not answered"))
        // The guardian consent section says when it could not be read (no answer, a server fault), and stays out after a refusal.
        assertTrue(consentReadFailed(0, network = true)); assertTrue(consentReadFailed(503, network = false))
        assertFalse(consentReadFailed(403, network = false)); assertFalse(consentReadFailed(404, network = false))
        assertTrue(CONSENT_NOT_LOADED.contains("could not be loaded"))
        // The widget at large text: the next start and the check-in share one line.
        val clock: (Long) -> String = { "10:00" }
        val snap = TodaySnapshot("2026-12-08", listOf(TodayEntry(2_000, 3_000, checkedIn = true)), 1_000)
        assertEquals("Next at 10:00. Checked in", TodayRules.nextAndChecked(snap, 1_000, clock))
        assertNull(TodayRules.nextAndChecked(null, 1_000, clock))
        assertTrue(File("src/main/res/layout/widget_today_large.xml").readText().contains("@+id/widget_next"))
        assertEquals(JSONObject().put("a", 1).toString(), JSONObject("{\"a\":1}").toString())
    }
}
