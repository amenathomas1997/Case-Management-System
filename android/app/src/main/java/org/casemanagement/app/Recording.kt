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
 *    then deleted (RecordingStore.purgeExpired, at each start of the app and whenever the list opens).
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

/** The rules shared with the iPhone app (RecordingRules in SessionRecording.swift), word for word where they are words. */
object RecordingRules {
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
        INTERRUPTED, PAUSED, STARTED, RESUMED)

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

    /** The longest first, so a whole sentence goes before a part of it could. */
    private val OWN_PATTERNS: List<Regex> by lazy { OWN_PHRASES.sortedByDescending { it.length }.map { ownPattern(it) } }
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
    /** recording_consent is waited for this long; unanswered, the recording starts and the note carries the confirmation. */
    const val CONSENT_WAIT_MS = 5_000L

    fun keepDays(server: Int?): Int = (server ?: KEEP_DAYS_MAX).let { if (it < 1) KEEP_DAYS_MAX else it }.coerceAtMost(KEEP_DAYS_MAX)

    fun consentTitle(clientName: String): String = "Record this session with ${clientName.ifBlank { "this client" }}?"
    fun consentText(keepDays: Int): String = CONSENT_TEXT_HEAD + keepDays(keepDays) + " days. " + LIMIT_TEXT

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

    fun removingOwnPhrases(text: String): String {
        var t = text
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
     * loudness of each tenth of a second in that stretch. Sample positions.
     */
    fun partEnd(start: Long, total: Long, quiet: List<Double>): Long {
        val limit = start + PART_SECONDS.toLong() * SAMPLE_RATE
        if (limit >= total) return total
        if (quiet.isEmpty()) return limit
        val block = SAMPLE_RATE / 10
        val searchStart = limit - quiet.size.toLong() * block
        val quietest = quiet.indices.minByOrNull { quiet[it] } ?: return limit
        return (searchStart + quietest.toLong() * block + block / 2).coerceIn(start + 1, limit)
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
    /** This recording's own sound key (AES-256), itself kept only inside the file encrypted by the phone's Keystore. */
    val soundKey: String,
) {
    val transcriptPartial: Boolean get() = transcript != null && !transcriptComplete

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
                text("condensed_key"), List(parts?.length() ?: 0) { parts!!.optString(it) }, text("box_text"), key)
        }

        fun newSoundKey(): String = ByteArray(32).also { SecureRandom().nextBytes(it) }.let { java.util.Base64.getEncoder().encodeToString(it) }
        fun newId(): String = UUID.randomUUID().toString().lowercase(Locale.US)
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

    /** The space the phone can give this app (counting what it would clear to make room); null when it cannot say. */
    fun availableBytes(): Long? = try {
        val storage = app.getSystemService(android.os.storage.StorageManager::class.java)
        storage.getAllocatableBytes(storage.getUuidForPath(folder)).takeIf { it > 0 }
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

    @Synchronized fun save(meta: RecordingMeta): Boolean = try {
        val cipher = Cipher.getInstance("AES/GCM/NoPadding")
        cipher.init(Cipher.ENCRYPT_MODE, masterKey())
        val sealed = cipher.doFinal(meta.toJson().toString().toByteArray(Charsets.UTF_8))
        val tmp = File(folder, meta.id + ".tmp")
        tmp.outputStream().use { it.write(cipher.iv.size); it.write(cipher.iv); it.write(sealed); it.fd.sync() }
        tmp.renameTo(metaFile(meta.id)) || run { metaFile(meta.id).delete(); tmp.renameTo(metaFile(meta.id)) }
    } catch (e: Exception) { false }

    @Synchronized fun load(id: String): RecordingMeta? = try {
        val raw = metaFile(id).readBytes()
        val n = raw[0].toInt()
        val cipher = Cipher.getInstance("AES/GCM/NoPadding")
        cipher.init(Cipher.DECRYPT_MODE, masterKey(), GCMParameterSpec(128, raw, 1, n))
        RecordingMeta.fromJson(JSONObject(String(cipher.doFinal(raw, 1 + n, raw.size - 1 - n), Charsets.UTF_8)))
    } catch (e: Exception) { null }

    fun update(id: String, change: (RecordingMeta) -> RecordingMeta): RecordingMeta? = synchronized(this) {
        val now = load(id) ?: return null
        change(now).also { save(it) }
    }

    private fun ids(): List<String> = (folder.listFiles() ?: emptyArray()).filter { it.name.endsWith(".meta") }.map { it.name.removeSuffix(".meta") }

    /** This account's recordings on this server, newest first. */
    fun all(owner: Int, server: String): List<RecordingMeta> =
        ids().mapNotNull { load(it) }.filter { it.owner == owner && owner > 0 && it.server == server }.sortedByDescending { it.startedAt }

    @Synchronized fun delete(id: String) {
        soundFile(id).delete(); metaFile(id).delete(); File(folder, "$id.tmp").delete()
    }

    /** Signing out, a lost-phone wipe and another organisation's server remove every recording, and the key they were kept with. */
    @Synchronized fun deleteAll(): Boolean {
        val gone = folder.deleteRecursively()
        try { KeyStore.getInstance("AndroidKeyStore").apply { load(null) }.deleteEntry(KEY_ALIAS) } catch (e: Exception) { }
        return gone && !File(app.noBackupFilesDir, FOLDER).exists()
    }

    /**
     * Recordings past the days they are kept are deleted (the owner's decision: 30 days), with any
     * sound file whose details cannot be read. Run at each start of the app and when the list opens.
     * [recordingNow]: the one being made is left alone.
     */
    @Synchronized fun purgeExpired(now: Long, keepDays: Int, recordingNow: String? = null): Int {
        var removed = 0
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
            else save(meta.copy(finished = true, closedEarly = true, durationSeconds = RecordingRules.durationFromBytes(bytes, meta.durationSeconds)))
        }
    }

    companion object {
        const val FOLDER = "recordings"
        const val KEY_ALIAS = "session_recordings_v1"
    }
}
