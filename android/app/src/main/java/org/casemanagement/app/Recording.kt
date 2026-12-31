package org.casemanagement.app

import android.content.Context
import android.security.keystore.KeyGenParameterSpec
import android.security.keystore.KeyProperties
import org.json.JSONArray
import org.json.JSONObject
import java.io.File
import java.io.RandomAccessFile
import java.nio.ByteBuffer
import java.security.KeyStore
import java.security.MessageDigest
import java.security.SecureRandom
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale
import java.util.TimeZone
import java.util.UUID
import javax.crypto.Cipher
import javax.crypto.KeyGenerator
import javax.crypto.SecretKey
import javax.crypto.spec.GCMParameterSpec
import javax.crypto.spec.SecretKeySpec

/*
 * 4.45.0: record a session on the phone and turn it into a case note, as the iPhone app does
 * (4.40.0), with the same server actions (recording_consent, ai_condense_transcript,
 * ai_generate_note with source "recording", add_note's recording object).
 *
 * The owner's decisions, and where each is kept in this file:
 *  - The speech is turned into text ON THIS PHONE ONLY (OnDeviceTranscriber.kt). Nothing here, or
 *    anywhere in the app, sends audio anywhere: the audio is only ever read back by the player and
 *    the on-device recogniser. Only the transcript TEXT goes to the server, when staff choose Generate.
 *  - The audio is kept on the phone for the server's keep_days, never more than KEEP_DAYS_MAX (30),
 *    then deleted (RecordingStore.purgeExpired, at each start of the app, each return to it, and whenever the list opens).
 *  - It is encrypted (AES-256-GCM, each second on its own, with a key that never leaves this phone's
 *    Keystore) and kept under noBackupFilesDir, which Android leaves out of cloud backups and device
 *    transfers; backup_rules.xml and data_extraction_rules.xml leave out everything besides.
 *  - Consent is confirmed every time: RecordingRules.mayStart refuses a recording with no confirmation.
 */

/** The server's settings for recording (me.recording, 4.40.0); null from an older server. */
data class RecordingSettings(val enabled: Boolean, val spokenNotice: Boolean, val keepDays: Int) {
    fun toJson(): JSONObject = JSONObject().put("enabled", enabled).put("spoken_notice", spokenNotice).put("keep_days", keepDays)
}

fun parseRecordingSettings(r: JSONObject?): RecordingSettings? {
    if (r == null) return null
    return RecordingSettings(r.optBoolean("enabled"), if (r.has("spoken_notice") && !r.isNull("spoken_notice")) r.optBoolean("spoken_notice", true) else true,
        RecordingRules.keepDays(if (r.has("keep_days")) r.optInt("keep_days") else null))
}

/** Why a recording stopped. */
enum class StopReason { STAFF, LIMIT, NO_SPACE, FAILED, COULD_NOT_START, CANCELLED }

/**
 * 4.49.0: which microphone a recording uses, by name: in the consent question before it starts, and said once
 * when it changes while recording (the iPhone and Mac apps' words). The phone's own microphone is asked for when
 * a Bluetooth headset is connected and nothing is plugged in, so the headset's hands-free microphone is never
 * the one recorded from (it would also drop the headset's sound to phone-call quality). Apart from Android, so
 * the unit tests run the rules; RecordingService reads the phone's devices.
 */
object MicRules {
    enum class Kind { OWN, WIRED, USB, BLUETOOTH, OTHER }
    /** One sound input of the phone: the system's id for it, what it is, and the name the phone gives it (a headset's own name). */
    data class Mic(val id: Int, val kind: Kind, val product: String = "")

    fun name(mic: Mic): String = when (mic.kind) {
        Kind.OWN -> "Phone microphone"
        Kind.WIRED -> "Wired headset microphone"
        Kind.USB -> mic.product.trim().ifEmpty { "USB microphone" }
        Kind.BLUETOOTH -> mic.product.trim().ifEmpty { "Bluetooth headset" }
        Kind.OTHER -> mic.product.trim().ifEmpty { "Another microphone" }
    }

    private fun plugged(inputs: List<Mic>): Mic? = inputs.firstOrNull { it.kind == Kind.WIRED } ?: inputs.firstOrNull { it.kind == Kind.USB }

    /**
     * The microphone to ask the phone for, or null to leave the choice to the phone: its own, when a Bluetooth
     * headset's microphone is there and nothing is plugged in (a wired or USB microphone was plugged in to be used).
     */
    fun preferred(inputs: List<Mic>): Mic? =
        if (inputs.any { it.kind == Kind.BLUETOOTH } && plugged(inputs) == null) inputs.firstOrNull { it.kind == Kind.OWN } else null

    /** The microphone a recording started now would use: one plugged in, else the phone's own, else whatever there is. */
    fun expected(inputs: List<Mic>): Mic? = plugged(inputs) ?: inputs.firstOrNull { it.kind == Kind.OWN } ?: inputs.firstOrNull { it.kind != Kind.BLUETOOTH } ?: inputs.firstOrNull()

    fun microphoneLine(name: String): String = "Microphone: $name."
    fun phoneMicrophoneInsteadLine(own: String, headset: String): String =
        "Microphone: $own. The phone's own microphone is used so the sound in $headset stays at full quality."

    /** The end of the consent question ("" when the phone names no microphone). [headset]: the Bluetooth headset the sound plays to, if any. */
    fun consentLine(inputs: List<Mic>, headset: String?): String {
        val mic = expected(inputs) ?: return ""
        return if (mic.kind == Kind.OWN && !headset.isNullOrBlank()) phoneMicrophoneInsteadLine(name(mic), headset.trim()) else microphoneLine(name(mic))
    }

    /** Said once when the microphone changed while recording. */
    fun changedMessage(name: String): String = "Now recording from $name."

    /** Whether a change is said: only a microphone with another name than the one last named ([named]; null: none yet). */
    fun changed(named: String?, now: String?): Boolean = !now.isNullOrBlank() && now != named

    /** 4.49.0: the names the app itself gives a microphone ([name]); a headset's or a USB microphone's own name is the phone's. */
    val OWN_NAMES = listOf("Phone microphone", "Wired headset microphone", "USB microphone", "Bluetooth headset", "Another microphone")

    /**
     * 4.49.0: the app's own microphone sentences with those names. A screen reader may say them
     * while the microphone is on, so they are kept out of a transcript (RecordingRules.OWN_PHRASES).
     */
    val OWN_SENTENCES: List<String> = OWN_NAMES.flatMap { listOf(changedMessage(it), microphoneLine(it)) }

    /** 4.49.0: the fixed words of [phoneMicrophoneInsteadLine] before and after the headset's name. */
    const val INSTEAD_BEFORE = "The phone's own microphone is used so the sound in"
    const val INSTEAD_AFTER = "stays at full quality"

    private val said = LinkedHashSet<String>()

    /**
     * 4.49.0: a microphone's name the app said while recording ("Now recording from NAME."), so that
     * sentence can be taken out of the transcript when the name is a headset's own. In memory only.
     */
    fun noteSaid(name: String) {
        val n = name.trim()
        if (n.isEmpty()) return
        synchronized(said) { said.add(n); while (said.size > 20) said.remove(said.first()) }
    }

    fun saidNames(): List<String> = synchronized(said) { said.toList() }
}

/** The rules shared with the iPhone app (RecordingRules in SessionRecording.swift), word for word where they are words. */
object RecordingRules {
    /**
     * 4.49.0: said in every Sign out confirmation, as the iPhone app: signing out deletes this phone's
     * recordings, and those with no saved note are named first. null when there are none.
     */
    fun signOutWarning(count: Int, withoutNote: Int): String? = when {
        count <= 0 -> null
        withoutNote > 0 -> "The $count session ${if (count == 1) "recording" else "recordings"} on this phone ${if (count == 1) "is" else "are"} deleted too" +
            (if (count == 1) ", and its note is not saved yet." else ", and $withoutNote of them ${if (withoutNote == 1) "has" else "have"} no saved note yet.") +
            " Write ${if (withoutNote == 1) "its note" else "their notes"} first if you need ${if (withoutNote == 1) "it" else "them"}."
        else -> "The $count session ${if (count == 1) "recording" else "recordings"} on this phone ${if (count == 1) "is" else "are"} deleted too."
    }

    /** The longest recording: 6 hours (the server's RECORDING_MAX_SECONDS). */
    const val MAX_SECONDS = 6 * 3600
    /** 4.45.0 (2.2.1): the limit is said before recording starts, and ten minutes before it is reached. */
    const val LIMIT_WARNING_MINUTES = 10
    const val LIMIT_TEXT = "One recording can be up to 6 hours long."
    const val RECORD_MORE = "To record more of this session, save this note, then record again in a new note."
    /** Said once, ten minutes before the limit, with [RECORD_MORE] after it (SessionRecorder.LIMIT_WARNING). */
    const val LIMIT_SOON = "This recording stops in $LIMIT_WARNING_MINUTES minutes, at 6 hours, the longest one recording can be."
    /** Said once when a paused recording goes on. */
    const val RESUMED = "Recording again."

    /**
     * 4.45.0 (W2-6): for as long as a recording is in its last ten minutes, the recording's panel and the bar on
     * every other screen say when it stops by itself and how to record more; null before then. It is part of the
     * line that says the recording's time (no stop of its own, and not a live region), and it stays until the recording ends.
     */
    fun limitNote(seconds: Int): String? {
        if (!warnNow(seconds)) return null
        val minutes = Math.ceil((MAX_SECONDS - seconds) / 60.0).toInt().coerceAtLeast(1)
        return "It stops by itself at 6 hours: about $minutes ${if (minutes == 1) "minute of recording is" else "minutes of recording are"} left. $RECORD_MORE"
    }

    /** The bar shown on every screen but the note form while a session is recorded. */
    fun barText(paused: Boolean, seconds: Int): String =
        (if (paused) "A session recording is paused." else "A session is being recorded.") + (limitNote(seconds)?.let { " $it" } ?: "")

    /** Whether the warning is due: within the last [LIMIT_WARNING_MINUTES] minutes before the limit. */
    fun warnNow(seconds: Int): Boolean = seconds >= MAX_SECONDS - LIMIT_WARNING_MINUTES * 60 && seconds < MAX_SECONDS
    /** The owner's decision: a recording is kept 30 days. The server's number is used, never a longer one. */
    const val KEEP_DAYS_MAX = 30
    const val SAMPLE_RATE = 16_000
    /** One second of sound: 16 kHz, one channel, 16 bits. */
    const val CHUNK_BYTES = SAMPLE_RATE * 2
    /** Free space needed to start (6 hours of uncompressed sound, with room to spare) and to go on. */
    const val MIN_START_BYTES = 800_000_000L
    const val MIN_GO_ON_BYTES = 150_000_000L
    const val NO_SPACE = "There isn't enough free space on this phone to record. Free up space and try again."
    /** A transcript longer than this goes to the AI in condensed parts first. */
    const val PLAIN_LIMIT = 20_000
    const val CONDENSE_PART_CHARS = 18_000
    const val MAX_CONDENSE_PARTS = 20
    const val TOO_LONG = "That recording is too long to turn into one note. Split the session into shorter recordings."
    const val SPOKEN_NOTICE = "This session is being recorded for case notes."
    const val STARTED = "Recording started."
    /** 4.45.0: how long "Recording started." waits for the spoken notice to end, at most. */
    const val NOTICE_WAIT_MS = 8000L
    /** 4.45.0: a spoken notice that has not begun to be said this long after the recording started counts as not played. */
    const val NOTICE_START_MS = 6000L
    /**
     * 4.45.0: said once, and shown for as long as the recording goes on, when the spoken notice was asked for and
     * the phone could not say it: the staff member says it themselves. It names no client (it can be a notification).
     */
    const val NOTICE_NOT_SPOKEN = "The spoken notice was not played. Say it to the client yourself now: “$SPOKEN_NOTICE” The recording has started."
    /** Whether "Recording started." waits for the spoken notice: only when the notice is said and a screen reader would talk over it. */
    fun waitsForNotice(spokenNotice: Boolean, screenReader: Boolean): Boolean = spokenNotice && screenReader
    const val PAUSED = "Recording paused. Choose Resume to go on."
    const val INTERRUPTED = "Recording paused because a call or another app took the microphone. Choose Resume to go on."
    /** Said once, and shown on the recording's panel and bar, while the microphone gives nothing at all ([MicrophoneWatch]). */
    const val MIC_SILENT = "No sound has come from the microphone for a minute. Check that it is not muted and that it is the right one."
    /** 4.49.0: the notification's words when the microphone changed while the app was not in front (it names no device: the app does, when opened). */
    const val MIC_CHANGED = "Recording: the microphone changed. Open the app to hear which one is used."
    private const val NOTICE_NOT_SPOKEN_HEAD = "The spoken notice was not played."
    private const val NOTICE_SAY_IT = "Say it to the client yourself now"
    private const val NOTICE_NOT_SPOKEN_TAIL = "The recording has started."
    /**
     * The app's own sentences, taken out of a transcript if the microphone heard the screen reader say them
     * while it was recording. 4.45.0 (W2-7): all of them, not only "Recording paused…" and "Recording started.":
     * "Recording again." (said after a resume), the ten-minute warning, and the sentence said when the spoken
     * notice could not be played; the two long ones whole, and sentence by sentence in case the phone heard only
     * part. The spoken notice itself, said by the phone's voice or by the staff member, stays: it documents itself.
     */
    val OWN_PHRASES = listOf(
        NOTICE_NOT_SPOKEN, NOTICE_NOT_SPOKEN_HEAD, "$NOTICE_SAY_IT: “$SPOKEN_NOTICE”", NOTICE_SAY_IT, NOTICE_NOT_SPOKEN_TAIL,
        "$LIMIT_SOON $RECORD_MORE", LIMIT_SOON, RECORD_MORE,
        INTERRUPTED, PAUSED, STARTED, RESUMED, MIC_SILENT) +
        // 4.49.0: and the microphone sentences ("Now recording from Phone microphone.", "Microphone: Phone microphone."), as the iPhone app's list.
        MicRules.OWN_SENTENCES

    /** A number the app says, as the phone may write it when it hears it. */
    private val NUMBER_WORDS = mapOf("6" to "six", LIMIT_WARNING_MINUTES.toString() to "ten")

    /**
     * One of the app's sentences as the phone may write it down when it hears it: its words in order, in any
     * case, with any punctuation or none between them and after them, and a number as figures or as a word.
     */
    private fun ownPattern(phrase: String): Regex {
        val words = Regex("[\\p{L}\\p{N}]+").findAll(phrase).map { it.value }.toList()
        val body = words.joinToString("[^\\p{L}\\p{N}]+") { w -> NUMBER_WORDS[w]?.let { "(?:$w|$it)" } ?: Regex.escape(w) }
        return Regex("(?<![\\p{L}\\p{N}])$body(?![\\p{L}\\p{N}])[.!?…”\"’']*", RegexOption.IGNORE_CASE)
    }

    /**
     * 4.49.0: a sentence of the app's with a name in the middle that the app does not choose (a headset's):
     * its own words before and after, with one to eight words between.
     */
    private fun ownPatternAround(before: String, after: String): Regex {
        fun words(s: String) = Regex("[\\p{L}\\p{N}]+").findAll(s).joinToString("[^\\p{L}\\p{N}]+") { Regex.escape(it.value) }
        return Regex("(?<![\\p{L}\\p{N}])" + words(before) + "[^\\p{L}\\p{N}]+(?:[\\p{L}\\p{N}]+[^\\p{L}\\p{N}]+){1,8}?" + words(after) + "(?![\\p{L}\\p{N}])[.!?…”\"’']*", RegexOption.IGNORE_CASE)
    }

    /** The longest first, so a whole sentence goes before a part of it could. */
    private val OWN_PATTERNS: List<Regex> by lazy {
        listOf(ownPatternAround(MicRules.INSTEAD_BEFORE, MicRules.INSTEAD_AFTER)) + OWN_PHRASES.sortedByDescending { it.length }.map { ownPattern(it) }
    }
    /** Sound is turned into text in parts of about this long, each cut where the room is quietest. */
    const val PART_SECONDS = 50
    const val QUIET_SEARCH_SECONDS = 3
    const val NO_SCREEN_LOCK = "Recording: this phone has no screen lock, so a recording could not be kept safely on it. Set a screen lock in the phone's Settings, then try again."
    const val MIC_OFF = "Recording: microphone access is off. Turn it on in the phone's Settings, under Apps, this app, Permissions, Microphone, then try again."
    const val CANNOT = "Recording needs a phone that can turn speech into text on the phone itself. This phone can't, so recording is off."
    const val RECORDING_OFF = "Session recording is turned off. An administrator can turn it on in AI assistant settings."
    const val PERMISSION_TITLE = "Allow the microphone to record this session?"
    const val PERMISSION_TEXT = "The phone will ask to use the microphone, and to show a notification with Stop while a session is being recorded. " +
        "The recording stays on this phone, is turned into text on this phone, and is never sent anywhere."
    const val CONSENT_TEXT_HEAD = "Only continue if everyone on this session agreed to be recorded. The recording stays on this phone and is deleted after "
    const val CONSENT_YES = "Everyone agreed, record"
    const val STOP_TO_LEAVE = "Stop recording? The recording so far is kept on this phone."
    const val TURNING = "Turning the recording into text on this phone…"
    const val NOW_TEXT = "The recording is now text in the rough notes box."

    /* Only part of a recording is text: said on the button, in the notice and before Generate, never passed off as all of it. */
    const val NOW_PART_TEXT = "Only part of the recording is text. That part is in the rough notes box."
    const val PUT_TEXT = "Put the recording's text in the rough notes box"
    const val PUT_PART_TEXT = "Put the part of the recording that is text in the rough notes box"
    const val TURN_INTO_TEXT = "Turn the recording into text"
    const val TURN_REST = "Turn the rest of the recording into text"
    const val TURN_AGAIN = "Turn the whole recording into text again"
    const val GENERATE_PART_TITLE = "Only part of this recording is text. Generate the note from that part?"
    const val GENERATE_PART_YES = "Generate from the part"
    /** [running]: the rest is being turned into text now. */
    fun generatePartText(canGoOn: Boolean, running: Boolean): String =
        if (running) "The rest is being turned into text now. To use the whole recording, choose Cancel and wait until it has finished."
        else "To use the whole recording, choose Cancel, then ${if (canGoOn) TURN_REST else TURN_AGAIN}."
    /** After [NOW_TEXT] or [NOW_PART_TEXT] when the text could not be written to the recording's details. */
    const val TEXT_NOT_KEPT = "It could not be kept with the recording: check this phone's free space."
    /** After a stop's message when the recording's details could not be written (the sound itself is kept). */
    const val DETAILS_NOT_SAVED = "Its details could not be saved yet. Free up space on this phone, then open the app again."
    const val NOTE_NOT_MARKED = "The recording's details could not be updated, so Recordings on this phone may still say it has no note."

    /** What Stop turning into text says: what there is, and the button that goes on. */
    fun stoppedTurning(meta: RecordingMeta?): String = when {
        meta == null || meta.transcript.isNullOrBlank() -> "Stopped. No text was made yet. The recording is kept; choose $TURN_INTO_TEXT to go on."
        meta.transcriptComplete -> "Stopped. The text made from the recording before is kept."
        else -> "Stopped. The text made so far is kept with the recording. Choose ${if (meta.canGoOn) TURN_REST else TURN_AGAIN} to go on."
    }

    /* The earlier text of a recording in the rough notes box is replaced, not added to (the iPhone app's words). */
    const val REPLACE_TITLE = "Replace the text from this recording in the rough notes box?"
    const val REPLACE_TEXT = "The text from this recording could not be told apart from what was typed, so the whole box is replaced."
    const val REPLACE_YES = "Replace"
    const val NOT_REPLACED = "The rough notes box was not changed. The new text is kept with the recording."

    /**
     * The rough notes box with a recording's [text] put in it, or null when the person is asked first.
     * [earlier]: this recording's text as it was put there before. Where that is found it is replaced;
     * with none put there before, the text goes after anything typed; when there was one and it
     * cannot be found (it was edited), nothing is changed without asking.
     */
    fun placing(text: String, box: String, earlier: List<String>): String? {
        val new = text.trim()
        val before = earlier.map { it.trim() }.filter { it.isNotEmpty() }
        if (box.isBlank()) return new
        before.forEach { old -> val at = box.indexOf(old); if (at >= 0) return box.replaceRange(at, at + old.length, new) }
        if (new.isNotEmpty() && box.contains(new)) return box
        return if (before.isEmpty()) appending(new, box) else null
    }

    /** Whether the button that puts the recording's text in the box is offered: not while the box already holds it, or what was put there is being edited. */
    fun offersText(meta: RecordingMeta, box: String): Boolean {
        val text = meta.transcript?.trim().orEmpty()
        return text.isNotEmpty() && (box.isBlank() || (meta.boxTranscript?.trim() != text && !box.contains(text)))
    }

    /** Said once with the drafted note when the server had to shorten a part of a long recording. */
    const val SHORTENED = "Part of this long recording was shortened to fit. Check the note against the recording's text."

    /* The start, between "Everyone agreed, record" and the recording itself ([StartGate]). */
    const val NOT_STARTED_LEFT = "The recording was not started, because the note was left."
    const val NOT_STARTED_AWAY = "Recording: the recording was not started, because the app was left or locked first. Choose Record session to try again."
    /** How long a start waits for its form to be on the screen again (the phone was turned), at most. */
    const val FORM_WAIT_MS = 4_000L

    /**
     * Whether a note's kept draft takes the recording [newId]: it names none, names this one, or names one
     * that is gone or has its note. Never another unsaved recording (the iPhone app's draftTakesRecording).
     */
    fun draftTakesRecording(draftRecordingId: String?, newId: String, otherUnsaved: (String) -> Boolean): Boolean =
        draftRecordingId.isNullOrEmpty() || draftRecordingId == newId || !otherUnsaved(draftRecordingId)

    /** Whether a write failed because the phone is full. */
    fun isDiskFull(e: Throwable?): Boolean = generateSequence(e) { it.cause?.takeIf { c -> c !== it } }.take(10)
        .any { x -> x.message.orEmpty().let { m -> listOf("ENOSPC", "No space left", "EDQUOT", "quota exceeded").any { m.contains(it, ignoreCase = true) } } }
    /** recording_consent is waited for this long; unanswered, the recording starts and the note carries the confirmation. */
    const val CONSENT_WAIT_MS = 5_000L

    fun keepDays(server: Int?): Int = (server ?: KEEP_DAYS_MAX).let { if (it < 1) KEEP_DAYS_MAX else it }.coerceAtMost(KEEP_DAYS_MAX)

    fun consentTitle(clientName: String): String = "Record this session with ${clientName.ifBlank { "this client" }}?"
    /** 4.49.0: [microphone]: which microphone it would use ([MicRules.consentLine]), at the end. */
    fun consentText(keepDays: Int, microphone: String = ""): String = CONSENT_TEXT_HEAD + keepDays(keepDays) + " days. " + LIMIT_TEXT + if (microphone.isBlank()) "" else " $microphone"

    /** The Record session label: with TalkBack on, one sentence in the label (no extra stop) asks for headphones. */
    fun recordLabel(screenReader: Boolean): String =
        if (screenReader) "Record session (with TalkBack, wear headphones so its speech isn't recorded)" else "Record session"

    /** Consent is confirmed every time: a recording may start only with the confirmation's time on it. */
    fun mayStart(meta: RecordingMeta): Boolean = meta.consentConfirmedAt.length == 19 && meta.owner > 0 && meta.clientId > 0

    /** Recording is offered only when the server allows it and the AI note generator is there (a raw transcript is never the note by default). */
    fun allowed(settings: RecordingSettings?, hasDraftAi: Boolean): Boolean = settings?.enabled == true && hasDraftAi

    /** "YYYY-MM-DD HH:MM:SS" in the site's time zone, as add_note's recording fields take it. */
    fun siteTimestamp(millis: Long, zone: String): String =
        SimpleDateFormat("yyyy-MM-dd HH:mm:ss", Locale.US).apply { timeZone = TimeZone.getTimeZone(zone) }.format(Date(millis))

    fun isExpired(startedAt: Long, now: Long, keepDays: Int): Boolean = now - startedAt >= keepDays(keepDays) * 86_400_000L

    /** Days until it is deleted, a part day counted as a day (a new one: keepDays; 0 once due). */
    fun daysLeft(startedAt: Long, now: Long, keepDays: Int): Int {
        val left = keepDays(keepDays) * 86_400_000L - (now - startedAt)
        return if (left <= 0) 0 else Math.ceil(left / 86_400_000.0).toInt()
    }

    fun enoughToStart(available: Long?): Boolean = available == null || available >= MIN_START_BYTES
    fun enoughToGoOn(available: Long?): Boolean = available == null || available >= MIN_GO_ON_BYTES

    /** recording_consent's refusals that stop a recording starting: 403, 404 and 422 only. Anything else (no signal, a fault) records anyway; the note carries the confirmation. */
    fun consentRefuses(status: Int): Boolean = status == 403 || status == 404 || status == 422

    /** The confirmation time sent with the note: the server's when it answered, else the phone's; never after the recording started. */
    fun consentTime(server: String?, local: String, recordedAt: String): String {
        val chosen = if (server?.length == 19) server else local
        return if (chosen > recordedAt) recordedAt else chosen
    }

    private fun count(text: String): Int = text.codePointCount(0, text.length)
    fun needsCondensing(text: String): Boolean = count(text) > PLAIN_LIMIT

    /**
     * A long transcript in parts of at most [maxChars] characters: each cut after the last sentence
     * or line end in the second half of its window, else at the last space, else at the limit.
     */
    fun splitTranscript(text: String, maxChars: Int = CONDENSE_PART_CHARS): List<String> {
        val s = text.codePoints().toArray()
        fun space(c: Int) = Character.isWhitespace(c)
        fun piece(a: Int, b: Int) = String(s, a, b - a).trim()
        val out = mutableListOf<String>()
        var start = 0
        while (start < s.size) {
            while (start < s.size && space(s[start])) start++
            if (start >= s.size) break
            if (s.size - start <= maxChars) { out.add(piece(start, s.size)); break }
            val windowEnd = start + maxChars
            val half = start + maxChars / 2
            var cut = -1
            var i = windowEnd - 1
            while (i >= half) {
                val c = s[i]
                if (c == '\n'.code || ((c == '.'.code || c == '!'.code || c == '?'.code) && space(s[i + 1]))) { cut = i + 1; break }
                i--
            }
            if (cut < 0) {
                i = windowEnd - 1
                while (i > start) { if (s[i] == ' '.code) { cut = i; break }; i-- }
            }
            val end = if (cut < 0) windowEnd else cut
            out.add(piece(start, end))
            start = end
        }
        return out.filter { it.isNotEmpty() }
    }

    /** The key finished condensed parts are kept under: the SHA-256 of the transcript sent. */
    fun transcriptKey(text: String): String =
        MessageDigest.getInstance("SHA-256").digest(text.toByteArray(Charsets.UTF_8)).joinToString("") { "%02x".format(it) }

    fun condensingStatus(part: Int, of: Int): String = "Condensing the recording, part $part of $of…"

    /** 4.49.0: [micNames]: the microphones the app named aloud in this run ("Now recording from NAME."), a headset's own name included. */
    fun removingOwnPhrases(text: String, micNames: List<String> = MicRules.saidNames()): String {
        var t = text
        micNames.filter { it !in MicRules.OWN_NAMES }.sortedByDescending { it.length }.forEach { t = ownPattern(MicRules.changedMessage(it)).replace(t, "") }
        OWN_PATTERNS.forEach { t = it.replace(t, "") }
        return t.replace(Regex("[ \\t]{2,}"), " ").replace(Regex(" +\\n"), "\n").trim()
    }

    /** "1 hour 5 minutes", "2 hours", "12 minutes", "under a minute" (as the website words it). */
    fun durationWords(seconds: Int): String {
        val total = seconds.coerceAtLeast(0)
        val h = total / 3600; val m = (total % 3600) / 60
        if (h == 0 && m == 0) return "under a minute"
        return listOfNotNull(if (h > 0) "$h hour${if (h == 1) "" else "s"}" else null, if (m > 0) "$m minute${if (m == 1) "" else "s"}" else null).joinToString(" ")
    }

    fun stoppedMessage(seconds: Int): String = "Recording stopped, " + durationWords(seconds)
    /** The panel's time as TalkBack reads it when focused (it is not announced as it changes). */
    fun elapsedLabel(seconds: Int, paused: Boolean): String =
        (if (paused) "Recording paused, " else "Recording, ") + durationWords(seconds) + (limitNote(seconds)?.let { ". $it" } ?: "")
    fun clock(seconds: Int): String = seconds.coerceAtLeast(0).let { "%d:%02d:%02d".format(Locale.US, it / 3600, (it % 3600) / 60, it % 60) }

    /** The transcript after any typed text, with a blank line between. */
    fun appending(transcript: String, existing: String): String {
        val typed = existing.trim(); val text = transcript.trim()
        return when { typed.isEmpty() -> text; text.isEmpty() -> existing; else -> typed + "\n\n" + text }
    }

    fun joinParts(parts: List<String>): String = parts.map { it.trim() }.filter { it.isNotEmpty() }.joinToString(" ")

    /** The language the speech is in: Spanish (United States) when the phone's first language is Spanish, otherwise English (United States). */
    fun speechLocale(preferred: String?): String = if ((preferred ?: "en").lowercase(Locale.US).startsWith("es")) "es-US" else "en-US"

    /** The on-device language to use from those [installed]: the one wanted, else another of the same language; null when there is none. */
    fun installedLanguage(wanted: String, installed: List<String>): String? =
        installed.firstOrNull { it.equals(wanted, ignoreCase = true) }
            ?: installed.firstOrNull { it.substringBefore('-').equals(wanted.substringBefore('-'), ignoreCase = true) }

    /** Its length from the sound kept (a recording the app closed on has no clean stop), never under a second or over the limit. */
    fun durationFromBytes(pcmBytes: Long, saved: Int = 0): Int = maxOf(saved.toLong(), pcmBytes / CHUNK_BYTES).coerceIn(1, MAX_SECONDS.toLong()).toInt()

    /**
     * Where a part of the sound ends: [PART_SECONDS] on, moved back to the quietest tenth of a second
     * in its last [QUIET_SEARCH_SECONDS] seconds, so a word is not cut in two. [quiet] gives the
     * loudness of each tenth of a second in that stretch. Sample positions. [seconds]: how long a part is.
     */
    fun partEnd(start: Long, total: Long, quiet: List<Double>, seconds: Int = PART_SECONDS): Long {
        val limit = start + seconds.toLong() * SAMPLE_RATE
        if (limit >= total) return total
        if (quiet.isEmpty()) return limit
        val block = SAMPLE_RATE / 10
        val searchStart = limit - quiet.size.toLong() * block
        val quietest = quiet.indices.minByOrNull { quiet[it] } ?: return limit
        return (searchStart + quietest.toLong() * block + block / 2).coerceIn(start + 1, limit)
    }

    /** The loudest sample of [length] bytes of 16-bit little-endian sound from [from], as a fraction of full scale. */
    fun peak(pcm: ByteArray, from: Int, length: Int): Double {
        var most = 0
        var i = from
        while (i + 1 < from + length) {
            val v = ((pcm[i + 1].toInt() shl 8) or (pcm[i].toInt() and 0xFF)).toShort().toInt()
            most = maxOf(most, Math.abs(v))
            i += 2
        }
        return most / 32768.0
    }

    /** The loudness (root mean square) of each [blockSamples] of 16-bit little-endian sound. */
    fun rmsBlocks(pcm: ByteArray, blockSamples: Int): List<Double> {
        val samples = pcm.size / 2
        val out = mutableListOf<Double>()
        var i = 0
        while (i + blockSamples <= samples) {
            var sum = 0.0
            for (k in i until i + blockSamples) {
                val v = ((pcm[2 * k + 1].toInt() shl 8) or (pcm[2 * k].toInt() and 0xFF)).toShort().toDouble()
                sum += v * v
            }
            out.add(Math.sqrt(sum / blockSamples))
            i += blockSamples
        }
        return out
    }

    /** One line for a recording in the list: who, when, how long, how long it is kept, and its note. */
    fun summary(meta: RecordingMeta, now: Long, keepDays: Int, whenWords: String): String {
        val days = daysLeft(meta.startedAt, now, keepDays)
        return listOf(meta.clientName.ifBlank { "Client ${meta.clientId}" }, whenWords,
            durationWords(meta.durationSeconds) + if (meta.closedEarly) ", stopped when the app closed" else "",
            if (days <= 1) "deleted from this phone within a day" else "deleted from this phone in $days days",
            if (meta.noteSaved) "its note is saved" else "no note saved yet").joinToString(", ") + "."
    }

    fun deleteTitle(meta: RecordingMeta, whenWords: String): String =
        "Delete the recording of ${meta.clientName.ifBlank { "this client" }}'s session, $whenWords?"
    const val DELETE_TEXT = "It is removed from this phone now and cannot be brought back. A note already saved from it stays."

    /** 4.49.0: asked before a second note is written from a recording whose note is saved (the iPhone app's words). */
    const val WRITE_ANOTHER_TITLE = "A note from this recording was already saved. Write another note from it?"
    const val WRITE_ANOTHER_YES = "Write another"

    /** 4.49.0: the title and the words of what is said once, when the app opens, about recordings the app closed on (the iPhone app's words). */
    const val CUT_SHORT_TITLE = "A recording ended early"
    fun cutShortMessage(count: Int, clientName: String, seconds: Int): String {
        if (count == 1) {
            val kept = durationWords(seconds).replaceFirstChar { it.uppercase() }
            return "Your recording${if (clientName.isEmpty()) "" else " with $clientName"} ended early because the app closed. $kept of it is kept. It is under My account, Recordings on this phone."
        }
        return "$count of your recordings ended early because the app closed. What was recorded is kept. They are under My account, Recordings on this phone."
    }
}

/** One recording kept on this phone: what add_note is told about it, and what the app needs to find and read its sound. */
data class RecordingMeta(
    val id: String, val owner: Int, val server: String, val clientId: Int, val clientName: String,
    val trackId: Int?, val sessionId: Int?,
    /** When the recording started, in the site format (sent as recorded_at), and the same moment for working out when it is deleted. */
    val recordedAt: String, val startedAt: Long,
    val durationSeconds: Int = 0, val consentConfirmedAt: String, val spokenNotice: Boolean = false,
    val transcript: String? = null, val transcriptComplete: Boolean = false,
    val noteSaved: Boolean = false, val noteId: Int? = null,
    /** Stopped cleanly; false while recording (one left unfinished is recovered when the app next starts). */
    val finished: Boolean = false, val closedEarly: Boolean = false,
    val condensedKey: String? = null, val condensedParts: List<String> = emptyList(),
    /** What the rough notes box held when the app was last put away, so nothing typed over a long transcript is lost (never in the saved screen state). */
    val boxText: String? = null,
    /** Turning into text, as far as it has got: the text, the byte of the sound it goes on from (0: from the start), and whether some could not be read. */
    val partText: String? = null, val partAt: Long = 0, val partMissed: Boolean = false,
    /** This recording's text as it was last put in the rough notes box, so a newer one takes its place. */
    val boxTranscript: String? = null,
    /** The server shortened one of [condensedParts] to fit. */
    val condensedShortened: Boolean = false,
    /** This recording's own sound key (AES-256), itself kept only inside the file encrypted by the phone's Keystore. */
    val soundKey: String,
    /** 4.49.0: the app closed on it ([closedEarly]) and its owner has not been told yet (told once, when the app next opens). */
    val closedEarlyUntold: Boolean = false,
) {
    val transcriptPartial: Boolean get() = !transcript.isNullOrBlank() && !transcriptComplete
    /** Turning it into text can go on from where it stopped. */
    val canGoOn: Boolean get() = !transcriptComplete && partAt > 0

    /** The text so far, up to byte [at]. Text made before is kept while it is the whole, or longer. */
    fun withPart(text: String, at: Long, missed: Boolean): RecordingMeta = copy(partText = text, partAt = at, partMissed = missed,
        transcript = if (transcriptComplete || (transcript ?: "").length >= text.length) transcript else text)

    /** All of the sound was gone through. [missed]: some of it could not be read, so the text is only part. A new text with nothing in it takes nothing away. */
    fun withText(text: String, missed: Boolean): RecordingMeta {
        val done = copy(partText = null, partAt = 0, partMissed = false, condensedKey = null, condensedParts = emptyList(), condensedShortened = false)
        return if (text.isBlank() && !transcript.isNullOrBlank()) done else done.copy(transcript = text, transcriptComplete = !missed)
    }

    /** add_note's `recording` object, exactly the iPhone's four fields (no mode: the room). */
    fun notePayload(): JSONObject = JSONObject().put("recorded_at", recordedAt)
        .put("duration_seconds", durationSeconds.coerceIn(1, RecordingRules.MAX_SECONDS))
        .put("consent_confirmed_at", consentConfirmedAt).put("spoken_notice", spokenNotice)

    fun toJson(): JSONObject = JSONObject().put("id", id).put("owner", owner).put("server", server).put("client_id", clientId).put("client_name", clientName)
        .put("track_id", trackId ?: JSONObject.NULL).put("session_id", sessionId ?: JSONObject.NULL).put("recorded_at", recordedAt).put("started_at", startedAt)
        .put("duration_seconds", durationSeconds).put("consent_confirmed_at", consentConfirmedAt).put("spoken_notice", spokenNotice)
        .put("transcript", transcript ?: JSONObject.NULL).put("transcript_complete", transcriptComplete).put("note_saved", noteSaved)
        .put("note_id", noteId ?: JSONObject.NULL).put("finished", finished).put("closed_early", closedEarly)
        .put("condensed_key", condensedKey ?: JSONObject.NULL).put("condensed_parts", JSONArray(condensedParts))
        .put("box_text", boxText ?: JSONObject.NULL).put("sound_key", soundKey)
        .put("part_text", partText ?: JSONObject.NULL).put("part_at", partAt).put("part_missed", partMissed)
        .put("box_transcript", boxTranscript ?: JSONObject.NULL).put("condensed_shortened", condensedShortened)
        .put("closed_early_untold", closedEarlyUntold)

    companion object {
        fun fromJson(o: JSONObject): RecordingMeta? {
            val id = o.optString("id"); val key = o.optString("sound_key")
            if (id.isEmpty() || key.isEmpty()) return null
            fun int(k: String): Int? = if (o.has(k) && !o.isNull(k)) o.optInt(k) else null
            fun text(k: String): String? = if (o.has(k) && !o.isNull(k)) o.optString(k) else null
            val parts = o.optJSONArray("condensed_parts")
            return RecordingMeta(id, o.optInt("owner"), o.optString("server"), o.optInt("client_id"), o.optString("client_name"), int("track_id"), int("session_id"),
                o.optString("recorded_at"), o.optLong("started_at"), o.optInt("duration_seconds"), o.optString("consent_confirmed_at"), o.optBoolean("spoken_notice"),
                text("transcript"), o.optBoolean("transcript_complete"), o.optBoolean("note_saved"), int("note_id"), o.optBoolean("finished"), o.optBoolean("closed_early"),
                text("condensed_key"), List(parts?.length() ?: 0) { parts!!.optString(it) }, text("box_text"),
                text("part_text"), o.optLong("part_at"), o.optBoolean("part_missed"), text("box_transcript"), o.optBoolean("condensed_shortened"), key,
                o.optBoolean("closed_early_untold"))
        }

        fun newSoundKey(): String = ByteArray(32).also { SecureRandom().nextBytes(it) }.let { java.util.Base64.getEncoder().encodeToString(it) }
        fun newId(): String = UUID.randomUUID().toString().lowercase(Locale.US)
    }
}

/** A long transcript's condensed parts so far, and whether the server shortened any of them to fit. */
data class CondensedParts(val parts: List<String>, val shortened: Boolean) {
    /** With one more part, from ai_condense_transcript's [reply] (no `shortened` in it: an older server, or nothing shortened). */
    fun plus(reply: JSONObject): CondensedParts = CondensedParts(parts + reply.optString("text"), shortened || reply.optBoolean("shortened", false))
    val text: String get() = parts.map { it.trim() }.filter { it.isNotEmpty() }.joinToString("\n\n")
}

/**
 * Notices a microphone that gives nothing (muted, or the wrong one): its peak stays under
 * [QUIET_PEAK] of full scale for [QUIET_SECONDS] of recording time. Said once, until sound is heard.
 */
class MicrophoneWatch {
    enum class Step { NONE, SILENT, SOUND }
    private var quiet = 0L
    private var told = false

    /** [peak]: the loudest of the [samples] just recorded, as a fraction of full scale. */
    fun heard(peak: Double, samples: Int): Step {
        if (peak >= QUIET_PEAK) {
            quiet = 0
            return if (told) { told = false; Step.SOUND } else Step.NONE
        }
        quiet += samples
        if (told || quiet < QUIET_SECONDS * RecordingRules.SAMPLE_RATE) return Step.NONE
        told = true
        return Step.SILENT
    }

    companion object {
        const val QUIET_PEAK = 0.0005
        const val QUIET_SECONDS = 60L
    }
}

/**
 * Whether a recording whose consent was just confirmed may start now. The answer to the consent
 * record is waited for (up to 5 seconds); meanwhile the phone may be turned (the form comes back:
 * it still starts) or the person may leave the form (it never starts): nothing is recorded without
 * its form, and so its Stop, on the screen.
 */
class StartGate {
    enum class Answer { GO, WAIT, NEVER }
    private var shown = true
    private var left = false
    fun onScreen(now: Boolean) { shown = now }
    /** The form went away: for good, unless the phone is being [turned]. */
    fun gone(turned: Boolean) { shown = false; if (!turned) left = true }
    fun leave() { left = true }
    /** [staffHere]: the app is in front, not locked and not handed over ([AppFront.staffHere]). */
    fun answer(staffHere: Boolean): Answer = when { left -> Answer.NEVER; shown && staffHere -> Answer.GO; else -> Answer.WAIT }
}

/** How the phone's recogniser ended one stretch of sound: at the end of the sound given, with one result, or with nothing it could make out. */
enum class PartEnd { SESSION, RESULT, NOTHING }

/** What it made of it. [sent]: how many bytes went into the pipe to it (the last of them it may not have read). */
data class PartHeard(val text: String, val end: PartEnd, val sent: Int)

/**
 * Reads a part of a recording so that no speech is lost unsaid. Only a recogniser that ended at the
 * end of the sound is known to have heard all of it. One that ended earlier (at a pause, or finding
 * nothing) is given the part again in two halves, cut where it is quietest, down to [SMALLEST_SECONDS];
 * the fuller text is kept. A part that is silent is simply empty. What the smallest part did not
 * take is [missed]: the text is then only part of the recording. Every half is shorter, so it always
 * ends. Apart from Android, so the unit tests run it.
 */
class PartReader(private val hear: suspend (ByteArray) -> PartHeard) {
    enum class Next { KEEP, SPLIT, KEEP_PART }
    var missed = false
        private set
    /** This recogniser answers once and stops: it is given short parts from now on. */
    private var small = false
    private var taken = false
    private var tries = 0
    val windowSeconds: Int get() = if (small) SMALLEST_SECONDS else RecordingRules.PART_SECONDS

    suspend fun read(pcm: ByteArray): String {
        val heard = hear(pcm)
        tries++
        if (heard.text.isNotBlank() || heard.sent > PIPE_BYTES) taken = true
        // Nothing was ever read from the pipe: this phone's recogniser does not take a kept recording.
        if (!taken && tries >= TRIES_UNREAD) throw TranscribeException(RecordingRules.CANNOT)
        return when (next(pcm, heard)) {
            Next.KEEP -> heard.text
            Next.KEEP_PART -> { missed = true; heard.text }
            Next.SPLIT -> {
                if (heard.end == PartEnd.RESULT) small = true
                val cut = cutInTwo(pcm)
                val halves = RecordingRules.joinParts(listOf(read(pcm.copyOfRange(0, cut)), read(pcm.copyOfRange(cut, pcm.size))))
                if (halves.length >= heard.text.length) halves else heard.text
            }
        }
    }

    companion object {
        const val SMALLEST_SECONDS = 5
        const val SMALLEST_BYTES = SMALLEST_SECONDS * RecordingRules.CHUNK_BYTES
        /** What a pipe holds unread. */
        const val PIPE_BYTES = 65_536
        const val TRIES_UNREAD = 12
        /** Under this loudness (a thousandth of full scale) all through, a part is silence. */
        const val SILENCE_RMS = 33.0

        fun silent(pcm: ByteArray): Boolean = RecordingRules.rmsBlocks(pcm, RecordingRules.SAMPLE_RATE / 10).all { it < SILENCE_RMS }

        fun next(pcm: ByteArray, heard: PartHeard): Next {
            val all = heard.sent >= pcm.size
            return when {
                heard.end == PartEnd.SESSION && all -> Next.KEEP
                heard.end == PartEnd.NOTHING && heard.text.isBlank() && silent(pcm) -> Next.KEEP
                pcm.size > SMALLEST_BYTES -> Next.SPLIT
                all -> Next.KEEP
                else -> Next.KEEP_PART
            }
        }

        /** The byte to cut [pcm] at: the quietest tenth of a second in its middle half. */
        fun cutInTwo(pcm: ByteArray): Int {
            val block = RecordingRules.SAMPLE_RATE / 10
            val loud = RecordingRules.rmsBlocks(pcm, block)
            val middle = (loud.size / 4)..(loud.size * 3 / 4)
            val at = middle.filter { it in loud.indices }.minByOrNull { loud[it] } ?: return (pcm.size / 4) * 2
            return ((at * block + block / 2) * 2).coerceIn(2, pcm.size - 2)
        }
    }
}

/**
 * The sound file: one record for each second, each encrypted on its own (AES-256-GCM, a fresh
 * nonce, the second's number as the authenticated data so seconds cannot be swapped). A file cut
 * short by the app closing is still readable up to its last whole record. Pure Java crypto, so
 * the unit tests run it.
 */
object SoundFile {
    private const val IV = 12
    private const val TAG = 16
    /** A full record: length, nonce, one second of sound, tag. */
    const val RECORD_BYTES = 4 + IV + RecordingRules.CHUNK_BYTES + TAG

    fun key(meta: RecordingMeta): SecretKey = SecretKeySpec(java.util.Base64.getDecoder().decode(meta.soundKey), "AES")

    fun seal(key: SecretKey, index: Long, pcm: ByteArray, length: Int = pcm.size): ByteArray {
        val iv = ByteArray(IV).also { SecureRandom().nextBytes(it) }
        val cipher = Cipher.getInstance("AES/GCM/NoPadding")
        cipher.init(Cipher.ENCRYPT_MODE, key, GCMParameterSpec(TAG * 8, iv))
        cipher.updateAAD(ByteBuffer.allocate(8).putLong(index).array())
        val sealed = cipher.doFinal(pcm, 0, length)
        return ByteBuffer.allocate(4 + IV + sealed.size).putInt(sealed.size).put(iv).put(sealed).array()
    }

    /** Record [index]'s sound, or null when the file ends before it or it does not open (a torn last record). */
    fun open(key: SecretKey, file: RandomAccessFile, index: Long): ByteArray? {
        val at = index * RECORD_BYTES
        if (at + 4 + IV + TAG > file.length()) return null
        file.seek(at)
        val size = file.readInt()
        if (size < TAG || size > RecordingRules.CHUNK_BYTES + TAG || at + 4 + IV + size > file.length()) return null
        val iv = ByteArray(IV).also { file.readFully(it) }
        val sealed = ByteArray(size).also { file.readFully(it) }
        return try {
            val cipher = Cipher.getInstance("AES/GCM/NoPadding")
            cipher.init(Cipher.DECRYPT_MODE, key, GCMParameterSpec(TAG * 8, iv))
            cipher.updateAAD(ByteBuffer.allocate(8).putLong(index).array())
            cipher.doFinal(sealed)
        } catch (e: java.security.GeneralSecurityException) { null }
    }

    /** How many bytes of sound the file holds (whole records, and a shorter last one). */
    fun pcmBytes(key: SecretKey, file: File): Long {
        if (!file.exists()) return 0
        RandomAccessFile(file, "r").use { f ->
            val whole = f.length() / RECORD_BYTES
            // Each whole record but the last is a full second; the last is opened to be sure of it.
            var bytes = 0L
            var n = whole
            if (f.length() % RECORD_BYTES != 0L) n = whole + 1
            if (n == 0L) return 0
            bytes = (n - 1) * RecordingRules.CHUNK_BYTES
            val last = open(key, f, n - 1)
            return if (last != null) bytes + last.size else bytes
        }
    }

    /** Sound from byte [from], at most [length] bytes (less at the end of the file). */
    fun read(key: SecretKey, file: File, from: Long, length: Int): ByteArray {
        val out = java.io.ByteArrayOutputStream(length.coerceAtLeast(0))
        if (!file.exists() || length <= 0) return ByteArray(0)
        RandomAccessFile(file, "r").use { f ->
            var at = from
            val end = from + length
            while (at < end) {
                val index = at / RecordingRules.CHUNK_BYTES
                val chunk = open(key, f, index) ?: break
                val skip = (at % RecordingRules.CHUNK_BYTES).toInt()
                if (skip >= chunk.size) break
                val take = minOf(chunk.size - skip, (end - at).toInt())
                out.write(chunk, skip, take)
                at += take
                if (chunk.size < RecordingRules.CHUNK_BYTES) break
            }
        }
        return out.toByteArray()
    }
}

/**
 * The recordings kept on this phone: <id>.snd (the sound, SoundFile) and <id>.meta (its details,
 * with its sound key, encrypted with a key held in the phone's Keystore) under
 * noBackupFilesDir/recordings. Never uploaded, never backed up, never handed to another app
 * (the folder is not a FileProvider path).
 */
class RecordingStore(context: Context) {
    private val app = context.applicationContext
    /** noBackupFilesDir: Android leaves it out of cloud backups and device-to-device transfers. */
    val folder: File get() = File(app.noBackupFilesDir, FOLDER).apply { mkdirs() }

    fun soundFile(id: String) = File(folder, "$id.snd")
    private fun metaFile(id: String) = File(folder, "$id.meta")

    /** The space the phone can give this app (counting what it would clear to make room), 0 when there is none; null when it cannot say. */
    fun availableBytes(): Long? = try {
        val storage = app.getSystemService(android.os.storage.StorageManager::class.java)
        storage.getAllocatableBytes(storage.getUuidForPath(folder)).coerceAtLeast(0)
    } catch (e: Exception) { null }

    private fun masterKey(): SecretKey {
        val ks = KeyStore.getInstance("AndroidKeyStore").apply { load(null) }
        (ks.getKey(KEY_ALIAS, null) as? SecretKey)?.let { return it }
        val gen = KeyGenerator.getInstance(KeyProperties.KEY_ALGORITHM_AES, "AndroidKeyStore")
        // No "unlocked device" rule: a recording carries on, and is written, while the phone is locked.
        gen.init(KeyGenParameterSpec.Builder(KEY_ALIAS, KeyProperties.PURPOSE_ENCRYPT or KeyProperties.PURPOSE_DECRYPT)
            .setBlockModes(KeyProperties.BLOCK_MODE_GCM).setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE).setKeySize(256).build())
        return gen.generateKey()
    }

    /** Details that could not be written (the phone is full): used for as long as the app runs, and written as soon as there is room. */
    private val unsaved = java.util.concurrent.ConcurrentHashMap<String, RecordingMeta>()

    @Synchronized fun save(meta: RecordingMeta): Boolean = write(meta).also { if (it) unsaved.remove(meta.id) }

    private fun write(meta: RecordingMeta): Boolean = try {
        val cipher = Cipher.getInstance("AES/GCM/NoPadding")
        cipher.init(Cipher.ENCRYPT_MODE, masterKey())
        val sealed = cipher.doFinal(meta.toJson().toString().toByteArray(Charsets.UTF_8))
        val tmp = File(folder, meta.id + ".tmp")
        tmp.outputStream().use { it.write(cipher.iv.size); it.write(cipher.iv); it.write(sealed); it.fd.sync() }
        tmp.renameTo(metaFile(meta.id)) || run { metaFile(meta.id).delete(); tmp.renameTo(metaFile(meta.id)) }
    } catch (e: Exception) { File(folder, meta.id + ".tmp").delete(); false }

    @Synchronized fun load(id: String): RecordingMeta? = unsaved[id] ?: try {
        val raw = metaFile(id).readBytes()
        val n = raw[0].toInt()
        val cipher = Cipher.getInstance("AES/GCM/NoPadding")
        cipher.init(Cipher.DECRYPT_MODE, masterKey(), GCMParameterSpec(128, raw, 1, n))
        RecordingMeta.fromJson(JSONObject(String(cipher.doFinal(raw, 1 + n, raw.size - 1 - n), Charsets.UTF_8)))
    } catch (e: Exception) { null }

    /**
     * Changes a recording's details. Null when that was NOT written (there is no such recording, or
     * the phone is full): nothing may then say it was kept. The change still holds while the app
     * runs, and is written again later ([purgeExpired]).
     */
    fun update(id: String, change: (RecordingMeta) -> RecordingMeta): RecordingMeta? = synchronized(this) {
        val changed = change(load(id) ?: return null)
        if (save(changed)) changed else { unsaved[id] = changed; null }
    }

    private fun ids(): List<String> = (folder.listFiles() ?: emptyArray()).filter { it.name.endsWith(".meta") }.map { it.name.removeSuffix(".meta") }

    /** This account's recordings on this server, newest first. */
    fun all(owner: Int, server: String): List<RecordingMeta> =
        ids().mapNotNull { load(it) }.filter { it.owner == owner && owner > 0 && it.server == server }.sortedByDescending { it.startedAt }

    @Synchronized fun delete(id: String) {
        unsaved.remove(id)
        soundFile(id).delete(); metaFile(id).delete(); File(folder, "$id.tmp").delete()
    }

    /** Signing out, a lost-phone wipe and another organisation's server remove every recording, and the key they were kept with. */
    @Synchronized fun deleteAll(): Boolean {
        unsaved.clear()
        val gone = folder.deleteRecursively()
        try { KeyStore.getInstance("AndroidKeyStore").apply { load(null) }.deleteEntry(KEY_ALIAS) } catch (e: Exception) { }
        return gone && !File(app.noBackupFilesDir, FOLDER).exists()
    }

    /**
     * Recordings past the days they are kept are deleted (the owner's decision: 30 days), with any
     * sound file whose details cannot be read. Run at each start of the app, each return to it, and when the list opens.
     * [recordingNow]: the one being made is left alone.
     */
    @Synchronized fun purgeExpired(now: Long, keepDays: Int, recordingNow: String? = null): Int {
        var removed = 0
        unsaved.values.toList().forEach { save(it) }
        val files = folder.listFiles() ?: return 0
        val known = mutableSetOf<String>()
        files.filter { it.name.endsWith(".meta") }.forEach { f ->
            val id = f.name.removeSuffix(".meta")
            val meta = load(id)
            // Details that cannot be read (the key is gone): by the file's own age.
            val started = meta?.startedAt ?: f.lastModified()
            if (id != recordingNow && RecordingRules.isExpired(started, now, keepDays)) { delete(id); removed++ } else known.add(id)
        }
        files.filter { it.name.endsWith(".snd") || it.name.endsWith(".tmp") }.forEach { f ->
            val id = f.name.substringBeforeLast('.')
            if (id !in known && id != recordingNow) f.delete()
        }
        return removed
    }

    /** A recording the app closed on (not stopped cleanly) is kept: marked finished, with its length from the sound there is. */
    @Synchronized fun recoverUnfinished(recordingNow: String? = null) {
        ids().filter { it != recordingNow }.forEach { id ->
            val meta = load(id) ?: return@forEach
            if (meta.finished) return@forEach
            val bytes = try { SoundFile.pcmBytes(SoundFile.key(meta), soundFile(id)) } catch (e: Exception) { 0L }
            if (bytes < RecordingRules.CHUNK_BYTES / 2) delete(id)
            // 4.49.0: and its owner is told once, when the app is next open and unlocked ([takeCutShort]).
            else save(meta.copy(finished = true, closedEarly = true, closedEarlyUntold = true, durationSeconds = RecordingRules.durationFromBytes(bytes, meta.durationSeconds)))
        }
    }

    /**
     * 4.49.0: this account's recordings the app closed on that it has not been told about yet, newest first; each is
     * marked as told, so it is said once (one whose mark could not be written is not said now, and is found again).
     */
    @Synchronized fun takeCutShort(owner: Int, server: String): List<RecordingMeta> =
        all(owner, server).filter { it.closedEarlyUntold }.filter { save(it.copy(closedEarlyUntold = false)) }

    companion object {
        const val FOLDER = "recordings"
        const val KEY_ALIAS = "session_recordings_v1"
    }
}
