package org.casemanagement.app

import kotlinx.coroutines.runBlocking
import org.casemanagement.app.ui.DraftKeeper
import org.casemanagement.app.ui.DraftStore
import org.casemanagement.app.ui.Flash
import org.casemanagement.app.ui.QUIZ_NO_NOTES
import org.casemanagement.app.ui.QUIZ_NO_REDACTION
import org.casemanagement.app.ui.SpokenRules
import org.casemanagement.app.ui.VoiceRules
import org.casemanagement.app.ui.formDraft
import org.casemanagement.app.ui.parseQuizChoices
import org.casemanagement.app.ui.quizNotesHint
import org.casemanagement.app.ui.quizzesOffered
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Test
import java.io.File

/**
 * 4.45.0, after the second audit round (AR2-1 to AR2-10): the rules behind the fixes, run as the
 * screens use them. Each test here runs the rule itself (no searching of source text), except the
 * two marked "text": the manifest, and the encrypted store, which needs a phone's keystore to run.
 * Made-up names only.
 */
class V445Round2Test {
    private val main = File("src/main")

    /** The phone's kept values as a plain map. It takes every write it is given: what is refused is refused by the rule under test. */
    private class Phone(var signedIn: Int, var screenLock: Boolean = true) : DraftKeeper {
        val kept = HashMap<String, String>()
        var writes = 0
        override val account: Int get() = signedIn
        override val canKeep: Boolean get() = screenLock
        override fun read(key: String): String = kept[key].orEmpty()
        override fun write(owner: Int, key: String, value: String): Boolean { writes++; kept[key] = value; return true }
        override fun remove(key: String) { kept.remove(key) }
        /** Api.signOut, another account's sign-in, a wipe: nobody is signed in and everything kept is removed. */
        fun signOut() { signedIn = 0; kept.clear() }
        /** An ended session: nobody is signed in; what was kept stays for the account to sign back in to. */
        fun sessionEnded() { signedIn = 0 }
    }

    private val guardian = mapOf("name" to "Morgan Sample", "email" to "morgan@example.invalid")

    /* ---------- AR2-2: after sign-out nothing is written back ---------- */

    @Test fun onlyTheAccountSignedInMayHaveAnythingKept() {
        assertEquals(7, KeptWrites.account(7, signedIn = true))
        // Signed out, wiped (no account), or the session ended: nobody.
        assertEquals(0, KeptWrites.account(7, signedIn = false)); assertEquals(0, KeptWrites.account(0, signedIn = true))
        assertEquals(7, KeptWrites.ownerOf("cache.7.draft.consent-12")); assertEquals(0, KeptWrites.ownerOf("serverAddress")); assertEquals(0, KeptWrites.ownerOf("cache.x.draft.a"))
        assertTrue(KeptWrites.allowed("cache.7.draft.consent-12", owner = 7, account = 7))
        assertFalse(KeptWrites.allowed("cache.7.draft.consent-12", owner = 7, account = 0))     // signed out
        assertFalse(KeptWrites.allowed("cache.7.draft.consent-12", owner = 7, account = 9))     // another account signed in
        assertFalse(KeptWrites.allowed("cache.9.draft.consent-12", owner = 7, account = 7))     // a key that is not the owner's
        assertFalse(KeptWrites.allowed("cache.0.draft.consent-12", owner = 0, account = 0))
    }

    @Test fun aSaveThatAnswersAfterSignOutWritesNoDraftAndNoRetryKey() = runBlocking {
        val phone = Phone(signedIn = 7)
        val draft = formDraft(phone, "consent-12")
        draft.write(guardian)
        assertEquals(guardian, DraftStore.load(phone, "consent-12"))
        // The request is on its way with its key kept; the person signs out (on the lock screen); then the server refuses it.
        try {
            sendOnce(draft.retryKey, { draft.keepRetryKey(it) }, "request_consent" + guardian, "the consent request") {
                assertTrue(DraftStore.loadRetry(phone, "consent-12").isNotEmpty())
                phone.signOut()
                throw ApiException("Your session has ended.", 401)
            }
            fail("the refusal reaches the form")
        } catch (e: ApiException) { assertEquals(401, e.status) }
        // sendOnce called keep(""), which wrote the typed text again before this fix.
        assertTrue("nothing is written back after sign-out", phone.kept.isEmpty())
        // Nor by anything else the form does afterwards: the text typed in the last moment, a key, a discard.
        val before = phone.writes
        draft.write(guardian + ("name" to "Morgan Sample-Reyes")); draft.keepRetryKey("key-9|print"); draft.discard()
        assertTrue(phone.kept.isEmpty()); assertEquals(before, phone.writes)
        assertFalse(DraftStore.save(phone, "consent-12", guardian, owner = 7))
        assertFalse(DraftStore.setRetry(phone, "consent-12", 7, "key-9|print"))
    }

    @Test fun anotherAccountOrAnEndedSessionWritesNothingEither() {
        val phone = Phone(signedIn = 7)
        val draft = formDraft(phone, "task-new")
        draft.write(mapOf("title" to "Call the school"))
        val keptThen = HashMap(phone.kept)
        // The session ended: what was kept stays (it is there when the same account signs back in), and nothing new is written.
        phone.sessionEnded()
        draft.write(mapOf("title" to "Call the school office")); draft.keepRetryKey("key-2|print")
        assertEquals(keptThen, phone.kept)
        // Signed back in as the same account: the form keeps its text again.
        phone.signedIn = 7
        draft.write(mapOf("title" to "Call the school office"))
        assertEquals("Call the school office", DraftStore.load(phone, "task-new")!!["title"])
        // Another account signs in on this phone (the first one's kept data was removed): the first one's form writes nothing for either.
        phone.signOut(); phone.signedIn = 9
        draft.write(mapOf("title" to "Call the school today")); draft.keepRetryKey("key-3|print")
        assertTrue(phone.kept.isEmpty())
        // A phone with no screen lock keeps nothing at all.
        val open = Phone(signedIn = 7, screenLock = false)
        formDraft(open, "task-new").apply { write(mapOf("title" to "Call the school")); keepRetryKey("key-4|print") }
        assertTrue(open.kept.isEmpty())
    }

    @Test fun theEncryptedStoreRefusesTheSameWritesItself_text() {
        // Text: SecureStore needs the phone's keystore, so its use of the rule above is checked by reading it.
        val store = File(main, "java/org/casemanagement/app/SecureStore.kt").readText()
        assertTrue(store.contains("if (!KeptWrites.allowed(key, owner, keptAccount())) return@synchronized false"))
        assertTrue(store.contains("if (key.startsWith(CACHE_PREFIX)) { putKept(KeptWrites.ownerOf(key), key, value); return }"))
        assertTrue(store.contains("if (!KeptWrites.allowed(key, KeptWrites.ownerOf(key), keptAccount())) return@withContext"))
        val api = File(main, "java/org/casemanagement/app/Api.kt").readText()
        assertTrue(api.contains("val keptAccount: Int get() = KeptWrites.account(userId, token.isNotEmpty())"))
        assertTrue(api.contains("init { store.keptAccount = { keptAccount } }"))
    }

    /* ---------- AR2-5 and AR2-6: one rule for every form's retry key ---------- */

    @Test fun theSameContentKeepsItsKeyAndChangedContentGetsANewOne() {
        val note = """add_note{"client_id":12,"subject":"Session on Oct 20","body":"Pat used the cane on the stairs."}"""
        val fixed = note.replace("stairs", "stairs and the kerb")
        assertFalse(sameContent("", note))
        // The first try goes with the form's own key.
        val first = retryKeyFor("", note, own = "form-key") { "new-1" }
        assertEquals("form-key", retryKeyId(first)); assertTrue(sameContent(first, note)); assertFalse(sameContent(first, fixed))
        // Sent again unchanged (a lost reply, a 502): the same key, so the server saves it once.
        assertEquals(first, retryKeyFor(first, note, own = "form-key") { "new-1" })
        // A typo fixed first: a new key, and never the form's own again (the server would answer "already saved" and drop the fix).
        val second = retryKeyFor(first, fixed, own = "form-key") { "form-key" }
        assertNotEquals("form-key", retryKeyId(second)); assertTrue(retryKeyId(second).isNotEmpty()); assertTrue(sameContent(second, fixed))
        val third = retryKeyFor(second, note, own = "form-key") { "new-3" }
        assertEquals("new-3", retryKeyId(third))
        // Put back to the first text after a change: still not the first key (it may hold the first try).
        assertNotEquals("form-key", retryKeyId(retryKeyFor(second, note, own = "form-key") { "form-key" }))
        // A form with no key of its own (sendOnce: a consent request, a message): the same rule.
        val sent = retryKey("", "request_consent$guardian") { "key-1" }
        assertEquals(sent, retryKey(sent, "request_consent$guardian") { "key-2" })
        assertEquals("key-2", retryKeyId(retryKey(sent, "request_consent" + (guardian + ("email" to "m.sample@example.invalid"))) { "key-2" }))
        // The fingerprint is of the whole text: two texts of the same length and the same 32-bit hash are still different content.
        assertEquals("Aa".hashCode(), "BB".hashCode())
        assertFalse(sameContent(retryKey("", "note Aa") { "k" }, "note BB"))
    }

    @Test fun everyFormSavedThroughSaveOrQueueFollowsTheRule() {
        val book = RetryBook(max = 2)
        var n = 0
        val next = { "new-${++n}" }
        // A goal's progress saved, refused by a proxy (502) though the server had saved it, then changed and saved again.
        assertEquals("goal-form", book.keyFor("goal-form", "update_goal 40%", next))
        assertEquals("goal-form", book.keyFor("goal-form", "update_goal 40%", next))
        assertEquals("new-1", book.keyFor("goal-form", "update_goal 60%", next))
        assertEquals("new-1", book.keyFor("goal-form", "update_goal 60%", next))
        // Another form is another entry; the oldest is forgotten past the limit and starts again with its own key.
        assertEquals("expense-form", book.keyFor("expense-form", "add_expense 24.50", next))
        assertEquals("session-form", book.keyFor("session-form", "complete_session 4", next))
        assertEquals("goal-form", book.keyFor("goal-form", "update_goal 60%", next))
    }

    @Test fun aCaseNoteOrLoggedHoursChangedAfterAnEarlierTryGoesWithANewKey() {
        val phone = Phone(signedIn = 7)
        val typed = mapOf("subject" to "Session on Oct 20", "body" to "Pat used the cane on the stairs.")
        val form = formDraft(phone, "note-12")
        form.write(typed)
        var remembered = ""
        val k1 = form.idemFor("add_note$typed", "form-key", remembered) { remembered = it }
        assertEquals("form-key", k1)
        // The key is kept with the draft before the request goes, and with the form's own state.
        assertEquals("form-key", retryKeyId(DraftStore.loadRetry(phone, "note-12"))); assertEquals("form-key", retryKeyId(remembered))
        // The form was left mid-save and the app closed: the same note, restored and saved again, goes with the same key.
        val restored = formDraft(phone, "note-12")
        assertEquals(typed, restored.initial)
        assertEquals("form-key", restored.idemFor("add_note$typed", "another-forms-key"))
        // The reply was an error; the typo is fixed and it is saved again: a new key, so the server cannot answer "already saved".
        val fixed = typed + ("body" to "Pat used the cane on the stairs and the kerb.")
        val k2 = form.idemFor("add_note$fixed", "form-key", remembered) { remembered = it }
        assertNotEquals("form-key", k2); assertEquals(k2, retryKeyId(remembered))
        assertEquals(k2, form.idemFor("add_note$fixed", "form-key", remembered) { remembered = it })
        // On a phone that keeps no drafts (no screen lock), a turned phone makes the form's draft again: its own state still has the key.
        val open = Phone(signedIn = 7, screenLock = false)
        var state = ""
        assertEquals("hours-key", formDraft(open, "hours-4").idemFor("log_hours 2.0", "hours-key", state) { state = it })
        val again = formDraft(open, "hours-4")
        assertEquals("hours-key", again.idemFor("log_hours 2.0", "hours-key", state) { state = it })
        assertNotEquals("hours-key", again.idemFor("log_hours 2.5", "hours-key", state) { state = it })
        // Saved: the draft and its key go together.
        form.clear()
        assertTrue(phone.kept.isEmpty()); assertEquals("", form.retryKey)
    }

    @Test fun aConsentRenewalKeepsItsKeySoARetryCannotSendTwoEmails() = runBlocking {
        val phone = Phone(signedIn = 7)
        val request = "request_consent" + guardian
        // The guardian already on record, nothing typed: the form has nothing of the person's own to keep.
        val dialog = formDraft(phone, "consent-12")
        var sentWith = ""
        try {
            sendOnce(dialog.retryKey, { dialog.keepRetryKey(it) }, request, "the consent request") { key ->
                sentWith = key
                throw ApiException("No connection.", 0, network = true)     // the server emailed it; the reply was lost
            }
            fail("a lost reply is said")
        } catch (e: ApiException) { assertTrue(e.message!!.contains("it is not known whether it was saved")) }
        // The key is kept alone (no text): nothing is "restored" from it, and it is not a draft the person would lose.
        val stored = phone.kept.values.single()
        assertEquals(sentWith, retryKeyId(DraftStore.retryOf(stored, System.currentTimeMillis())))
        assertFalse(KeptWrites.draftHasText(stored)); assertTrue(KeptWrites.draftHasText(DraftStore.encode(guardian, 1_800_000_000_000L)!!))
        assertNull(DraftStore.load(phone, "consent-12")); assertEquals(1, phone.kept.size)
        // The dialog is closed (Cancel) and opened again: the same request goes with the same key, so the server emails it once.
        dialog.discard()
        val reopened = formDraft(phone, "consent-12")
        assertTrue(reopened.initial.isEmpty()); assertFalse(reopened.restored)
        var again = ""
        sendOnce(reopened.retryKey, { reopened.keepRetryKey(it) }, request, "the consent request") { key -> again = key; JSONObject() }
        assertEquals(sentWith, again)
        // The server answered: the key goes.
        assertTrue(phone.kept.isEmpty()); assertEquals("", reopened.retryKey)
        // To another guardian it is another request: a new key.
        val other = formDraft(phone, "consent-12")
        other.keepRetryKey("$sentWith|${contentPrint(request)}")
        assertNotEquals(sentWith, retryKeyId(retryKey(other.retryKey, "request_consent" + (guardian + ("name" to "Avery Madeup")))))
    }

    @Test fun aKeyKeptAloneNeverWipesTextKeptEarlierAndTextCanGoWhileTheKeyStays() {
        val phone = Phone(signedIn = 7)
        // A form that is not keeping its fields now (nothing changed in it) gets a key: text kept earlier under the same form stays.
        DraftStore.save(phone, "track-3", mapOf("title" to "Screen reader basics"), owner = 7)
        val form = formDraft(phone, "track-3", restore = false)
        form.keepRetryKey("key-1|print")
        assertEquals("Screen reader basics", DraftStore.load(phone, "track-3")!!["title"]); assertEquals("key-1|print", DraftStore.loadRetry(phone, "track-3"))
        // The person discards what they typed: the text goes; the key of a send whose outcome is not known stays.
        form.discard()
        assertNull(DraftStore.load(phone, "track-3")); assertEquals("key-1|print", DraftStore.loadRetry(phone, "track-3"))
        // With no key there is nothing to keep: the entry goes.
        val plain = formDraft(phone, "task-new")
        plain.write(mapOf("title" to "Call the school")); plain.discard()
        assertEquals(setOf("cache.7.draft.track-3"), phone.kept.keys)
        // A key kept alone is as old as any draft may be: after 14 days it is not used.
        assertEquals("", DraftStore.retryOf(phone.kept.values.single(), System.currentTimeMillis() + DraftStore.MAX_AGE_MS + 1))
    }

    @Test fun aProxysAnswerIsNotTheServers() = runBlocking {
        assertTrue(outcomeUnknown(ApiException("No connection.", 0, network = true)))
        assertTrue(outcomeUnknown(ApiException("Bad gateway", 502))); assertTrue(outcomeUnknown(ApiException("Gateway timeout", 504)))
        assertFalse(outcomeUnknown(ApiException("The date is in the future.", 422))); assertFalse(outcomeUnknown(ApiException("Server error", 500)))
        var kept = ""
        // 502: the server may have saved it, so the key stays, and the same request sent again goes with it.
        try { sendOnce(kept, { kept = it }, "add_expense 24.50", "the expense") { throw ApiException("Bad gateway", 502) } } catch (e: ApiException) { }
        val first = retryKeyId(kept)
        assertTrue(first.isNotEmpty())
        sendOnce(kept, { kept = it }, "add_expense 24.50", "the expense") { key -> assertEquals(first, key) }
        assertEquals("", kept)
        // A refusal is the server's own answer: the key goes.
        try { sendOnce(kept, { kept = it }, "add_expense 0", "the expense") { throw ApiException("Enter an amount.", 422) } } catch (e: ApiException) { }
        assertEquals("", kept)
    }

    /* ---------- AR2-3 and AR2-4: said once, when the person is back; one stop ---------- */

    @Test fun aSaveThatEndsUnderTheLockIsSaidOnceWhenThePersonIsBack() {
        assertTrue(PresenceRules.here(started = true, locked = false))
        assertFalse(PresenceRules.here(started = true, locked = true)); assertFalse(PresenceRules.here(started = false, locked = false))
        Flash.forget(); Flash.message = null; Flash.live = false
        // Locked (or the app is behind another): nothing is shown, so a client's name in it is on no locked screen.
        Flash.say("“Hours: 2 on Pat Example”: Hours logged.", now = 5_000, here = false)
        assertNull(Flash.message); assertFalse(Flash.live); assertEquals(1, Flash.waiting)
        Flash.say("“Case note: Intake”: Case note saved.", now = 6_000, here = false)
        Flash.say("“Case note: Intake”: Case note saved.", now = 6_100, here = false)      // the same outcome twice is one
        assertEquals(2, Flash.waiting)
        // Back (unlocked, in front): said now, once, as one message that stays on the screen and never takes focus.
        assertTrue(Flash.returned(now = 90_000))
        assertEquals("“Hours: 2 on Pat Example”: Hours logged. “Case note: Intake”: Case note saved.", Flash.message)
        assertTrue(Flash.live); assertEquals(0, Flash.waiting); assertTrue(Flash.keptOnOpen(90_000 + 10))
        assertFalse("not said a second time", Flash.returned(now = 91_000))
        // At the app's screens it is said at once.
        Flash.message = null; Flash.live = false
        Flash.say("“Task: Call the school”: Task added.", now = 95_000, here = true)
        assertEquals("“Task: Call the school”: Task added.", Flash.message); assertEquals(0, Flash.waiting)
        // The account left before it came back: what waited is said to nobody.
        Flash.message = null; Flash.live = false
        Flash.say("“Hours: 2 on Pat Example”: Hours logged.", now = 96_000, here = false)
        Flash.forget()
        assertFalse(Flash.returned(now = 97_000)); assertNull(Flash.message)
        // Only the newest few wait.
        repeat(Flash.MAX_HELD + 3) { Flash.say("Outcome $it.", now = 98_000, here = false) }
        assertEquals(Flash.MAX_HELD, Flash.waiting)
        Flash.returned(now = 99_000)
        assertTrue(Flash.message!!.startsWith("Outcome 3.") && Flash.message!!.endsWith("Outcome ${Flash.MAX_HELD + 2}."))
        Flash.message = null; Flash.live = false
    }

    @Test fun theStatusLineWaitsForThePersonAndOneMessageIsOneStop() {
        // After a return: each message that waited once, the newest few.
        assertEquals(listOf("Saved.", "Task added."), SpokenRules.afterReturn(listOf("Saved.", "Task added.", "Saved.")))
        assertEquals(listOf("b", "c", "d"), SpokenRules.afterReturn(listOf("a", "b", "c", "d")))
        assertEquals(SpokenRules.MAX_AFTER_RETURN, SpokenRules.afterReturn(List(9) { "m$it" }).size)
        assertTrue(SpokenRules.BACK_MS in 300L..1500L)
        // While the status line holds the same words, the copy that stays on the screen is not a second stop.
        val said = "“Case note: Intake”: Case note saved."
        assertTrue(SpokenRules.alsoOnLine(said, onLine = said)); assertTrue(SpokenRules.alsoOnLine(" $said ", onLine = said))
        // The line has moved on (or holds nothing, as under the lock or in another window): the copy that stays is the stop.
        assertFalse(SpokenRules.alsoOnLine(said, onLine = "")); assertFalse(SpokenRules.alsoOnLine(said, onLine = "Loading clients…"))
        assertFalse(SpokenRules.alsoOnLine(null, onLine = ""))
    }

    /* ---------- AR2-1: the spoken notice, and the assistant's voice ---------- */

    @Test fun aNoticeThatWasNotPlayedIsSaidToStaffOnceAndNeverRecordedAsSpoken() {
        // The voice said all of it: the note records it, once.
        val played = SpokenNoticeState()
        assertEquals(SpokenNoticeState.Step.SPOKEN, played.played())
        assertEquals(SpokenNoticeState.Step.NONE, played.played()); assertEquals(SpokenNoticeState.Step.NONE, played.notPlayed())
        // It could not start (no voice on the phone), failed, or did not begin in time: staff are told, once, whatever comes after.
        val failed = SpokenNoticeState()
        assertEquals(SpokenNoticeState.Step.NOT_SPOKEN, failed.notPlayed())
        assertEquals(SpokenNoticeState.Step.NONE, failed.notPlayed())
        assertEquals("a late voice does not make the note say it was spoken", SpokenNoticeState.Step.NONE, failed.played())
        // What staff are told: that it was not played, what to say, and that the recording is going on.
        val told = RecordingRules.NOTICE_NOT_SPOKEN
        assertTrue(told.startsWith("The spoken notice was not played.")); assertTrue(told.contains("Say it to the client yourself now"))
        assertTrue(told.contains("“This session is being recorded for case notes.”")); assertTrue(told.endsWith("The recording has started."))
        assertEquals("The spoken notice was not played", RecordingAlerts.title(told))
        assertTrue(RecordingRules.NOTICE_START_MS in 3_000L..RecordingRules.NOTICE_WAIT_MS)
        // A note's record of the notice is false until the voice has said it.
        val meta = RecordingMeta("id-1", 7, "https://example.test", 12, "Jordan Example", 3, 44, "2026-12-08 10:00:00", 1_800_000_000_000L,
            consentConfirmedAt = "2026-12-08 09:59:58", soundKey = RecordingMeta.newSoundKey())
        assertFalse(meta.notePayload().getBoolean("spoken_notice")); assertTrue(meta.copy(spokenNotice = true).notePayload().getBoolean("spoken_notice"))
    }

    @Test fun thePhonesVoiceCanBeFound_text() {
        // Text: the manifest. Without this entry an app cannot see the text-to-speech engine from Android 11.
        val manifest = File(main, "AndroidManifest.xml").readText()
        val queries = manifest.substringAfter("<queries>").substringBefore("</queries>")
        assertTrue(queries.contains("<action android:name=\"android.intent.action.TTS_SERVICE\" />"))
        assertTrue(queries.contains("<action android:name=\"android.speech.RecognitionService\" />"))
    }

    @Test fun theAssistantSaysOnceThatItsVoiceIsNotReadingReplies() {
        val reply = "You have 2 sessions today."
        // With a screen reader on, the reply is still heard: read by it, after the notice the first time only.
        assertEquals(VoiceRules.VOICE_NOT_STARTED + " " + reply, VoiceRules.unspokenSay(reply, first = true, screenReader = true))
        assertEquals(reply, VoiceRules.unspokenSay(reply, first = false, screenReader = true))
        // With none, nothing is put on a status line nobody hears: the notice and the reply are on the screen.
        assertNull(VoiceRules.unspokenSay(reply, first = true, screenReader = false))
        assertTrue(VoiceRules.VOICE_NOT_STARTED.contains("not read aloud"))
    }

    /* ---------- AR2-7: a start with the microphone permission just taken away ---------- */

    @Test fun aStartThatCannotRecordStillStopsCleanly() {
        val mic = android.content.pm.ServiceInfo.FOREGROUND_SERVICE_TYPE_MICROPHONE
        val short = android.content.pm.ServiceInfo.FOREGROUND_SERVICE_TYPE_SHORT_SERVICE
        assertEquals(mic, ServiceTypes.MICROPHONE); assertEquals(short, ServiceTypes.SHORT)
        // A recording is only ever made as a microphone service.
        assertEquals(mic, ServiceTypes.toRecord(36)); assertEquals(mic, ServiceTypes.toRecord(30)); assertEquals(0, ServiceTypes.toRecord(29))
        // Android 14 and later refuse the microphone type without the permission: the service goes to the foreground as a short service, then stops.
        assertEquals(listOf(short), ServiceTypes.toStop(34, microphoneAllowed = false)); assertEquals(listOf(short), ServiceTypes.toStop(36, microphoneAllowed = false))
        assertEquals(listOf(mic, short), ServiceTypes.toStop(35, microphoneAllowed = true))
        // Before Android 14 the microphone type needs no permission to go to the foreground with.
        assertEquals(listOf(mic), ServiceTypes.toStop(33, microphoneAllowed = false)); assertEquals(listOf(0), ServiceTypes.toStop(28, microphoneAllowed = false))
        // What is said is plain, and one of the app's own sentences.
        assertTrue(RecordingRules.MIC_OFF.contains("microphone access is off")); assertTrue(RecordingAlerts.isOwn(RecordingRules.MIC_OFF, 0))
    }

    /* ---------- AR2-10: a recording's notification never carries a name ---------- */

    @Test fun aRecordingsAlertSaysOnlyTheAppsOwnSentences() {
        val name = "Zebedee Quillfeather"
        // Every sentence the recording can say by itself, for any length of recording.
        val own = listOf(RecordingRules.PAUSED, RecordingRules.INTERRUPTED, SessionRecorder.LIMIT_WARNING, SessionRecorder.RESUMED, RecordingRules.NOTICE_NOT_SPOKEN, RecordingRules.MIC_OFF) +
            listOf(0, 40, 720, 3_900, RecordingRules.MAX_SECONDS).flatMap { s -> StopReason.values().map { s to SessionRecorder.stopMessage(it, s) } }.map { (s, text) ->
                assertTrue(text, RecordingAlerts.isOwn(text, s)); assertEquals(text, RecordingAlerts.text(text, s)); text
            }
        own.forEach { text ->
            // None has a place for a name: no placeholder, no client, and it is the same whoever is recorded.
            assertFalse(text, text.contains("%") || text.contains("{") || text.contains("$") || text.contains("null"))
            assertFalse(text, text.contains(name)); assertFalse(text, Regex("\\bclient \\d+").containsMatchIn(text))
            assertTrue(text, RecordingAlerts.title(text).length <= 60 && RecordingAlerts.title(text).isNotBlank())
        }
        // A later change that put a name in the text would not reach the notification: the sentence that says nothing goes out instead.
        val leaked = "Recording of $name's session stopped."
        assertFalse(RecordingAlerts.isOwn(leaked, 720)); assertEquals(RecordingAlerts.GENERIC, RecordingAlerts.text(leaked, 720))
        assertEquals(RecordingAlerts.GENERIC, RecordingAlerts.text(RecordingRules.PAUSED + " $name", 0))
        assertFalse(RecordingAlerts.GENERIC.contains(name))
        // The recording's own notification and the one for a start that did not record: fixed words.
        listOf(RecordingService.NOTIFICATION_TITLE, RecordingService.NOTIFICATION_PAUSED, RecordingService.NOTIFICATION_TEXT, RecordingService.NOTIFICATION_NEAR_LIMIT,
            RecordingService.NOTIFICATION_NOT_STARTED).forEach { assertFalse(it, it.contains("%") || it.contains("$") || it.contains(name)) }
    }

    /* ---------- AR2-8 and AR2-9: what the server says about practice quizzes ---------- */

    @Test fun practiceQuizzesFollowWhatTheServerSays() {
        // The server says its database has no quizzes yet (4.45.0 files, upgrade not run): the sections are not shown at all.
        assertFalse(quizzesOffered(true, "4.45.0", enabled = false, answered = true))
        assertTrue(quizzesOffered(true, "4.45.0", enabled = true, answered = true))
        // It answered without saying: a server from before practice quizzes, whatever version it reports.
        assertFalse(quizzesOffered(true, "4.44.1", enabled = null, answered = true)); assertFalse(quizzesOffered(true, null, enabled = null, answered = true))
        // Not answered yet in this run (no signal): what it said last time, and failing that its version.
        assertFalse(quizzesOffered(true, null, enabled = false, answered = false)); assertTrue(quizzesOffered(true, null, enabled = true, answered = false))
        assertTrue(quizzesOffered(true, null, enabled = null, answered = false)); assertFalse(quizzesOffered(true, "4.44.1", enabled = null, answered = false))
        // Never without the permission, whatever the server says.
        assertFalse(quizzesOffered(false, "4.45.0", enabled = true, answered = true))
        assertEquals(true, parseMe(JSONObject("""{"ok":true,"id":7,"name":"Sam Example","quizzes_enabled":true}""")).quizzesEnabled)
        assertEquals(false, parseMe(JSONObject("""{"ok":true,"id":7,"name":"Sam Example","quizzes_enabled":false}""")).quizzesEnabled)
        assertNull(parseMe(JSONObject("""{"ok":true,"id":7,"name":"Sam Example"}""")).quizzesEnabled)
        assertNull(parseMe(JSONObject("""{"ok":true,"id":7,"name":"Sam Example","quizzes_enabled":null}""")).quizzesEnabled)
    }

    @Test fun theServersOwnReasonForNoSessionNotesIsShown() {
        val base = JSONObject("""{"ok":true,"track_id":5,"track_title":"JAWS for the web","client_id":5,"client_name":"Tamsin Okonkwo-Reyes","ai_available":true,"ai_notes_available":false}""")
        val why = "Session notes cannot be used while identifier redaction is turned off in AI assistant settings."
        // Redaction is off but the app does not know it yet ("me" has not answered): the server's sentence is right; the app's guess was not.
        val said = parseQuizChoices(JSONObject(base.toString()).put("notes_unavailable_reason", why))
        assertEquals(why, said.notesUnavailableReason); assertEquals(why, quizNotesHint(said, null)); assertEquals(why, quizNotesHint(said, true))
        // A server that sends none (or an empty one): the app's own wording, as before.
        val unsaid = parseQuizChoices(base)
        assertNull(unsaid.notesUnavailableReason)
        assertEquals(QUIZ_NO_NOTES, quizNotesHint(unsaid, null)); assertEquals(QUIZ_NO_REDACTION, quizNotesHint(unsaid, false))
        assertNull(parseQuizChoices(JSONObject(base.toString()).put("notes_unavailable_reason", JSONObject.NULL)).notesUnavailableReason)
        assertNull(parseQuizChoices(JSONObject(base.toString()).put("notes_unavailable_reason", "  ")).notesUnavailableReason)
        // Notes can be used: nothing is said, even if a reason came with it.
        assertNull(quizNotesHint(parseQuizChoices(JSONObject(base.toString()).put("ai_notes_available", true).put("notes_unavailable_reason", why)), null))
    }
}
