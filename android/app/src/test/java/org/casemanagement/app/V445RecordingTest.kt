package org.casemanagement.app

import org.casemanagement.app.ui.ROUGH_STATE_LIMIT
import org.casemanagement.app.ui.recordingNoteRoute
import org.casemanagement.app.ui.recordingsAbout
import org.json.JSONObject
import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.io.File
import java.io.RandomAccessFile

/**
 * 4.45.0: session recording on Android, held to the owner's decisions: the speech is turned into
 * text on the phone only, the sound never leaves it and is never backed up, it is kept 30 days,
 * and consent is confirmed every time.
 */
class V445RecordingTest {
    private val main = File("src/main")
    private val app = File(main, "java/org/casemanagement/app")
    private fun source(name: String) = File(app, name).readText()
    private fun allSources() = app.walkTopDown().filter { it.isFile && it.name.endsWith(".kt") }.toList()
    /** Code only: comments are where the rule is explained, and may name what is forbidden. */
    private fun code(text: String) = text.replace(Regex("/\\*[\\s\\S]*?\\*/"), "").lines().joinToString("\n") { it.substringBefore("//") }

    private fun meta(consent: String = "2026-12-08 09:59:58", owner: Int = 7, client: Int = 12) = RecordingMeta(
        "id-1", owner, "https://example.test", client, "Jordan Example", 3, 44, "2026-12-08 10:00:00", 1_800_000_000_000L,
        consentConfirmedAt = consent, soundKey = RecordingMeta.newSoundKey())

    /* ---------- On this phone only ---------- */

    @Test fun onlyTheOnDeviceRecogniserIsEverMade() {
        val made = allSources().flatMap { f -> Regex("SpeechRecognizer\\.create\\w+").findAll(code(f.readText())).map { f.name to it.value } }
        assertTrue("the on-device recogniser is made", made.isNotEmpty())
        // 4.45.0 (parity): the voice assistant's spoken COMMANDS (never a recording) may fall back to the phone's own
        // speech service, as the iPhone app does; a session recording is still turned into text on the phone only.
        made.filter { it.first != "VoiceScreen.kt" }.forEach { (file, call) ->
            assertEquals("in $file", "SpeechRecognizer.createOnDeviceSpeechRecognizer", call)
            assertEquals("OnDeviceTranscriber.kt", file)
        }
        assertTrue(made.any { it.first == "OnDeviceTranscriber.kt" })
        listOf("Recording.kt", "RecordingService.kt", "OnDeviceTranscriber.kt").forEach { assertFalse(it, code(source(it)).contains("createSpeechRecognizer(")) }
        val t = code(source("OnDeviceTranscriber.kt"))
        assertTrue(t.contains("SpeechRecognizer.isOnDeviceRecognitionAvailable(context)"))
        assertTrue(t.contains("RecognizerIntent.EXTRA_PREFER_OFFLINE, true"))
        // Only the voice assistant's own dictation (4.30.0, not a recording) may start the phone's speech screen.
        allSources().filter { it.name != "VoiceScreen.kt" && it.name != "OnDeviceTranscriber.kt" }.forEach {
            assertFalse(it.name, code(it.readText()).contains("ACTION_RECOGNIZE_SPEECH"))
        }
        assertEquals(33, OnDeviceSpeech.MIN_SDK)
    }

    @Test fun theSoundIsNeverSentAnywhere() {
        // The sound file is read in three places only: to write it, to play it, and to hand it to the on-device recogniser.
        val readers = allSources().filter { code(it.readText()).contains("soundFile(") }.map { it.name }.toSet()
        assertEquals(setOf("Recording.kt", "RecordingService.kt", "OnDeviceTranscriber.kt"), readers)
        listOf("Recording.kt", "RecordingService.kt", "OnDeviceTranscriber.kt").forEach { name ->
            val c = code(source(name))
            listOf("HttpURLConnection", "java.net.", "URL(", "api.call", "Socket", "FileProvider", "ACTION_SEND").forEach { assertFalse("$name has $it", c.contains(it)) }
        }
        // What the server is sent is text: the transcript in parts, and the note's four facts about the recording.
        val p = meta().copy(durationSeconds = 125, spokenNotice = true).notePayload()
        assertEquals(setOf("recorded_at", "duration_seconds", "consent_confirmed_at", "spoken_notice"), p.keys().asSequence().toSet())
        assertEquals(125, p.getInt("duration_seconds"))
        val ui = code(File(app, "ui/RecordingScreens.kt").readText())
        assertTrue(ui.contains("\"ai_condense_transcript\"") && ui.contains("\"recording_consent\""))
        assertTrue(code(File(app, "ui/ClientsScreen.kt").readText()).contains("request.put(\"source\", \"recording\")"))
        // The folder is not one the app can hand to another app.
        assertFalse(File(main, "res/xml/file_paths.xml").readText().contains("recordings"))
    }

    /* ---------- Kept 30 days, encrypted, never in a backup ---------- */

    @Test fun keptThirtyDaysAndNoLonger() {
        assertEquals(30, RecordingRules.KEEP_DAYS_MAX)
        assertEquals(30, RecordingRules.keepDays(null))
        assertEquals(30, RecordingRules.keepDays(90))
        assertEquals(30, RecordingRules.keepDays(0))
        assertEquals(14, RecordingRules.keepDays(14))
        val day = 86_400_000L
        assertFalse(RecordingRules.isExpired(0, 30 * day - 1, 30))
        assertTrue(RecordingRules.isExpired(0, 30 * day, 30))
        assertTrue("a server saying 90 still means 30", RecordingRules.isExpired(0, 30 * day, 90))
        assertEquals(30, RecordingRules.daysLeft(0, 0, 30))
        assertEquals(1, RecordingRules.daysLeft(0, 30 * day - 5, 30))
        assertEquals(0, RecordingRules.daysLeft(0, 31 * day, 30))
        // Deleted by itself at each start of the app and when the list opens; and all of them with the account.
        assertTrue(code(source("Api.kt")).contains("recordings.purgeExpired(now, recordingKeepDays"))
        assertTrue(code(File(app, "ui/RecordingScreens.kt").readText()).contains("api.recordings.purgeExpired("))
        val clear = code(source("Api.kt")).substringAfter("private fun clearIdentity")
        assertTrue(clear.substringBefore("store.remove(\"userPerms\"").contains("recordings.deleteAll()"))
        assertTrue(recordingsAbout(90).contains("30 days"))
    }

    @Test fun neverInABackupOrADeviceTransfer() {
        assertTrue(code(source("Recording.kt")).contains("File(app.noBackupFilesDir, FOLDER)"))
        val manifest = File(main, "AndroidManifest.xml").readText()
        assertTrue(manifest.contains("android:allowBackup=\"false\""))
        val rules = File(main, "res/xml/data_extraction_rules.xml").readText()
        listOf("cloud-backup", "device-transfer").forEach { part ->
            val block = rules.substringAfter("<$part>").substringBefore("</$part>")
            assertTrue(part, block.contains("<exclude domain=\"file\" path=\".\" />"))
            assertFalse(part, block.contains("<include"))
        }
        val old = File(main, "res/xml/backup_rules.xml").readText()
        assertTrue(old.contains("<exclude domain=\"file\" path=\".\" />") && !old.contains("<include"))
    }

    @Test fun theSoundIsEncryptedSecondBySecond() {
        val m = meta()
        val key = SoundFile.key(m)
        val one = ByteArray(RecordingRules.CHUNK_BYTES) { (it % 251).toByte() }
        val two = ByteArray(RecordingRules.CHUNK_BYTES) { (it % 13).toByte() }
        val tail = ByteArray(9_000) { 5 }
        val file = File.createTempFile("sound", ".snd")
        try {
            file.outputStream().use { it.write(SoundFile.seal(key, 0, one)); it.write(SoundFile.seal(key, 1, two)); it.write(SoundFile.seal(key, 2, tail)) }
            val raw = file.readBytes()
            assertEquals(2L * SoundFile.RECORD_BYTES + 4 + 12 + 9_000 + 16, raw.size.toLong())
            // Not the sound itself on disk.
            assertFalse(String(raw, Charsets.ISO_8859_1).contains(String(one.copyOf(64), Charsets.ISO_8859_1)))
            assertEquals(2L * RecordingRules.CHUNK_BYTES + 9_000, SoundFile.pcmBytes(key, file))
            assertArrayEquals(two.copyOfRange(100, 300), SoundFile.read(key, file, RecordingRules.CHUNK_BYTES + 100L, 200))
            assertArrayEquals(one.copyOfRange(31_990, 32_000) + two.copyOfRange(0, 10), SoundFile.read(key, file, 31_990, 20))
            assertEquals(9_000, SoundFile.read(key, file, 2L * RecordingRules.CHUNK_BYTES, 50_000).size)
            RandomAccessFile(file, "r").use { f ->
                // Another recording's key opens nothing, and a second cannot be put in another's place.
                assertNull(SoundFile.open(SoundFile.key(meta()), f, 0))
                assertNotNull(SoundFile.open(key, f, 1))
            }
            val swapped = File.createTempFile("sound", ".snd")
            swapped.outputStream().use { it.write(SoundFile.seal(key, 1, two)); it.write(SoundFile.seal(key, 0, one)) }
            RandomAccessFile(swapped, "r").use { f -> assertNull(SoundFile.open(key, f, 0)) }
            swapped.delete()
            // The app closing in the middle of a second: what was whole is still read.
            RandomAccessFile(file, "rw").use { it.setLength(2L * SoundFile.RECORD_BYTES + 500) }
            assertEquals(2L * RecordingRules.CHUNK_BYTES, SoundFile.pcmBytes(key, file))
        } finally { file.delete() }
        val store = code(source("Recording.kt"))
        assertTrue(store.contains("\"AndroidKeyStore\"") && store.contains("AES/GCM/NoPadding"))
    }

    /* ---------- Consent, every time ---------- */

    @Test fun noRecordingWithoutTheConfirmation() {
        assertTrue(RecordingRules.mayStart(meta()))
        assertFalse(RecordingRules.mayStart(meta(consent = "")))
        assertFalse(RecordingRules.mayStart(meta(owner = 0)))
        assertFalse(RecordingRules.mayStart(meta(client = 0)))
        val service = code(source("RecordingService.kt"))
        // Refused where the recording is started, and again inside the service before the microphone is opened.
        assertEquals(2, Regex("!RecordingRules\\.mayStart\\(meta\\)").findAll(service).count())
        // The one place a recording is started is the answer to the consent question, asked each time (nothing remembers a yes).
        val starts = allSources().flatMap { f -> Regex("RecordingService\\.start\\(").findAll(code(f.readText())).map { f.name } }
        assertEquals(listOf("RecordingScreens.kt"), starts)
        val ui = code(File(app, "ui/RecordingScreens.kt").readText())
        val asked = ui.substringAfter("if (asking) Confirm(RecordingRules.consentTitle(clientName), RecordingRules.consentText(api.recordingKeepDays), RecordingRules.CONSENT_YES")
        assertTrue(asked.contains("RecordingService.start("))
        assertTrue(asked.substringBefore("RecordingService.start(").contains("api.call(\"recording_consent\""))
        assertFalse(ui.contains("consentRemembered") || ui.contains("dontAskAgain"))
        assertEquals("Record this session with Jordan Example?", RecordingRules.consentTitle("Jordan Example"))
        assertEquals("Only continue if everyone on this session agreed to be recorded. The recording stays on this phone and is deleted after 30 days. One recording can be up to 6 hours long.", RecordingRules.consentText(30))
        assertEquals("Everyone agreed, record", RecordingRules.CONSENT_YES)
    }

    @Test fun consentTimesAndRefusalsAsTheIphone() {
        assertTrue(RecordingRules.consentRefuses(403) && RecordingRules.consentRefuses(404) && RecordingRules.consentRefuses(422))
        assertFalse(RecordingRules.consentRefuses(0) || RecordingRules.consentRefuses(500))
        assertEquals("2026-12-08 09:59:59", RecordingRules.consentTime("2026-12-08 09:59:59", "2026-12-08 09:59:50", "2026-12-08 10:00:00"))
        assertEquals("2026-12-08 09:59:50", RecordingRules.consentTime(null, "2026-12-08 09:59:50", "2026-12-08 10:00:00"))
        assertEquals("never after the recording started", "2026-12-08 10:00:00", RecordingRules.consentTime("2026-12-08 10:00:03", "2026-12-08 09:59:50", "2026-12-08 10:00:00"))
        assertEquals("2026-12-08 10:00:00", RecordingRules.siteTimestamp(1_796_745_600_000L, "America/Chicago"))
        assertEquals(5_000L, RecordingRules.CONSENT_WAIT_MS)
    }

    /* ---------- Obvious and stoppable; asked for only when starting ---------- */

    @Test fun aRecordingIsAForegroundMicrophoneServiceWithStop() {
        val manifest = File(main, "AndroidManifest.xml").readText()
        listOf("RECORD_AUDIO", "FOREGROUND_SERVICE_MICROPHONE", "POST_NOTIFICATIONS").forEach { assertTrue(it, manifest.contains("android.permission.$it")) }
        val service = manifest.substringAfter("<service").substringBefore("/>")
        // Round 2: "shortService" is there only so a start that finds the microphone permission gone can stop without ending the app (ServiceTypes).
        assertTrue(service.contains(".RecordingService") && service.contains("android:exported=\"false\"") && service.contains("android:foregroundServiceType=\"microphone|shortService\""))
        val s = code(source("RecordingService.kt"))
        // A recording is only ever made as a microphone service (android.content.pm.ServiceInfo.FOREGROUND_SERVICE_TYPE_MICROPHONE).
        assertEquals(android.content.pm.ServiceInfo.FOREGROUND_SERVICE_TYPE_MICROPHONE, ServiceTypes.toRecord(34))
        assertTrue(s.contains("foregroundAs(ServiceTypes.toRecord(Build.VERSION.SDK_INT), notification(false))"))
        assertTrue(s.contains(".addAction(0, \"Stop recording\", action(ACTION_STOP))"))
        assertTrue(s.contains(".setOngoing(true)"))
        // The notification names no one.
        assertFalse(s.substringAfter("private fun notification").substringBefore("companion object").contains("clientName"))
        // Permissions are asked for in one place: after the app's own explanation, when Record session is chosen.
        val ui = code(File(app, "ui/RecordingScreens.kt").readText())
        assertEquals(1, Regex("permission\\.launch\\(").findAll(ui).count())
        assertTrue(ui.substringAfter("if (explaining) Confirm(RecordingRules.PERMISSION_TITLE, RecordingRules.PERMISSION_TEXT").substringBefore("if (asking)").contains("permission.launch("))
        allSources().filter { it.name !in setOf("RecordingScreens.kt", "RemindersUi.kt", "VoiceScreen.kt") }.forEach { assertFalse(it.name, code(it.readText()).contains("Manifest.permission.RECORD_AUDIO)") && code(it.readText()).contains(".launch(")) }
        // Stop is on the note form, on every other screen, and Back asks first.
        assertTrue(ui.contains("PrimaryButton(\"Stop recording\")") && ui.contains("fun RecordingBar()") && ui.contains("BackHandler(enabled = !leaving)"))
        assertTrue(code(File(app, "ui/RootScreen.kt").readText()).contains("RecordingBar()"))
        assertEquals("Record session (with TalkBack, wear headphones so its speech isn't recorded)", RecordingRules.recordLabel(true))
        assertEquals("Record session", RecordingRules.recordLabel(false))
    }

    /* ---------- The iPhone's rules ---------- */

    @Test fun transcriptsAreSplitAndCondensedAsTheIphone() {
        assertFalse(RecordingRules.needsCondensing("a".repeat(20_000)))
        assertTrue(RecordingRules.needsCondensing("a".repeat(20_001)))
        val sentence = "The client practised the screen reader today. "
        val text = sentence.repeat(1_000)
        val parts = RecordingRules.splitTranscript(text)
        assertTrue(parts.size == 3 && parts.all { it.length <= 18_000 })
        assertTrue(parts.dropLast(1).all { it.endsWith(".") })
        assertEquals(text.trim().replace(" ", ""), parts.joinToString("").replace(" ", ""))
        assertEquals(listOf("aaaa", "aaaa", "aa"), RecordingRules.splitTranscript("a".repeat(10), 4))
        assertEquals(listOf("one two", "three"), RecordingRules.splitTranscript("one two three", 9))
        assertEquals(64, RecordingRules.transcriptKey("x").length)
        assertEquals("Condensing the recording, part 2 of 3…", RecordingRules.condensingStatus(2, 3))
        assertEquals(20, RecordingRules.MAX_CONDENSE_PARTS)
        assertEquals(6 * 3600, RecordingRules.MAX_SECONDS)
    }

    @Test fun wordsAndTimesAsTheIphone() {
        assertEquals("1 hour 5 minutes", RecordingRules.durationWords(3_900))
        assertEquals("2 hours", RecordingRules.durationWords(7_200))
        assertEquals("under a minute", RecordingRules.durationWords(40))
        assertEquals("Recording stopped, 12 minutes", RecordingRules.stoppedMessage(720))
        assertEquals("Recording paused, 12 minutes", RecordingRules.elapsedLabel(720, true))
        assertEquals("0:12:34", RecordingRules.clock(754))
        assertEquals("typed\n\nsaid", RecordingRules.appending(" said ", "typed "))
        assertEquals("said", RecordingRules.appending("said", "  "))
        assertEquals("We began. Then we stopped.", RecordingRules.removingOwnPhrases("We began. Recording paused. Choose Resume to go on. Then we stopped."))
        assertEquals("es-US", RecordingRules.speechLocale("es-MX"))
        assertEquals("en-US", RecordingRules.speechLocale("fr-FR"))
        assertEquals("en-GB", RecordingRules.installedLanguage("en-US", listOf("de-DE", "en-GB")))
        assertNull(RecordingRules.installedLanguage("en-US", listOf("de-DE")))
        assertTrue(RecordingRules.enoughToStart(800_000_000L) && !RecordingRules.enoughToStart(799_999_999L) && RecordingRules.enoughToStart(null))
        assertTrue(RecordingRules.allowed(RecordingSettings(true, true, 30), true))
        assertFalse(RecordingRules.allowed(RecordingSettings(true, true, 30), false) || RecordingRules.allowed(RecordingSettings(false, true, 30), true) || RecordingRules.allowed(null, true))
    }

    @Test fun settingsNotesAndDetailsAreReadAndKept() {
        val me = parseMe(JSONObject("""{"ok":true,"user":{"id":7,"name":"Sam Example"},"recording":{"enabled":true,"spoken_notice":false,"keep_days":30,"calls":true}}"""))
        assertEquals(RecordingSettings(true, false, 30), me.recording)
        assertNull(parseMe(JSONObject("""{"ok":true,"user":{"id":7,"name":"Sam Example"}}""")).recording)
        val note = parseNote(JSONObject("""{"id":5,"subject":"Session","recording":{"summary":"Drafted from a session recording, 12 minutes."}}"""))
        assertEquals("Drafted from a session recording, 12 minutes.", note.recordingSummary)
        assertTrue(org.casemanagement.app.ui.noteRowLines(note).contains("Drafted from a session recording, 12 minutes."))
        val m = meta().copy(durationSeconds = 720, transcript = "said", transcriptComplete = true, condensedKey = "k", condensedParts = listOf("a", "b"), boxText = "typed")
        assertEquals(m, RecordingMeta.fromJson(JSONObject(m.toJson().toString())))
        assertEquals("trackNote/12/3?session=44", recordingNoteRoute(m))
        assertEquals("note/12", recordingNoteRoute(m.copy(trackId = null, sessionId = null)))
        assertTrue(RecordingRules.summary(m, m.startedAt, 30, "Tuesday").contains("deleted from this phone in 30 days"))
        assertEquals("Delete the recording of Jordan Example's session, Tuesday?", RecordingRules.deleteTitle(m, "Tuesday"))
        assertTrue(ROUGH_STATE_LIMIT < 100_000)
    }

    @Test fun soundIsCutWhereItIsQuiet() {
        val rate = RecordingRules.SAMPLE_RATE
        assertEquals(100L, RecordingRules.partEnd(0, 100, emptyList()))
        assertEquals(50L * rate, RecordingRules.partEnd(0, 100L * rate, emptyList()))
        val quiet = List(30) { if (it == 10) 1.0 else 500.0 }
        assertEquals(47L * rate + 10 * 1_600 + 800, RecordingRules.partEnd(0, 100L * rate, quiet))
        val pcm = ByteArray(6_400)
        for (i in 1_600 until 3_200) { val v = if (i % 2 == 0) 1_000 else -1_000; pcm[2 * i] = (v and 0xFF).toByte(); pcm[2 * i + 1] = (v shr 8).toByte() }
        assertEquals(listOf(0.0, 1_000.0), RecordingRules.rmsBlocks(pcm, 1_600))
        assertEquals(3, RecordingRules.durationFromBytes(3L * RecordingRules.CHUNK_BYTES + 100))
        assertEquals(1, RecordingRules.durationFromBytes(10))
    }
}
