package org.casemanagement.app

import kotlinx.coroutines.runBlocking
import org.casemanagement.app.ui.DraftKeeper
import org.casemanagement.app.ui.DraftStore
import org.casemanagement.app.ui.noteDraftKeyFor
import org.casemanagement.app.ui.recordingDraftKey
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Test
import java.io.File
import java.io.IOException

/** The recording audit of 2026-12-15: the rules behind its Android fixes. */
class RecordingAuditTest {
    private val app = File("src/main/java/org/casemanagement/app")
    private fun code(name: String) = File(app, name).readText().replace(Regex("/\\*[\\s\\S]*?\\*/"), "").lines().joinToString("\n") { it.substringBefore("//") }
    private fun meta(id: String = "rec-1") = RecordingMeta(id, 7, "https://example.test", 12, "Jordan Example", 3, null, "2026-12-08 10:00:00", 1_800_000_000_000L,
        consentConfirmedAt = "2026-12-08 09:59:58", soundKey = RecordingMeta.newSoundKey())

    /* ---------- The text reaches the rough notes box, once, in place of its earlier text ---------- */

    @Test fun theTextGoesAfterWhatWasTypedOrInPlaceOfItsEarlierText() {
        assertEquals("All of it.", RecordingRules.placing(" All of it. ", "  ", emptyList()))
        assertEquals("typed\n\nAll of it.", RecordingRules.placing("All of it.", "typed", emptyList()))
        assertEquals("typed\n\nAll of it. And more.\n\nafter", RecordingRules.placing("All of it. And more.", "typed\n\nAll of it.\n\nafter", listOf("All of it.")))
        // The box was emptied: no question.
        assertEquals("New.", RecordingRules.placing("New.", "", listOf("Old.")))
        // Its earlier text was edited, so it cannot be found: asked first.
        assertNull(RecordingRules.placing("New.", "Olde, with a change", listOf("Old.")))
        // Already there: not twice.
        assertEquals("x New. y", RecordingRules.placing("New.", "x New. y", emptyList()))
        assertEquals("A text with a dollar $1 in it.", RecordingRules.placing("A text with a dollar $1 in it.", "Old.", listOf("Old.")))
    }

    @Test fun theOutcomeIsClearedOnlyAfterItsTextIsInTheBox() {
        val ui = code("ui/RecordingScreens.kt")
        val effect = ui.substringAfter("LaunchedEffect(outcome) {").substringBefore("Transcriptions.asking?.takeIf")
        assertTrue(effect.indexOf("place(o)") in 1 until effect.indexOf("Transcriptions.outcome = null"))
        // Nothing in it waits, so it cannot be cut off half way.
        listOf("withContext", "delay(", ".join()").forEach { assertFalse(it, effect.contains(it)) }
    }

    /* ---------- Part of the text is never passed off as all of it ---------- */

    @Test fun partOfTheTextIsCalledPart() {
        val part = meta().withPart("The first minutes.", 64_000, false)
        assertTrue(part.transcriptPartial && part.canGoOn); assertEquals("The first minutes.", part.transcript)
        assertTrue(RecordingRules.offersText(part, ""))
        assertTrue(RecordingRules.offersText(part, "typed"))
        assertFalse(RecordingRules.offersText(part, "typed The first minutes."))
        // Put there and then edited: not offered again.
        assertFalse(RecordingRules.offersText(part.copy(boxTranscript = "The first minutes."), "The first minute"))
        assertFalse(RecordingRules.offersText(meta(), ""))
        listOf(RecordingRules.PUT_PART_TEXT, RecordingRules.NOW_PART_TEXT, RecordingRules.GENERATE_PART_TITLE).forEach { assertTrue(it, it.lowercase().contains("part")) }
        assertTrue(RecordingRules.generatePartText(canGoOn = true, running = false).contains("Turn the rest of the recording into text"))
        assertTrue(RecordingRules.generatePartText(canGoOn = false, running = false).contains("Turn the whole recording into text again"))
        assertTrue(RecordingRules.stoppedTurning(part).contains(RecordingRules.TURN_REST)); assertTrue(RecordingRules.stoppedTurning(meta()).contains("No text was made yet"))
        assertTrue(code("ui/ClientsScreen.kt").contains("from?.transcriptPartial == true && !partIsFine"))
    }

    @Test fun thePlaceItGotToIsKeptAndAWholeTextIsNotLostToAnUnfinishedNewOne() {
        val whole = meta().withPart("One.", 100, false).withPart("One. Two.", 200, false).withText("One. Two. Three.", false)
        assertTrue(whole.transcriptComplete); assertEquals(0L, whole.partAt); assertNull(whole.partText); assertFalse(whole.canGoOn)
        // Made again and stopped half way: the whole text stays.
        val again = whole.withPart("One.", 100, false)
        assertTrue(again.transcriptComplete); assertEquals("One. Two. Three.", again.transcript); assertFalse(again.canGoOn)
        // Some of it could not be read: part, also at the end.
        val missed = meta().withText("One.", true)
        assertTrue(missed.transcriptPartial); assertFalse(missed.canGoOn)
        // Made again with nothing found: nothing is taken away.
        assertEquals("One. Two. Three.", whole.withText("", false).transcript)
        val kept = meta().withPart("One.", 5_000_000_000L, true).copy(boxTranscript = "One.", condensedShortened = true)
        assertEquals(kept, RecordingMeta.fromJson(JSONObject(kept.toJson().toString())))
        // A recording kept by an earlier version: from the start, nothing shortened.
        val old = JSONObject(meta().toJson().toString()).apply { listOf("part_text", "part_at", "part_missed", "box_transcript", "condensed_shortened").forEach { remove(it) } }
        assertEquals(0L, RecordingMeta.fromJson(old)!!.partAt); assertFalse(RecordingMeta.fromJson(old)!!.condensedShortened)
    }

    /* ---------- No speech is dropped by a recogniser that ends early ---------- */

    private fun sound(seconds: Int, level: Int) = ByteArray(seconds * RecordingRules.CHUNK_BYTES).also { b ->
        for (i in 0 until b.size / 2) { val v = if (i % 2 == 0) level else -level; b[2 * i] = (v and 0xFF).toByte(); b[2 * i + 1] = (v shr 8).toByte() }
    }

    @Test fun aWholeSessionIsKeptAsItIs() = runBlocking {
        var calls = 0
        val r = PartReader { calls++; PartHeard("hello there", PartEnd.SESSION, it.size) }
        assertEquals("hello there", r.read(sound(50, 3_000))); assertEquals(1, calls); assertFalse(r.missed)
        assertEquals(RecordingRules.PART_SECONDS, r.windowSeconds)
    }

    @Test fun oneThatStopsAtThePauseIsGivenSmallerParts() = runBlocking {
        val given = mutableListOf<Int>()
        // Each answer is one word, whatever it was given: in one go, all but the first would be lost.
        val r = PartReader { given.add(it.size); PartHeard("word", PartEnd.RESULT, it.size) }
        val text = r.read(sound(50, 3_000))
        assertTrue(text.split(" ").size >= 10); assertFalse(r.missed)
        val leaves = given.filter { it <= PartReader.SMALLEST_BYTES }
        assertEquals(50 * RecordingRules.CHUNK_BYTES, leaves.sum())
        // From then on it is given short parts at once.
        assertEquals(PartReader.SMALLEST_SECONDS, r.windowSeconds)
        // One that did hear it all and says so once: its fuller text is kept.
        val full = PartReader { PartHeard(if (it.size == 50 * RecordingRules.CHUNK_BYTES) "everything that was said in this part, word for word, and at some length, and some more of it after that" else "x", PartEnd.RESULT, it.size) }
        assertTrue(full.read(sound(50, 3_000)).startsWith("everything"))
    }

    @Test fun silenceIsAnEmptyPartAndNothingGoesOnForEver() = runBlocking {
        var calls = 0
        val silence = PartReader { calls++; PartHeard("", PartEnd.NOTHING, 200_000) }
        assertEquals("", silence.read(sound(50, 0))); assertEquals(1, calls); assertFalse(silence.missed)
        // Noise with no words in it: looked at closer, then empty; it always ends.
        calls = 0
        val noise = PartReader { calls++; PartHeard("", PartEnd.NOTHING, it.size) }
        assertEquals("", noise.read(sound(50, 500))); assertTrue("$calls", calls in 2..80); assertFalse(noise.missed)
        // The smallest part not all taken: the text is only part, and says so.
        val left = PartReader { PartHeard("so far", PartEnd.RESULT, 100_000) }
        left.read(sound(5, 3_000)); assertTrue(left.missed)
        // Nothing is ever read from the pipe: the phone cannot do it, said as that.
        val deaf = PartReader { PartHeard("", PartEnd.NOTHING, 64_000) }
        try { deaf.read(sound(50, 3_000)); fail("it should say it cannot") } catch (e: TranscribeException) { assertEquals(RecordingRules.CANNOT, e.message) }
    }

    @Test fun aPartIsCutInTwoWhereItIsQuietest() {
        val pcm = sound(20, 3_000)
        val quietAt = 8 * RecordingRules.CHUNK_BYTES
        for (i in quietAt until quietAt + RecordingRules.CHUNK_BYTES / 5) pcm[i] = 0
        assertTrue(PartReader.cutInTwo(pcm) in quietAt..quietAt + RecordingRules.CHUNK_BYTES / 5)
        listOf(sound(6, 10), ByteArray(400), ByteArray(4)).forEach { p -> PartReader.cutInTwo(p).let { assertTrue(it % 2 == 0 && it > 0 && it < p.size) } }
        assertEquals(5L * RecordingRules.SAMPLE_RATE, RecordingRules.partEnd(0, 100L * RecordingRules.SAMPLE_RATE, emptyList(), 5))
    }

    /* ---------- The microphone watch ---------- */

    @Test fun aMicrophoneThatGivesNothingIsSaidOnceUntilItIsHeardAgain() {
        val w = MicrophoneWatch()
        val tenth = RecordingRules.SAMPLE_RATE / 10
        fun quiet(tenths: Int) = (1..tenths).map { w.heard(0.0004, tenth) }
        assertTrue(quiet(599).all { it == MicrophoneWatch.Step.NONE })
        assertEquals(MicrophoneWatch.Step.SILENT, w.heard(0.0, tenth))
        assertTrue("once", quiet(2_000).all { it == MicrophoneWatch.Step.NONE })
        assertEquals(MicrophoneWatch.Step.SOUND, w.heard(0.0005, tenth))
        assertEquals(MicrophoneWatch.Step.NONE, w.heard(0.2, tenth))
        // Again after that, and any sound starts the minute over.
        quiet(500); w.heard(0.01, tenth)
        assertTrue(quiet(599).all { it == MicrophoneWatch.Step.NONE }); assertEquals(MicrophoneWatch.Step.SILENT, w.heard(0.0, tenth))
        assertEquals("No sound has come from the microphone for a minute. Check that it is not muted and that it is the right one.", RecordingRules.MIC_SILENT)
        assertTrue(RecordingAlerts.isOwn(RecordingRules.MIC_SILENT, 0))
        assertEquals("We began. Then we went on.", RecordingRules.removingOwnPhrases("We began. ${RecordingRules.MIC_SILENT} Then we went on."))
    }

    @Test fun thePeakIsTheLoudestSample() {
        val pcm = ByteArray(8)
        pcm[2] = 0x00; pcm[3] = 0x80.toByte()   // -32768
        assertEquals(1.0, RecordingRules.peak(pcm, 0, 8), 0.0)
        assertEquals(0.0, RecordingRules.peak(pcm, 4, 4), 0.0)
        pcm[6] = 16; assertTrue(RecordingRules.peak(pcm, 4, 4) < MicrophoneWatch.QUIET_PEAK)
        pcm[6] = 17; assertTrue(RecordingRules.peak(pcm, 4, 4) >= MicrophoneWatch.QUIET_PEAK)
    }

    /* ---------- The start, and the form it belongs to ---------- */

    @Test fun aStartSurvivesATurnedPhoneAndNeverOutlivesItsForm() {
        assertEquals(StartGate.Answer.GO, StartGate().answer(staffHere = true))
        assertEquals(StartGate.Answer.WAIT, StartGate().answer(staffHere = false))
        val turned = StartGate().apply { onScreen(false); gone(turned = true) }
        assertEquals(StartGate.Answer.WAIT, turned.answer(true))
        turned.onScreen(true); assertEquals(StartGate.Answer.GO, turned.answer(true))
        val left = StartGate().apply { gone(turned = false) }
        assertEquals(StartGate.Answer.NEVER, left.answer(true))
        left.onScreen(true); assertEquals(StartGate.Answer.NEVER, left.answer(true))
        val back = StartGate().apply { leave() }
        assertEquals(StartGate.Answer.NEVER, back.answer(true))
        // The question is asked of the gate right before the microphone is.
        val ui = code("ui/RecordingScreens.kt")
        assertTrue(ui.substringAfter("StartGate.Answer.NEVER -> return@launch").contains("RecordingService.start("))
    }

    /* ---------- One draft, one recording ---------- */

    private class Phone : DraftKeeper {
        val kept = mutableMapOf<String, String>()
        override val account = 7
        override val canKeep = true
        override fun read(key: String) = kept[key].orEmpty()
        override fun write(owner: Int, key: String, value: String): Boolean { kept[key] = value; return true }
        override fun remove(key: String) { kept.remove(key) }
    }

    @Test fun aDraftTypedFromOneRecordingIsNotPutUnderAnother() {
        assertTrue(RecordingRules.draftTakesRecording(null, "b") { true }); assertTrue(RecordingRules.draftTakesRecording("", "b") { true })
        assertTrue(RecordingRules.draftTakesRecording("b", "b") { true })
        assertTrue("its note is saved, or it is gone", RecordingRules.draftTakesRecording("a", "b") { false })
        assertFalse(RecordingRules.draftTakesRecording("a", "b") { true })

        val phone = Phone()
        val unsaved = mutableSetOf("a", "b")
        fun open(recording: String?) = noteDraftKeyFor(phone, "note-12", recording) { it in unsaved }
        assertEquals("note-12", open("a"))
        DraftStore.save(phone, "note-12", mapOf("body" to "Typed from A", "recording_id" to "a"))
        // B gets a draft of its own, and A's is untouched.
        val own = open("b")
        assertEquals(recordingDraftKey("note-12", "b"), own)
        assertEquals("Typed from A", DraftStore.load(phone, "note-12")!!["body"])
        DraftStore.save(phone, own, mapOf("body" to "Typed from B", "recording_id" to "b"))
        assertEquals(own, open("b")); assertEquals("note-12", open("a")); assertEquals("note-12", open(null))
        // A's note is saved: B's text is still found for B, and by a form opened for no recording, also when B is deleted.
        unsaved.remove("a"); DraftStore.clear(phone, "note-12")
        assertEquals(own, open("b")); unsaved.remove("b"); assertEquals(own, open(null))
        DraftStore.clear(phone, own); assertEquals("note-12", open(null))
        // An edit of a saved note keeps no draft.
        assertEquals("", noteDraftKeyFor(phone, "", "b") { true })
    }

    /* ---------- A full phone ---------- */

    @Test fun aFullPhoneIsSaidAsThat() {
        assertFalse(RecordingRules.enoughToStart(0)); assertFalse(RecordingRules.enoughToGoOn(0)); assertTrue(RecordingRules.enoughToGoOn(null))
        assertFalse(code("Recording.kt").substringAfter("fun availableBytes()").substringBefore("catch").contains("takeIf"))
        assertTrue(RecordingRules.isDiskFull(IOException("write failed: ENOSPC (No space left on device)")))
        assertTrue(RecordingRules.isDiskFull(IOException("write failed", RuntimeException("ENOSPC"))))
        assertFalse(RecordingRules.isDiskFull(IOException("read failed: EIO"))); assertFalse(RecordingRules.isDiskFull(null))
        // A stop whose details could not be written says so, also in a notification.
        val said = SessionRecorder.stopMessage(StopReason.NO_SPACE, 720) + " " + RecordingRules.DETAILS_NOT_SAVED
        assertTrue(RecordingAlerts.isOwn(said, 720)); assertTrue(RecordingAlerts.isOwn(RecordingAlerts.NO_ROOM_TO_START, 0))
    }

    /* ---------- An interruption, each one once ---------- */

    @Test fun everyInterruptionIsSaidOnceOnTheNoteFormToo() {
        val service = code("RecordingService.kt")
        // A pause is told by one sayer only, so the second in a recording is a new event, and the panel's own line goes on Resume.
        val pause = service.substringAfter("private fun pause(").substringBefore("private fun resume")
        assertTrue(pause.contains("getAndSet(true)) return")); assertFalse(pause.contains("byPanel"))
        assertFalse(code("ui/RecordingScreens.kt").contains("onNotice(pausedWhy)"))
        val first = RecorderEvent(1, "rec-1", "paused", RecordingRules.INTERRUPTED, done = false, byPanel = false)
        assertTrue(RecordingNewsRules.saysHere(first, saidKey = 0, panelFor = "rec-1")); assertFalse(RecordingNewsRules.saysHere(first, saidKey = 1, panelFor = "rec-1"))
        assertTrue(RecordingNewsRules.saysHere(first.copy(key = 3), saidKey = 2, panelFor = "rec-1"))
        // It listens for the phone taking the microphone before it starts, and looks once it has.
        val record = service.substringAfter("private fun record(")
        assertTrue(record.indexOf("registerAudioRecordingCallback") in 1 until record.indexOf("rec.startRecording()"))
        assertTrue(record.substringAfter("rec.startRecording()").contains("silencedNow(rec)"))
        // Recording never changes other apps' sound.
        assertTrue(service.contains("AudioSource.VOICE_RECOGNITION"))
        listOf("VOICE_COMMUNICATION", "AcousticEchoCanceler", "setMode(", "startBluetoothSco", "requestAudioFocus").forEach { assertFalse(it, service.contains(it)) }
    }

    /* ---------- Playing, deleting, condensing ---------- */

    @Test fun playbackWaitsForItsEnd() {
        assertEquals(1_000 + PlayTurns.DRAIN_EXTRA_MS, PlayTurns.drainMs(48_000, 32_000, 16_000))
        assertEquals(PlayTurns.DRAIN_EXTRA_MS, PlayTurns.drainMs(10, 20, 16_000))
        assertTrue("never long", PlayTurns.drainMs(1_000_000_000, 0, 16_000) <= 4_000 + PlayTurns.DRAIN_EXTRA_MS)
    }

    @Test fun oldRecordingsGoOnEachReturnToTheApp() {
        assertTrue(code("MainActivity.kt").substringAfter("override fun onStart()").substringBefore("override fun onDestroy()").contains("api.purgeOldRecordings()"))
    }

    @Test fun aShortenedPartIsRememberedWithTheParts() {
        val none = CondensedParts(emptyList(), false)
        val one = none.plus(JSONObject("""{"ok":true,"text":" First. "}"""))
        assertFalse("absent means not shortened", one.shortened)
        val two = one.plus(JSONObject("""{"ok":true,"text":"Second.","shortened":true}"""))
        val three = two.plus(JSONObject("""{"ok":true,"text":"Third.","shortened":false}"""))
        assertTrue(two.shortened && three.shortened); assertEquals("First.\n\nSecond.\n\nThird.", three.text)
        val kept = meta().copy(condensedKey = "k", condensedParts = three.parts, condensedShortened = three.shortened)
        assertTrue(RecordingMeta.fromJson(JSONObject(kept.toJson().toString()))!!.condensedShortened)
        assertEquals("Part of this long recording was shortened to fit. Check the note against the recording's text.", RecordingRules.SHORTENED)
        assertTrue(code("ui/ClientsScreen.kt").contains("condensed?.shortened == true"))
    }
}
