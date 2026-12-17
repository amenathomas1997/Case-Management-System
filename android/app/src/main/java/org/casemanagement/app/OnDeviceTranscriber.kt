package org.casemanagement.app

import android.content.Context
import android.content.Intent
import android.media.AudioFormat
import android.os.Build
import android.os.Bundle
import android.os.ParcelFileDescriptor
import android.speech.RecognitionListener
import android.speech.RecognitionSupport
import android.speech.RecognitionSupportCallback
import android.speech.RecognizerIntent
import android.speech.SpeechRecognizer
import androidx.annotation.RequiresApi
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.TimeoutCancellationException
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.launch
import kotlinx.coroutines.suspendCancellableCoroutine
import kotlinx.coroutines.withContext
import kotlinx.coroutines.withTimeout
import kotlinx.coroutines.withTimeoutOrNull
import java.util.Locale
import java.util.concurrent.atomic.AtomicLong
import kotlin.coroutines.resume
import kotlin.coroutines.resumeWithException

/*
 * 4.45.0: a recording is turned into text ON THIS PHONE ONLY (the owner's decision).
 *
 * The only recogniser this app ever makes is Android's on-device one,
 * SpeechRecognizer.createOnDeviceSpeechRecognizer (Android 12 and later), which the platform
 * defines as never sending the sound off the phone, and only after
 * SpeechRecognizer.isOnDeviceRecognitionAvailable says the phone has one. The ordinary recogniser,
 * which may use a network service, is never made, and there is no fall-back to it: a phone that
 * cannot do this cannot use recording, and is told so. Reading a kept recording into the
 * recogniser (rather than the live microphone) needs Android 13, so recording needs Android 13.
 * The one thing that may use the internet is the phone downloading its own speech model for the
 * language, which sends no sound.
 */

/** What the phone can do about turning speech into text on the phone itself. */
sealed class SpeechCheck {
    data class Ready(val language: String) : SpeechCheck()
    /** The phone can, once it has downloaded its speech model for the language. */
    data class NeedsModel(val language: String) : SpeechCheck()
    object Cannot : SpeechCheck()
}

class TranscribeException(message: String) : Exception(message)

object OnDeviceSpeech {
    /** Recording needs Android 13: the first version whose on-device recogniser reads a kept recording. */
    const val MIN_SDK = 33
    const val PART_TIMEOUT_MS = 180_000L
    const val CHECK_TIMEOUT_MS = 8_000L

    fun languageName(tag: String): String = Locale.forLanguageTag(tag).getDisplayName(Locale.US)
    fun needsModelMessage(language: String): String =
        "Recording needs the phone's speech model for ${languageName(language)}. The phone has been asked to download it: connect to the internet, wait for the download to finish, then try again. Only the model is downloaded; nothing is sent."
    fun failedMessage(code: Int): String =
        "This phone could not turn the recording into text (speech error $code). The recording is kept on this phone; try again from Recordings on this phone, under My account."
    const val TOOK_TOO_LONG = "Turning the recording into text took too long and was stopped. The recording is kept on this phone; try again from Recordings on this phone, under My account."
    const val NO_SPEECH = "No speech was found in the recording. It is kept on this phone, and can be played from Recordings on this phone, under My account."

    /** True only when the phone has an on-device recogniser. Never true below Android 13. */
    fun possible(context: Context): Boolean =
        Build.VERSION.SDK_INT >= MIN_SDK && try { SpeechRecognizer.isOnDeviceRecognitionAvailable(context) } catch (e: Exception) { false }

    /** The request: speech in [language], kept on the phone (EXTRA_PREFER_OFFLINE as well as the on-device recogniser itself). */
    fun request(context: Context, language: String): Intent = Intent(RecognizerIntent.ACTION_RECOGNIZE_SPEECH)
        .putExtra(RecognizerIntent.EXTRA_LANGUAGE_MODEL, RecognizerIntent.LANGUAGE_MODEL_FREE_FORM)
        .putExtra(RecognizerIntent.EXTRA_LANGUAGE, language)
        .putExtra(RecognizerIntent.EXTRA_PREFER_OFFLINE, true)
        .putExtra(RecognizerIntent.EXTRA_CALLING_PACKAGE, context.packageName)
        .putExtra(RecognizerIntent.EXTRA_MAX_RESULTS, 1)

    /**
     * Whether this phone can turn speech in the wanted language into text on the phone, asked before a
     * recording may start. A phone whose recogniser does not answer the question is let through:
     * it is still the on-device recogniser, and a failure is said when the text is made.
     */
    suspend fun check(context: Context): SpeechCheck {
        if (!possible(context)) return SpeechCheck.Cannot
        if (Build.VERSION.SDK_INT < MIN_SDK) return SpeechCheck.Cannot
        val wanted = RecordingRules.speechLocale(Locale.getDefault().toLanguageTag())
        return withContext(Dispatchers.Main) { withTimeoutOrNull(CHECK_TIMEOUT_MS) { ask(context.applicationContext, wanted) } ?: SpeechCheck.Ready(wanted) }
    }

    @RequiresApi(33)
    private suspend fun ask(context: Context, wanted: String): SpeechCheck = suspendCancellableCoroutine { cont ->
        val recognizer = try { SpeechRecognizer.createOnDeviceSpeechRecognizer(context) } catch (e: Exception) { cont.resume(SpeechCheck.Cannot); return@suspendCancellableCoroutine }
        var done = false
        fun answer(a: SpeechCheck) {
            if (done) return
            done = true
            try { recognizer.destroy() } catch (e: Exception) { }
            if (cont.isActive) cont.resume(a)
        }
        try {
            recognizer.checkRecognitionSupport(request(context, wanted), context.mainExecutor, object : RecognitionSupportCallback {
                override fun onSupportResult(support: RecognitionSupport) {
                    val installed = RecordingRules.installedLanguage(wanted, support.installedOnDeviceLanguages)
                    val later = RecordingRules.installedLanguage(wanted, support.supportedOnDeviceLanguages + support.pendingOnDeviceLanguages)
                    when {
                        installed != null -> answer(SpeechCheck.Ready(installed))
                        later != null -> {
                            // The phone downloads its own model; no sound is involved.
                            try { recognizer.triggerModelDownload(request(context, later)) } catch (e: Exception) { }
                            answer(SpeechCheck.NeedsModel(later))
                        }
                        else -> answer(SpeechCheck.Cannot)
                    }
                }
                override fun onError(error: Int) {
                    answer(if (error == SpeechRecognizer.ERROR_LANGUAGE_NOT_SUPPORTED || error == SpeechRecognizer.ERROR_LANGUAGE_UNAVAILABLE) SpeechCheck.Cannot else SpeechCheck.Ready(wanted))
                }
            })
        } catch (e: Exception) { answer(SpeechCheck.Ready(wanted)) }
        cont.invokeOnCancellation { context.mainExecutor.execute { done = true; try { recognizer.destroy() } catch (e: Exception) { } } }
    }

    /**
     * One part of a recording as text: the sound is handed to the on-device recogniser through a pipe
     * inside this phone. Returns the text, how the recogniser ended and how much of the sound went to it;
     * [PartReader] decides from that whether all of it was heard.
     */
    @RequiresApi(33)
    suspend fun part(context: Context, pcm: ByteArray, language: String): PartHeard {
        val written = AtomicLong(0)
        return try {
            withContext(Dispatchers.Main) { withTimeout(PART_TIMEOUT_MS) { listen(context.applicationContext, pcm, language, written) } }
        } catch (e: TimeoutCancellationException) {
            // Nothing was read at all: this phone's recogniser does not take a kept recording.
            throw TranscribeException(if (written.get() <= PartReader.PIPE_BYTES && pcm.size > 256_000) RecordingRules.CANNOT else TOOK_TOO_LONG)
        }
    }

    @RequiresApi(33)
    private suspend fun listen(context: Context, pcm: ByteArray, language: String, written: AtomicLong): PartHeard = suspendCancellableCoroutine { cont ->
        val pipe = ParcelFileDescriptor.createPipe()
        val recognizer = try { SpeechRecognizer.createOnDeviceSpeechRecognizer(context) } catch (e: Exception) {
            pipe.forEach { try { it.close() } catch (x: Exception) { } }
            cont.resumeWithException(TranscribeException(RecordingRules.CANNOT)); return@suspendCancellableCoroutine
        }
        val pieces = mutableListOf<String>()
        var done = false
        fun close() {
            try { recognizer.destroy() } catch (e: Exception) { }
            pipe.forEach { try { it.close() } catch (e: Exception) { } }
        }
        fun add(results: Bundle?) { results?.getStringArrayList(SpeechRecognizer.RESULTS_RECOGNITION)?.firstOrNull()?.trim()?.takeIf { it.isNotEmpty() }?.let { pieces.add(it) } }
        fun finish(end: PartEnd, error: TranscribeException? = null) {
            if (done) return
            done = true
            val sent = written.get().toInt()
            close()
            if (!cont.isActive) return
            if (error != null) cont.resumeWithException(error) else cont.resume(PartHeard(RecordingRules.joinParts(pieces), end, sent))
        }
        recognizer.setRecognitionListener(object : RecognitionListener {
            override fun onReadyForSpeech(params: Bundle?) {}
            override fun onBeginningOfSpeech() {}
            override fun onRmsChanged(rmsdB: Float) {}
            override fun onBufferReceived(buffer: ByteArray?) {}
            override fun onEndOfSpeech() {}
            override fun onPartialResults(partialResults: Bundle?) {}
            override fun onEvent(eventType: Int, params: Bundle?) {}
            override fun onSegmentResults(segmentResults: Bundle) { add(segmentResults) }
            override fun onEndOfSegmentedSession() { finish(PartEnd.SESSION) }
            override fun onResults(results: Bundle?) { add(results); finish(PartEnd.RESULT) }
            override fun onError(error: Int) {
                when (error) {
                    // Silence, or nothing it could make out: not a failure. Whether that is all there is, PartReader decides.
                    SpeechRecognizer.ERROR_NO_MATCH, SpeechRecognizer.ERROR_SPEECH_TIMEOUT -> finish(PartEnd.NOTHING)
                    SpeechRecognizer.ERROR_INSUFFICIENT_PERMISSIONS -> finish(PartEnd.NOTHING, TranscribeException(RecordingRules.MIC_OFF))
                    SpeechRecognizer.ERROR_LANGUAGE_NOT_SUPPORTED, SpeechRecognizer.ERROR_LANGUAGE_UNAVAILABLE -> finish(PartEnd.NOTHING, TranscribeException(needsModelMessage(language)))
                    else -> finish(PartEnd.NOTHING, TranscribeException(failedMessage(error)))
                }
            }
        })
        try {
            recognizer.startListening(request(context, language)
                .putExtra(RecognizerIntent.EXTRA_AUDIO_SOURCE, pipe[0])
                .putExtra(RecognizerIntent.EXTRA_AUDIO_SOURCE_CHANNEL_COUNT, 1)
                .putExtra(RecognizerIntent.EXTRA_AUDIO_SOURCE_ENCODING, AudioFormat.ENCODING_PCM_16BIT)
                .putExtra(RecognizerIntent.EXTRA_AUDIO_SOURCE_SAMPLING_RATE, RecordingRules.SAMPLE_RATE)
                .putExtra(RecognizerIntent.EXTRA_SEGMENTED_SESSION, RecognizerIntent.EXTRA_AUDIO_SOURCE))
        } catch (e: Exception) { finish(PartEnd.NOTHING, TranscribeException(RecordingRules.CANNOT)); return@suspendCancellableCoroutine }
        // The sound goes into the pipe from another thread; the pipe's other end is the recogniser on this phone.
        Thread({
            try {
                ParcelFileDescriptor.AutoCloseOutputStream(pipe[1]).use { out ->
                    var at = 0
                    while (at < pcm.size) {
                        val n = minOf(3200, pcm.size - at)
                        out.write(pcm, at, n)
                        at += n
                        written.set(at.toLong())
                    }
                }
            } catch (e: Exception) { }
        }, "recording-to-text").start()
        cont.invokeOnCancellation { context.mainExecutor.execute { done = true; close() } }
    }
}

/**
 * How turning a recording into text ended: [ok] with its [text] (which is also kept with the
 * recording), or the reason said once. [earlier]: the recording's text as it may be in the rough
 * notes box already, which the new text takes the place of.
 */
data class TranscriptOutcome(val id: String, val ok: Boolean, val message: String, val text: String = "", val earlier: List<String> = emptyList())

/**
 * The one recording being turned into text, for every screen: the work carries on when the screen
 * that asked for it is left, the phone is turned or the app locks, and what is done so far is
 * kept on the recording as it goes, with the place it got to, so it goes on from there.
 *
 * No foreground service keeps it going in the background. None of the types Android 14 and 15 allow
 * fits without a Play Console declaration but shortService, which ends after about three minutes and
 * does not let the recogniser be used from the background. When the phone stops the work because the
 * app was away, it goes on by itself when the app is back ([hear]); if the phone closed the app, "Turn
 * the rest of the recording into text" goes on from the place kept.
 */
object Transcriptions {
    var runningId by mutableStateOf<String?>(null)
        private set
    /** Percent of the sound done. */
    var percent by mutableIntStateOf(0)
        private set
    var outcome by mutableStateOf<TranscriptOutcome?>(null)
    /** A text waiting for the answer to "Replace the text from this recording in the rough notes box?" (here, so a turned phone still asks). */
    var asking by mutableStateOf<TranscriptOutcome?>(null)
    private var job: Job? = null
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.Main)

    /** Stops, and forgets any text not yet put in its box (sign-out: it is client text). What is done so far stays on the recording. */
    fun cancel() {
        job?.cancel(); job = null
        runningId = null
        outcome = null; asking = null
    }

    /** [again]: from the start, even when some or all of it is text already; otherwise it goes on from where it stopped. */
    fun start(context: Context, store: RecordingStore, id: String, again: Boolean = false) {
        if (runningId != null) return
        outcome = null; asking = null; percent = 0; runningId = id
        val app = context.applicationContext
        job = scope.launch {
            val result = try {
                run(app, store, id, again)
            } catch (e: TranscribeException) {
                TranscriptOutcome(id, false, e.message ?: OnDeviceSpeech.failedMessage(0))
            } catch (e: kotlinx.coroutines.CancellationException) {
                throw e
            } catch (e: Exception) {
                TranscriptOutcome(id, false, OnDeviceSpeech.failedMessage(0))
            }
            if (runningId == id) { runningId = null; outcome = result }
        }
    }

    /** The recording's text as just put in the rough notes box, kept so that a newer one can take its place. */
    fun placed(store: RecordingStore, id: String, text: String): Job =
        scope.launch(Dispatchers.IO) { store.update(id) { it.copy(boxTranscript = text.trim()) } }

    /** One part, as the recogniser hears it. A part that failed while the app was away (Android may stop it then) is heard again once the app is back. */
    @RequiresApi(33)
    private suspend fun hear(context: Context, pcm: ByteArray, language: String): PartHeard {
        while (true) {
            val left = AppFront.left
            try {
                return OnDeviceSpeech.part(context, pcm, language)
            } catch (e: TranscribeException) {
                if (AppFront.started && AppFront.left == left) throw e
                snapshotFlow { AppFront.started }.first { it }
                delay(500)
            }
        }
    }

    private suspend fun run(context: Context, store: RecordingStore, id: String, again: Boolean): TranscriptOutcome {
        if (Build.VERSION.SDK_INT < OnDeviceSpeech.MIN_SDK) throw TranscribeException(RecordingRules.CANNOT)
        val language = when (val c = OnDeviceSpeech.check(context)) {
            is SpeechCheck.Ready -> c.language
            is SpeechCheck.NeedsModel -> throw TranscribeException(OnDeviceSpeech.needsModelMessage(c.language))
            SpeechCheck.Cannot -> throw TranscribeException(RecordingRules.CANNOT)
        }
        val meta = withContext(Dispatchers.IO) { store.load(id) } ?: throw TranscribeException("That recording is no longer on this phone.")
        val key = SoundFile.key(meta)
        val file = store.soundFile(id)
        val total = withContext(Dispatchers.IO) { SoundFile.pcmBytes(key, file) }
        if (total < RecordingRules.CHUNK_BYTES / 2) throw TranscribeException(OnDeviceSpeech.NO_SPEECH)
        val from = if (!again && meta.canGoOn) meta.partAt.coerceAtMost(total) else 0L
        val pieces = mutableListOf<String>()
        if (from > 0) meta.partText?.let { pieces.add(it) }
        var missed = from > 0 && meta.partMissed
        val reader = PartReader { hear(context, it, language) }
        var at = from
        var keptAt = from
        percent = ((at * 100) / total).toInt().coerceIn(0, 100)
        while (at < total) {
            val seconds = reader.windowSeconds
            val window = seconds * RecordingRules.CHUNK_BYTES
            val pcm = withContext(Dispatchers.IO) {
                val all = SoundFile.read(key, file, at, window)
                if (all.size < window || at + all.size >= total) all else {
                    // Cut where the room is quietest in the last seconds, so a word is not cut in two.
                    val tail = minOf(RecordingRules.QUIET_SEARCH_SECONDS, seconds / 2) * RecordingRules.CHUNK_BYTES
                    val quiet = RecordingRules.rmsBlocks(all.copyOfRange(all.size - tail, all.size), RecordingRules.SAMPLE_RATE / 10)
                    val end = RecordingRules.partEnd(at / 2, total / 2, quiet, seconds)
                    all.copyOf(((end - at / 2) * 2).toInt().coerceIn(2, all.size))
                }
            }
            if (pcm.isEmpty()) {
                // A second of the file that does not open: left out, and the text is then not all of it.
                missed = true
                at = (at / RecordingRules.CHUNK_BYTES + 1) * RecordingRules.CHUNK_BYTES
                continue
            }
            val text = reader.read(pcm)
            if (text.isNotBlank()) pieces.add(text)
            at += pcm.size
            percent = ((at * 100) / total).toInt().coerceIn(0, 100)
            // What is done so far is kept with the place it got to, marked as not the whole recording yet.
            if (at - keptAt >= KEEP_EVERY_BYTES && at < total) {
                val soFar = RecordingRules.removingOwnPhrases(RecordingRules.joinParts(pieces))
                val upTo = at; val some = missed || reader.missed
                withContext(Dispatchers.IO) { store.update(id) { it.withPart(soFar, upTo, some) } }
                keptAt = at
            }
        }
        val text = RecordingRules.removingOwnPhrases(RecordingRules.joinParts(pieces))
        val part = missed || reader.missed
        // Read before it is replaced: what of this recording may be in the rough notes box already.
        val (earlier, kept) = withContext(Dispatchers.IO) {
            listOfNotNull(store.load(id)?.boxTranscript, meta.transcript?.takeIf { again }) to (store.update(id) { it.withText(text, part) } != null)
        }
        if (text.isBlank()) return TranscriptOutcome(id, false, OnDeviceSpeech.NO_SPEECH)
        val message = (if (part) RecordingRules.NOW_PART_TEXT else RecordingRules.NOW_TEXT) + if (kept) "" else " " + RecordingRules.TEXT_NOT_KEPT
        return TranscriptOutcome(id, true, message, text, earlier)
    }

    /** How much more sound is done before the text so far is written again: about one part. */
    private const val KEEP_EVERY_BYTES = 40L * RecordingRules.CHUNK_BYTES
}
