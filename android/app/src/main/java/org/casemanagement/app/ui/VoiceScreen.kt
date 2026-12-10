package org.casemanagement.app.ui

import android.Manifest
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.content.IntentFilter
import android.content.pm.PackageManager
import android.media.AudioManager
import android.media.ToneGenerator
import android.os.Build
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import android.os.SystemClock
import android.speech.RecognitionListener
import android.speech.RecognizerIntent
import android.speech.SpeechRecognizer
import android.speech.tts.TextToSpeech
import android.view.HapticFeedbackConstants
import androidx.core.content.ContextCompat
import androidx.core.content.edit
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.Saver
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalView
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.navigation.NavHostController
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import org.casemanagement.app.Api
import org.casemanagement.app.ApiException
import org.json.JSONArray
import org.json.JSONObject
import org.casemanagement.app.parseNoteToWrite
import java.util.Locale
import java.util.UUID
import org.casemanagement.app.stillProcessing

private val NO_WORDS = setOf("no", "nope", "not", "dont", "cancel", "stop", "never", "nevermind", "wrong", "incorrect")
private val YES_WORDS = setOf("yes", "yeah", "yep", "ok", "okay", "sure", "confirm", "correct")
private val FILLER = setOf("please", "thanks", "thank", "you", "go", "ahead", "do", "it", "save", "that", "thats", "is", "right", "fine", "i", "im")

/** "yes", "no" or null for an answer to a confirmation, by the iPhone app's rules (no is checked first). */
fun yesOrNo(said: String): String? {
    val t = said.lowercase(Locale.US).replace("’", "'")
    // Numbers count as words, so "yes, 3" is unclear rather than a yes to the original amount.
    val words = Regex("[\\p{L}\\p{N}']+").findAll(t).map { it.value.replace("'", "") }.toList()
    if (Regex("[a-z]+n't\\b").containsMatchIn(t) || words.any { it in NO_WORDS }) return "no"
    if (words.isEmpty() || words.size > 4 || t.contains('?')) return null
    if (!words.all { it in YES_WORDS || it in FILLER }) return null
    return if (words.any { it in YES_WORDS } || t.contains("go ahead") || t.contains("do it") || t.contains("save it")) "yes" else null
}

/** The assistant's section names, as the app's screens. */
private val SECTION_ROUTES = mapOf(
    "dashboard" to "home", "home" to "home", "clients" to "clients", "schedule" to "schedule", "tasks" to "tasks", "referrals" to "referrals",
    "messages" to "messages", "equipment" to "equipment", "followups" to "followups", "follow-ups" to "followups", "device follow-ups" to "followups",
    "bookings" to "bookings", "procurement" to "procurement", "programs" to "programs", "accommodations" to "accommodations",
    "client requests" to "portalRequests", "portal requests" to "portalRequests", "contracts" to "contracts", "utilization" to "utilization",
    "knowledge base" to "kb", "kb" to "kb", "pipeline" to "pipeline", "compliance" to "compliance", "incidents" to "incidents",
    "invoices" to "invoices", "waitlist" to "waitlist", "alerts" to "alerts", "search" to "search",
)

const val VOICE_WORKING = "Working…"
const val SPEAK_ALOUD_LABEL = "Speak replies aloud (in the assistant's own voice)"
private const val SPEAK_ALOUD_KEY = "speak_replies_aloud"
private const val PAUSE_KEY = "pause_ms"
private const val VIA_READER_KEY = "replies_via_reader"
private const val AUTO_LISTEN_KEY = "auto_listen"

/** The voice assistant's own setting (no client data: one yes or no), kept on this phone. */
private fun voicePrefs(context: Context) = context.getSharedPreferences("voice_assistant", Context.MODE_PRIVATE)

/** A reply is spoken by the phone only when the person asked for it and no screen reader will read it. */
fun shouldSpeakAloud(wanted: Boolean, screenReader: Boolean): Boolean = wanted && !screenReader

/** One line of the conversation: "user", "assistant", or "note" (said by the app itself, never sent as part of the conversation). */
private data class Turn(val role: String, val text: String)

/**
 * A write the server asked to be confirmed. [idem] goes with a retry-safe write on every try of this
 * confirmation, so a retry after a lost reply is recognised by the server; [retry] is the offer to
 * try again a write whose outcome is unknown; [unclear] counts answers that were neither yes nor no.
 */
private class PendingWrite(val op: String, val params: JSONObject, val idem: String = UUID.randomUUID().toString().lowercase(), val retry: Boolean = false, val unclear: Int = 0) {
    fun sameWrite(o: PendingWrite) = op == o.op && params.toString() == o.params.toString()
    fun with(retry: Boolean = this.retry, unclear: Int = this.unclear, idem: String = this.idem) = PendingWrite(op, params, idem, retry, unclear)
    fun toJson(): JSONObject = JSONObject().put("op", op).put("params", params).put("idem", idem).put("retry", retry).put("unclear", unclear)
    companion object {
        fun fromJson(o: JSONObject?): PendingWrite? = o?.takeIf { it.optString("op").isNotEmpty() }?.let {
            PendingWrite(it.optString("op"), it.optJSONObject("params") ?: JSONObject(), it.optString("idem").ifEmpty { UUID.randomUUID().toString().lowercase() }, it.optBoolean("retry"), it.optInt("unclear"))
        }
    }
}

/** Confirmed writes that are safe to send again after a lost reply: the server recognises their key. */
private val RETRY_SAFE = setOf("log_hours", "complete_session")

/**
 * The microphone, for one request at a time. Speech for COMMANDS is turned into text as the iPhone
 * app does it: by the phone's on-device recogniser whenever the phone has one (the sound then
 * never leaves the phone), otherwise by the phone's own speech service, asked to work offline when
 * it can. (A session RECORDING is another matter: OnDeviceTranscriber.kt, on this phone only.)
 * Nothing is recorded or kept here: the sound goes from the microphone to the recogniser and only
 * the text comes back.
 *
 * The phone's recogniser ends a stretch of speech by its own idea of a pause, so the pause chosen
 * under Listening options is kept here: stretches are joined until that long has passed with
 * nothing new heard (or, for "Until I tap the microphone", until the button is pressed).
 */
private class CommandListener(context: Context) {
    interface Events {
        fun partial(text: String)
        fun heard(text: String)
        fun nothing()
        fun failed(message: String, permission: Boolean)
    }

    private val app = context.applicationContext
    private val handler = Handler(Looper.getMainLooper())
    private var recognizer: SpeechRecognizer? = null
    private var usingOnDevice = false
    /** The on-device recogniser could not take the request (no speech model for the language): the phone's own service is used from then on. */
    private var noOnDevice = false
    /** Each opening of the microphone; an answer from an earlier one is ignored. */
    private var token = 0
    private var events: Events? = null
    private var pauseMs = 0
    private var heard = ""
    private var partial = ""
    private var startedAt = 0L
    private var lastSpeechAt = 0L
    private var busyRetries = 0

    private fun now() = SystemClock.elapsedRealtime()

    fun start(pauseMs: Int, events: Events) {
        close()
        this.pauseMs = pauseMs; this.events = events
        heard = ""; partial = ""; startedAt = now(); lastSpeechAt = 0L; busyRetries = 0
        open()
        handler.postDelayed(watch, 250)
    }

    /** The pause chosen, and the time allowed to start talking, both kept here. */
    private val watch = object : Runnable {
        override fun run() {
            if (events == null) return
            val text = VoiceRules.joinHeard(heard, partial)
            if (pauseMs > 0 && text.isNotEmpty() && lastSpeechAt > 0 && now() - lastSpeechAt >= pauseMs) { finishWith(text); return }
            if (pauseMs > 0 && text.isEmpty() && now() - startedAt >= VoiceRules.startWindowMs(pauseMs)) { val e = events; close(); e?.nothing(); return }
            handler.postDelayed(this, 250)
        }
    }

    private fun make(): SpeechRecognizer? {
        if (!noOnDevice && Build.VERSION.SDK_INT >= 31 && try { SpeechRecognizer.isOnDeviceRecognitionAvailable(app) } catch (e: Exception) { false }) {
            try { return SpeechRecognizer.createOnDeviceSpeechRecognizer(app).also { usingOnDevice = true } } catch (e: Exception) { }
        }
        usingOnDevice = false
        if (!try { SpeechRecognizer.isRecognitionAvailable(app) } catch (e: Exception) { false }) return null
        return try { SpeechRecognizer.createSpeechRecognizer(app) } catch (e: Exception) { null }
    }

    private fun open() {
        val mine = ++token
        val r = recognizer ?: make()?.also { recognizer = it }
        if (r == null) { fail(VoiceRules.NO_RECOGNISER); return }
        r.setRecognitionListener(object : RecognitionListener {
            private fun first(b: Bundle?): String = b?.getStringArrayList(SpeechRecognizer.RESULTS_RECOGNITION)?.firstOrNull()?.trim().orEmpty()
            override fun onReadyForSpeech(params: Bundle?) {}
            override fun onBeginningOfSpeech() { if (mine == token) lastSpeechAt = now() }
            override fun onRmsChanged(rmsdB: Float) {}
            override fun onBufferReceived(buffer: ByteArray?) {}
            override fun onEndOfSpeech() {}
            override fun onEvent(eventType: Int, params: Bundle?) {}
            override fun onPartialResults(partialResults: Bundle?) {
                if (mine != token) return
                val t = first(partialResults)
                if (t.isNotEmpty() && t != partial) { partial = t; lastSpeechAt = now(); events?.partial(VoiceRules.joinHeard(heard, partial)) }
            }
            override fun onResults(results: Bundle?) {
                if (mine != token) return
                val t = first(results).ifEmpty { partial }
                if (t.isNotEmpty() && lastSpeechAt == 0L) lastSpeechAt = now()
                heard = VoiceRules.joinHeard(heard, t); partial = ""
                if (heard.isNotEmpty()) events?.partial(heard)
                stretchEnded()
            }
            override fun onError(error: Int) {
                if (mine != token) return
                when (error) {
                    SpeechRecognizer.ERROR_NO_MATCH, SpeechRecognizer.ERROR_SPEECH_TIMEOUT -> { heard = VoiceRules.joinHeard(heard, partial); partial = ""; stretchEnded() }
                    // 12 and 13: the language is not supported, or its speech model is not on the phone.
                    12, 13 -> if (usingOnDevice) {
                        noOnDevice = true
                        try { recognizer?.destroy() } catch (e: Exception) { }
                        recognizer = null
                        reopen()
                    } else fail(VoiceRules.NOT_AVAILABLE)
                    SpeechRecognizer.ERROR_INSUFFICIENT_PERMISSIONS -> fail(VoiceRules.MIC_OFF, permission = true)
                    SpeechRecognizer.ERROR_RECOGNIZER_BUSY -> if (busyRetries++ < 2) reopen(400) else fail(VoiceRules.NO_MICROPHONE)
                    SpeechRecognizer.ERROR_AUDIO -> fail(VoiceRules.NO_MICROPHONE)
                    // 11: the speech service went away.
                    SpeechRecognizer.ERROR_NETWORK, SpeechRecognizer.ERROR_NETWORK_TIMEOUT, SpeechRecognizer.ERROR_SERVER, 11 ->
                        VoiceRules.joinHeard(heard, partial).let { if (it.isNotEmpty()) finishWith(it) else fail(VoiceRules.NOT_AVAILABLE) }
                    else -> VoiceRules.joinHeard(heard, partial).let { if (it.isNotEmpty()) finishWith(it) else fail(VoiceRules.NOT_MADE_OUT) }
                }
            }
        })
        // OnDeviceSpeech.request: speech in the language, asked to stay on the phone (EXTRA_PREFER_OFFLINE), one result.
        val request = org.casemanagement.app.OnDeviceSpeech.request(app, "en-US").putExtra(RecognizerIntent.EXTRA_PARTIAL_RESULTS, true)
        if (pauseMs > 0) {
            // A hint only (many recognisers ignore it): the pause is kept by [watch] either way.
            request.putExtra(RecognizerIntent.EXTRA_SPEECH_INPUT_COMPLETE_SILENCE_LENGTH_MILLIS, pauseMs.toLong())
            request.putExtra(RecognizerIntent.EXTRA_SPEECH_INPUT_POSSIBLY_COMPLETE_SILENCE_LENGTH_MILLIS, pauseMs.toLong())
        }
        try { r.startListening(request) } catch (e: Exception) { fail(VoiceRules.NO_MICROPHONE) }
    }

    /** The recogniser ended a stretch by itself: listening goes on until the chosen pause has really passed. */
    private fun stretchEnded() {
        if (heard.isEmpty()) {
            if (pauseMs == 0 || now() - startedAt < VoiceRules.startWindowMs(pauseMs)) reopen() else { val e = events; close(); e?.nothing() }
            return
        }
        if (pauseMs == 0 || now() - lastSpeechAt < pauseMs) reopen() else finishWith(heard)
    }

    private fun reopen(delayMs: Long = 120) {
        val at = ++token
        handler.postDelayed({ if (events != null && token == at) open() }, delayMs)
    }

    private fun finishWith(text: String) { val e = events; close(); e?.heard(text) }
    private fun fail(message: String, permission: Boolean = false) { val e = events; close(); e?.failed(message, permission) }

    /** The microphone button pressed while listening: what was heard so far (empty when nothing was). */
    fun finish(): String { val text = VoiceRules.joinHeard(heard, partial); close(); return text }

    /** Stops listening; nothing more is reported. */
    fun close() {
        events = null
        token++
        handler.removeCallbacksAndMessages(null)
        try { recognizer?.cancel() } catch (e: Exception) { }
    }

    fun destroy() {
        close()
        try { recognizer?.destroy() } catch (e: Exception) { }
        recognizer = null
    }
}

/**
 * The hands-free conversation, as the iPhone app's SpeechController: it listens in the app (no
 * system speech screen), sends what was heard after the chosen pause, reads the reply, and in
 * hands-free listens again. A write is only ever saved after a yes: spoken, or given with the
 * Accept and Decline buttons, or typed; a confirmation never runs out. Stop is always there while
 * it listens, works or speaks, and it stops by itself when the app is left, when the app locks,
 * and after three minutes with no touch.
 */
private class VoiceController(private val api: Api, context: Context, val clientId: Int, val clientName: String, val trackId: Int, val trackTitle: String) {
    private val app = context.applicationContext
    private val prefs = voicePrefs(app)
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.Main.immediate)
    private val handler = Handler(Looper.getMainLooper())
    private val listener = CommandListener(app)
    private var tts: TextToSpeech? = null
    private var ttsReady = false
    /** 4.45.0: it was already said, on this screen, that the phone's voice is not reading replies aloud (said once). */
    private var voiceFailureSaid = false
    private var tone: ToneGenerator? = null
    /** Bumped whenever a reply stops being spoken or everything is stopped: what was started before it no longer acts. */
    private var speech = 0
    private var gen = 0
    private var listenStart = 0
    private var endLoop = false
    /** The last request or answer was typed or tapped: the microphone is not opened by itself for what follows. */
    private var typedTurn = false
    private var lastTouchAt = SystemClock.elapsedRealtime()
    private var closed = false
    /** The app was left (or locked) while an answer was on its way: the answer is shown when it comes, not spoken, and nothing listens after it. */
    private var shownOnly = false
    /** A touch on the phone as the microphone opens (set by the screen): a second cue for those who do not hear the tone. */
    var onCue: ((answer: Boolean) -> Unit)? = null

    var turns by mutableStateOf(emptyList<Turn>())
        private set
    var phase by mutableStateOf(VoicePhase.Idle)
        private set
    /** Heard so far, not sent yet. */
    var partial by mutableStateOf("")
        private set
    var pending by mutableStateOf<PendingWrite?>(null)
        private set
    /** A confirmed write whose reply was lost (it may have been saved): kept until a definite answer, so the same write said again goes out with the same key. */
    private var uncertain: PendingWrite? = null
    var handsFree by mutableStateOf(false)
    var error by mutableStateOf<String?>(null)
        private set
    var errorKey by mutableIntStateOf(0)
        private set
    var micDenied by mutableStateOf(false)
        private set
    /** The app's own explanation is shown before the phone asks for the microphone. */
    var askPermission by mutableStateOf(false)
    var link by mutableStateOf<Pair<String, String>?>(null)      // route and label
        private set
    var screen by mutableStateOf<Pair<String, String>?>(null)
        private set
    /** 4.45.0: a listen that heard nothing: shown until the microphone opens again, said once, and it never takes focus. */
    var quietNote by mutableStateOf<String?>(null)
        private set
    /** Said to the screen reader without being shown twice: a reply it reads, or a notice while the microphone is closed. */
    var readerSay by mutableStateOf<String?>(null)
        private set
    var readerKey by mutableIntStateOf(0)
        private set

    var speakAloud by mutableStateOf(prefs.getBoolean(SPEAK_ALOUD_KEY, true))
        private set
    var pauseMs by mutableIntStateOf(VoiceRules.pauseMs(prefs.getInt(PAUSE_KEY, VoiceRules.DEFAULT_PAUSE_MS)))
        private set
    var viaReader by mutableStateOf(prefs.getBoolean(VIA_READER_KEY, true))
        private set
    var autoListen by mutableStateOf(prefs.getBoolean(AUTO_LISTEN_KEY, true))
        private set

    val awaiting: Boolean get() = pending != null

    init {
        val engine = TextToSpeech(app) { status -> ttsReady = status == TextToSpeech.SUCCESS }
        engine.setOnUtteranceProgressListener(object : android.speech.tts.UtteranceProgressListener() {
            override fun onStart(utteranceId: String?) {}
            override fun onDone(utteranceId: String?) { handler.post { spoken(utteranceId, ended = true) } }
            // 4.45.0: a reply the voice failed on is not passed over in silence: it is said once that replies are not being read aloud.
            @Deprecated("Deprecated in Java") override fun onError(utteranceId: String?) { handler.post { spoken(utteranceId, ended = true, failed = true) } }
            override fun onError(utteranceId: String?, errorCode: Int) { handler.post { spoken(utteranceId, ended = true, failed = true) } }
            // Stopped by the phone, not by the assistant: it ends cleanly rather than stay on "Speaking".
            override fun onStop(utteranceId: String?, interrupted: Boolean) { handler.post { spoken(utteranceId, ended = false) } }
        })
        tts = engine
        // While it listens with nobody touching the phone, a watch stops it so the phone can lock.
        scope.launch {
            while (true) {
                delay(VoiceRules.UNATTENDED_CHECK_MS)
                if ((phase == VoicePhase.Listening || phase == VoicePhase.Confirming) && SystemClock.elapsedRealtime() - lastTouchAt >= VoiceRules.UNATTENDED_MS) {
                    quiet()
                    noteAside(VoiceRules.unattendedText(awaiting))
                }
            }
        }
    }

    /* ---------- Settings (kept on this phone; no client data) ---------- */

    fun chooseSpeakAloud(on: Boolean) {
        speakAloud = on; prefs.edit { putBoolean(SPEAK_ALOUD_KEY, on) }
        if (!on && phase == VoicePhase.Speaking) { stopSpeaking(); phase = VoicePhase.Idle }
    }
    fun choosePause(ms: Int) { pauseMs = VoiceRules.pauseMs(ms); prefs.edit { putInt(PAUSE_KEY, pauseMs) } }
    fun chooseViaReader(on: Boolean) { viaReader = on; prefs.edit { putBoolean(VIA_READER_KEY, on) } }
    fun chooseAutoListen(on: Boolean) { autoListen = on; prefs.edit { putBoolean(AUTO_LISTEN_KEY, on) } }

    /* ---------- Kept across rotation, a text-size change and process death, as plain text ---------- */

    fun saved(): String = JSONObject()
        .put("turns", JSONArray(turns.map { JSONObject().put("role", it.role).put("text", it.text) }))
        .put("pending", pending?.toJson() ?: JSONObject.NULL).put("uncertain", uncertain?.toJson() ?: JSONObject.NULL).toString()

    fun restore(text: String) {
        try {
            val o = JSONObject(text)
            turns = (o.optJSONArray("turns") ?: JSONArray()).let { a -> List(a.length()) { a.getJSONObject(it).let { t -> Turn(t.optString("role"), t.optString("text")) } } }
            pending = PendingWrite.fromJson(o.optJSONObject("pending"))
            uncertain = PendingWrite.fromJson(o.optJSONObject("uncertain"))
        } catch (e: Exception) { }
    }

    /* ---------- The microphone ---------- */

    fun micAllowed(): Boolean = ContextCompat.checkSelfPermission(app, Manifest.permission.RECORD_AUDIO) == PackageManager.PERMISSION_GRANTED

    /** The big button: start, send what was heard, or, while a reply is spoken, cut it short and listen. */
    fun micTapped() {
        typedTurn = false
        touched()
        when (phase) {
            VoicePhase.Listening, VoicePhase.Confirming -> {
                val text = listener.finish()
                partial = ""
                if (text.isNotEmpty()) handle(text) else endedWithNothing(null)
            }
            VoicePhase.Speaking, VoicePhase.Idle -> startListening(fromTap = true)
            VoicePhase.Thinking -> {}
        }
    }

    /** The phone's answer to the microphone question. */
    fun permissionAnswered(granted: Boolean) {
        if (granted) { micDenied = false; startListening(fromTap = true) }
        else { micDenied = true; problem(VoiceRules.MIC_OFF + if (awaiting) VoiceRules.STILL_WAITING else "") }
    }

    /**
     * Opens the microphone. The phone's permission is asked for only here, when the person starts
     * listening ([fromTap]), after the app has said why; a listen the assistant starts by itself
     * (hands-free, Start listening when opened) never asks.
     */
    fun startListening(fromTap: Boolean) {
        if (phase == VoicePhase.Thinking || closed) return
        stopSpeaking()
        listener.close()
        partial = ""
        endLoop = false
        if (!micAllowed()) {
            phase = VoicePhase.Idle
            if (fromTap) askPermission = true
            return
        }
        val answer = awaiting
        phase = if (answer) VoicePhase.Confirming else VoicePhase.Listening
        val mine = ++listenStart
        // The turn-taking cue is a short tone and a touch, never speech: a spoken cue would be heard by the microphone.
        try { (tone ?: ToneGenerator(AudioManager.STREAM_MUSIC, 55).also { tone = it }).startTone(if (answer) ToneGenerator.TONE_PROP_BEEP2 else ToneGenerator.TONE_PROP_BEEP, 120) } catch (e: Exception) { }
        onCue?.invoke(answer)
        // The microphone opens once the tone has ended, so the tone is not heard as speech.
        handler.postDelayed({
            if (listenStart != mine || closed || (phase != VoicePhase.Listening && phase != VoicePhase.Confirming)) return@postDelayed
            // Only now is an earlier problem cleared: had it failed again, the repeat would be said.
            error = null; micDenied = false; quietNote = null
            listener.start(pauseMs, object : CommandListener.Events {
                override fun partial(text: String) { partial = text }
                override fun heard(text: String) { partial = ""; handle(text) }
                override fun nothing() { endedWithNothing(VoiceRules.NOT_HEARD) }
                override fun failed(message: String, permission: Boolean) {
                    partial = ""; phase = VoicePhase.Idle
                    if (permission) micDenied = true
                    // A confirmation waiting on the microphone keeps waiting: the buttons or typing can still answer it.
                    problem(message + if (awaiting) VoiceRules.STILL_WAITING else "")
                }
            })
        }, 250)
    }

    /** A listen ended with nothing to act on. The hands-free loop stops here; a confirmation keeps waiting for the buttons, never against a clock. */
    private fun endedWithNothing(message: String?) {
        partial = ""
        phase = VoicePhase.Idle
        if (awaiting) noteAside("I didn't hear an answer." + VoiceRules.STILL_WAITING + " Or tap the microphone to answer by voice.")
        // 4.45.0: "I didn't hear anything" is a status, not a refusal of something pressed: it is shown and read
        // once without taking focus, so a person reading the screen is not pulled away from where they are.
        else if (message != null) { quietNote = message; readerSay = message; readerKey++ }
    }

    /** One place for every problem: shown, focused and read once; the same problem again is read again. */
    private fun problem(message: String) { error = message; errorKey++ }

    private fun touched() { lastTouchAt = SystemClock.elapsedRealtime() }

    /* ---------- Stopping ---------- */

    private fun stopSpeaking() {
        speech++
        try { tts?.stop() } catch (e: Exception) { }
    }

    /** Stops the microphone and the voice. A confirmation that was waiting keeps waiting: nothing typed or said is thrown away. */
    fun quiet() {
        handsFree = false
        listenStart++
        listener.close()
        stopSpeaking()
        partial = ""
        endLoop = false
        if (phase == VoicePhase.Thinking) shownOnly = true else phase = VoicePhase.Idle
    }

    /** The Stop button. A confirmation being asked keeps waiting for an answer; anything still on its way from the server is dropped and said. */
    fun stopTapped() {
        touched()
        if (phase == VoicePhase.Thinking) gen++
        quiet()
        if (phase == VoicePhase.Thinking && !executing) phase = VoicePhase.Idle
    }

    /** Headphones unplugged: the phone's speaker would read a client's note to the room, so it stops. */
    fun headphonesGone() {
        if (phase == VoicePhase.Idle || phase == VoicePhase.Thinking) return
        quiet()
        noteAside("Stopped because the headphones disconnected." + if (awaiting) VoiceRules.STILL_WAITING else "")
    }

    /** Leaving the screen (or the screen being made again): everything stops; the conversation and a waiting confirmation were saved. */
    fun close() {
        quiet()
        closed = true
        listener.destroy()
        handler.removeCallbacksAndMessages(null)
        scope.cancel()
        try { tts?.shutdown() } catch (e: Exception) { }
        tts = null
        try { tone?.release() } catch (e: Exception) { }
        tone = null
    }

    /** Something the person must know that is not part of the turn-taking: shown, and read by the screen reader (only ever with the microphone closed). */
    private fun noteAside(text: String) {
        turns = turns + Turn("note", text)
        readerSay = text; readerKey++
    }

    /* ---------- Answers and requests ---------- */

    /** The Accept and Decline buttons: the same as saying yes or no. */
    fun answer(accept: Boolean) {
        if (!awaiting || phase == VoicePhase.Thinking) return
        typed(if (accept) "Yes" else "No")
    }

    /** A typed request (or a typed yes or no to a waiting confirmation), handled as if said. */
    fun typed(raw: String) {
        val text = raw.trim()
        if (text.isEmpty() || phase == VoicePhase.Thinking) return
        touched()
        listenStart++
        listener.close()
        stopSpeaking()
        partial = ""
        endLoop = false
        typedTurn = true
        error = null
        handle(text)
    }

    private fun handle(text: String) {
        shownOnly = false
        turns = turns + Turn("user", text)
        // Waiting on a yes or no: resolved here, and never by guessing.
        pending?.let { p ->
            when (yesOrNo(text)) {
                "yes" -> { pending = null; execute(p) }
                "no" -> { pending = null; respond(if (p.retry) "Okay, not retried. It may already have been saved, so check before trying again." else "Okay, cancelled. Nothing was saved.") }
                else -> {
                    pending = p.with(unclear = p.unclear + 1)
                    if (p.unclear == 0) respond(if (p.retry) "Please say yes to try again, or no to stop." else "Please say yes to save, or no to cancel.")
                    else {
                        // Still waiting, but the microphone is not opened again: the buttons answer it.
                        endLoop = true
                        respond("I still couldn't tell if that was a yes or a no. Nothing is saved yet. Choose ${VoiceRules.acceptLabel(p.retry)}, or ${VoiceRules.DECLINE_LABEL}, or tap the microphone to try again.")
                    }
                }
            }
            return
        }
        phase = VoicePhase.Thinking
        val mine = gen
        scope.launch { interpret(text, mine) }
    }

    private suspend fun interpret(text: String, mine: Int) {
        val history = JSONArray()
        // Said once, as the person's own first words, so "her", "this client" and "this track" mean what is on screen.
        VoiceRules.contextSpoken(clientId, clientName, trackTitle)?.let { history.put(JSONObject().put("role", "user").put("text", it)) }
        turns.filter { it.role != "note" }.dropLast(1).takeLast(8).forEach { history.put(JSONObject().put("role", it.role).put("text", it.text)) }
        val body = JSONObject().put("transcript", text).put("history", history)
        // 4.45.0: the record on screen goes with every request too (`context`), as the iPhone app sends it.
        VoiceRules.contextParams(clientId, clientName, trackId, trackTitle)?.let { body.put("context", it) }
        try {
            val r = api.call("voice_command", body = body)
            if (mine != gen) { dropped(); return }
            dispatch(r)
        } catch (e: ApiException) {
            if (mine != gen) { dropped(); return }
            respond(e.message ?: "Something went wrong.")
        }
    }

    /** Stop was pressed (or the app was left) while the answer was on its way: nothing was saved, and it is said rather than left hanging. */
    private fun dropped() {
        if (phase == VoicePhase.Thinking) phase = VoicePhase.Idle
        noteAside("Stopped before the answer came, so nothing was done. Ask again if you still need it.")
    }

    private fun dispatch(r: JSONObject) {
        // Links offered by an earlier turn go: only this reply's client, search or section is offered.
        link = null; screen = null
        when (r.optString("action")) {
            "confirm" -> {
                val op = r.optString("do")
                if (op.isEmpty()) { respond(r.optString("speak").ifEmpty { "Okay." }); return }
                var p = PendingWrite(op, r.optJSONObject("params") ?: JSONObject())
                // The same write said again after a lost reply keeps that try's key, so the server recognises it if the first try was saved.
                uncertain?.takeIf { it.sameWrite(p) }?.let { p = p.with(idem = it.idem, retry = true) }
                pending = p
                respond(r.optString("speak"))
            }
            "navigate" -> {
                val cid = r.optInt("client_id")
                val route = SECTION_ROUTES[r.optString("section").lowercase()]
                when {
                    cid > 0 -> { link = "client/$cid" to "Open ${r.optString("client_name").ifEmpty { "the client" }}'s record"; respond(r.optString("speak").replace(Regex("^Opening[^.]*\\.?\\s*"), "").ifEmpty { "Here is the record." }) }
                    route != null -> { screen = route to r.optString("section"); respond(r.optString("speak").replace(Regex("^Opening[^.]*\\.?\\s*"), "").ifEmpty { "It's ready to open." }) }
                    r.optString("query").isNotEmpty() -> { screen = "search" to "search"; respond("Use Search to look for " + r.optString("query") + ".") }
                    else -> respond("I can't open that from the assistant: that page is on the website.")
                }
            }
            else -> {
                if (r.optInt("client_id") > 0) link = "client/${r.optInt("client_id")}" to "Open ${r.optString("client_name").ifEmpty { "the client" }}'s record"
                respond(r.optString("speak").ifEmpty { "Sorry, I didn't understand." })
            }
        }
    }

    /** A confirmed write is on its way; its outcome is always said, even after Stop or leaving the screen. */
    private var executing = false

    private fun execute(p: PendingWrite) {
        phase = VoicePhase.Thinking
        executing = true
        val mine = gen
        val safe = p.op in RETRY_SAFE
        // Kept from before it is sent: if the screen is made again while it is on its way, the same write said again keeps its key.
        if (safe) uncertain = p
        // From the account's own scope, which outlives this screen: the write's outcome is never lost with the screen.
        api.scope.launch {
            var again: PendingWrite? = null
            var result: JSONObject? = null
            val message = try {
                val body = JSONObject(p.params.toString()).put("do", p.op)
                if (safe) body.put("idem", p.idem)
                val r = api.call("voice_command", body = body)
                if (uncertain?.idem == p.idem) uncertain = null
                result = r
                r.optString("speak").ifEmpty { "Done." }
            } catch (e: ApiException) {
                // 4.29.0: "still being processed" is not an answer either: the retry keeps its key.
                val lost = e.network || e.status >= 500 || stillProcessing(e)
                when {
                    !lost && p.retry && p.op == "complete_session" && (e.message == "That session is not open." || e.message == "That session was already completed.") -> {
                        if (uncertain?.idem == p.idem) uncertain = null
                        "That session is no longer open; the first try may have completed it. Check the schedule, and its hours, before trying anything else."
                    }
                    // A refusal is a definite answer: nothing was saved by this try.
                    !lost -> { if (uncertain?.idem == p.idem) uncertain = null; e.message ?: "That was not saved." }
                    !safe -> "I couldn't confirm that was saved because the reply was lost. Check before trying again."
                    else -> {
                        again = p.with(retry = true, unclear = 0)
                        if (p.op == "log_hours") "I couldn't confirm the hours were logged because the reply was lost. Say yes to try again; they won't be logged twice. Or say no to stop."
                        else "I couldn't confirm the session was completed because the reply was lost. Say yes to try again; it won't be done twice. Or say no to stop."
                    }
                }
            }
            executing = false
            if (closed) {
                // The screen is gone: said on the screen that is open now (what was lost is offered again when the same request is made).
                Flash.message = "Voice assistant: " + if (again != null) "the reply was lost, so check before trying again." else message
                return@launch
            }
            if (mine != gen) {
                // Stopped while the save was on its way: no more turn-taking, but the outcome of a write is never dropped silently.
                if (phase == VoicePhase.Thinking) phase = VoicePhase.Idle
                pending = again
                noteAside(message + if (again != null) VoiceRules.STILL_WAITING.replace("Accept and save", VoiceRules.acceptLabel(true)) else "")
                return@launch
            }
            pending = again
            link = null; screen = null
            result?.let { r ->
                val url = r.optString("url")
                if (url.startsWith("client.php")) Regex("[?&]id=(\\d+)").find(url)?.let { m ->
                    val cid = m.groupValues[1].toInt()
                    val sid = Regex("[?&]session=(\\d+)").find(url)?.groupValues?.get(1)?.toIntOrNull() ?: 0
                    // 4.31.0: a completed session's link opens its case note in the full editor; any other is the record.
                    link = if (sid > 0) {
                        val n = parseNoteToWrite(JSONObject(r.toString()).put("client_id", cid).put("session_id", sid))
                        (n?.route ?: "client/$cid") to r.optString("url_label").ifEmpty { "Write the case note for this session" }
                    } else "client/$cid" to "Open the record"
                }
            }
            respond(message)
        }
    }

    /* ---------- Replies ---------- */

    private fun respond(text: String) {
        val route = VoiceRules.replyRoute(speakAloud, screenReaderOn(app), viaReader)
        // A question the screen reader reads is answered with the buttons (the microphone would hear the screen reader), so it says so.
        val shown = if (awaiting && route == ReplyRoute.Reader && !text.contains("Choose ")) text + " Choose ${VoiceRules.acceptLabel(pending?.retry == true)}, or ${VoiceRules.DECLINE_LABEL}, or tap the microphone to answer by voice." else text
        turns = turns + Turn("assistant", shown)
        stopSpeaking()
        if (shownOnly) {
            // Read by the screen reader if the app is in front; never by the assistant's voice, and the microphone stays closed.
            shownOnly = false
            readerSay = shown; readerKey++
            phase = VoicePhase.Idle
            return
        }
        phase = VoicePhase.Speaking
        val mine = ++speech
        when (route) {
            ReplyRoute.Reader -> {
                // Through the screen reader, so the reply also reaches a braille display. Android does not say
                // when it has finished, so the microphone does not open again by itself (VoiceRules.relisten):
                // after a generous wait the assistant is idle, and the microphone button carries on.
                readerSay = shown; readerKey++
                handler.postDelayed({ if (speech == mine && phase == VoicePhase.Speaking) afterSpeaking(byReader = true) }, VoiceRules.readerWaitMs(shown))
            }
            ReplyRoute.Voice -> {
                val started = ttsReady && try { tts?.speak(shown, TextToSpeech.QUEUE_FLUSH, null, "reply-$mine") == TextToSpeech.SUCCESS } catch (e: Exception) { false }
                if (!started) notSpoken(shown)
            }
            ReplyRoute.Shown -> afterSpeaking(byReader = false)
        }
    }

    private fun spoken(utteranceId: String?, ended: Boolean, failed: Boolean = false) {
        if (utteranceId != "reply-$speech" || phase != VoicePhase.Speaking) return     // one the assistant stopped or replaced itself
        if (failed) { notSpoken(turns.lastOrNull { it.role == "assistant" }?.text.orEmpty()); return }
        if (ended) afterSpeaking(byReader = false) else { handsFree = false; phase = VoicePhase.Idle }
    }

    /**
     * 4.45.0: the phone's voice could not read the reply [shown] aloud (no voice on the phone, or it failed). The
     * reply is on the screen; that it was not read aloud is said once on this screen, in words that stay in the
     * conversation, and with a screen reader on the reply is read by it instead. The microphone does not open by itself.
     */
    private fun notSpoken(shown: String) {
        val first = !voiceFailureSaid
        voiceFailureSaid = true
        val reader = screenReaderOn(app)
        if (first) turns = turns + Turn("note", VoiceRules.VOICE_NOT_STARTED)
        VoiceRules.unspokenSay(shown, first, reader)?.let { readerSay = it; readerKey++ }
        handsFree = false
        endLoop = false
        phase = VoicePhase.Idle
    }

    /** The reply has been read: listen again (for a yes or no, or in hands-free), or wait. */
    private fun afterSpeaking(byReader: Boolean) {
        val end = endLoop
        endLoop = false
        if (VoiceRules.relisten(end, typedTurn, awaiting, handsFree, byReader) && micAllowed()) startListening(fromTap = false)
        else phase = VoicePhase.Idle
    }
}

/** The listening options, as the iPhone app has them on the assistant's screen and in My account: kept on this phone. */
@Composable
fun VoiceOptions(pauseMs: Int, viaReader: Boolean, autoListen: Boolean, speakAloud: Boolean,
                 onPause: (Int) -> Unit, onViaReader: (Boolean) -> Unit, onAutoListen: (Boolean) -> Unit, onSpeakAloud: (Boolean) -> Unit) {
    Choice(VoiceRules.PAUSE_LABEL, pauseMs.toString(), VoiceRules.PAUSE_CHOICES) { onPause(it.toIntOrNull() ?: VoiceRules.DEFAULT_PAUSE_MS) }
    Tick(VoiceRules.VIA_READER_LABEL, viaReader, onChange = onViaReader)
    Tick(VoiceRules.AUTO_LISTEN_LABEL, autoListen, onChange = onAutoListen)
    Tick(SPEAK_ALOUD_LABEL, speakAloud, onChange = onSpeakAloud)
}

/** The same options in My account (4.45.0), for an account that has the voice assistant. */
@Composable
fun VoiceOptionsSection() {
    val prefs = voicePrefs(LocalContext.current)
    var pause by remember { mutableIntStateOf(VoiceRules.pauseMs(prefs.getInt(PAUSE_KEY, VoiceRules.DEFAULT_PAUSE_MS))) }
    var viaReader by remember { mutableStateOf(prefs.getBoolean(VIA_READER_KEY, true)) }
    var autoListen by remember { mutableStateOf(prefs.getBoolean(AUTO_LISTEN_KEY, true)) }
    var speakAloud by remember { mutableStateOf(prefs.getBoolean(SPEAK_ALOUD_KEY, true)) }
    Heading("Voice assistant")
    VoiceOptions(pause, viaReader, autoListen, speakAloud,
        { pause = VoiceRules.pauseMs(it); prefs.edit { putInt(PAUSE_KEY, pause) } },
        { viaReader = it; prefs.edit { putBoolean(VIA_READER_KEY, it) } },
        { autoListen = it; prefs.edit { putBoolean(AUTO_LISTEN_KEY, it) } },
        { speakAloud = it; prefs.edit { putBoolean(SPEAK_ALOUD_KEY, it) } })
}

/**
 * The voice assistant, as in the iPhone app: say or type what you want ("log 2 hours for Jordan"),
 * it says what it will do and saves only after you say yes. 4.45.0: it listens in the app, and in
 * hands-free it listens again after each reply. Replies are read by TalkBack when it is on (or in
 * the assistant's own voice, as chosen under Listening options), and spoken aloud otherwise.
 * [trackId] and [trackTitle]: opened from one of the client's training tracks.
 */
@Composable
fun VoiceScreen(api: Api, nav: NavHostController, clientId: Int, clientName: String, trackId: Int = 0, trackTitle: String = "") {
    val context = LocalContext.current
    val view = LocalView.current
    val saver = remember {
        Saver<VoiceController, String>(save = { it.saved() }, restore = { VoiceController(api, context, clientId, clientName, trackId, trackTitle).apply { restore(it) } })
    }
    val c = rememberSaveable(saver = saver) { VoiceController(api, context, clientId, clientName, trackId, trackTitle) }
    var input by rememberSaveable { mutableStateOf("") }
    // Start listening when opened happens once for a screen, not again when the phone is turned.
    var opened by rememberSaveable { mutableStateOf(false) }
    val busy = c.phase == VoicePhase.Thinking
    val locked = LocalAppLocked.current
    val lifecycle = androidx.lifecycle.compose.LocalLifecycleOwner.current

    DisposableEffect(c) {
        c.onCue = { answer -> view.performHapticFeedback(if (answer) HapticFeedbackConstants.LONG_PRESS else HapticFeedbackConstants.KEYBOARD_TAP) }
        // The screens stay alive behind the app lock and in the background, so the microphone and the voice stop there.
        val observer = androidx.lifecycle.LifecycleEventObserver { _, event -> if (event == androidx.lifecycle.Lifecycle.Event.ON_STOP) c.quiet() }
        lifecycle.lifecycle.addObserver(observer)
        val noisy = object : BroadcastReceiver() { override fun onReceive(ctx: Context?, intent: Intent?) { c.headphonesGone() } }
        ContextCompat.registerReceiver(context, noisy, IntentFilter(AudioManager.ACTION_AUDIO_BECOMING_NOISY), ContextCompat.RECEIVER_NOT_EXPORTED)
        onDispose {
            lifecycle.lifecycle.removeObserver(observer)
            try { context.unregisterReceiver(noisy) } catch (e: Exception) { }
            view.keepScreenOn = false
            c.close()
        }
    }
    LaunchedEffect(locked) { if (locked) c.quiet() }
    // Hands-free means nobody touches the screen: the phone is kept awake while it listens, works or speaks,
    // and may sleep again as soon as the assistant is idle (it stops by itself after three minutes with no touch).
    LaunchedEffect(c.phase) { view.keepScreenOn = c.phase != VoicePhase.Idle }
    // Start listening when opened: only when the microphone is already allowed (it is asked for only by a tap).
    // 4.45.0: never with TalkBack or another service that speaks on: it is reading this screen aloud (the examples
    // too), and the microphone took that reading for a request. Then the microphone waits for its button.
    LaunchedEffect(Unit) {
        if (opened) return@LaunchedEffect
        opened = true
        if (!VoiceRules.opensWhenOpened(c.autoListen, spokenFeedbackOn(context)) || !c.micAllowed() || c.awaiting || c.turns.isNotEmpty()) return@LaunchedEffect
        delay(800)
        // Asked again at the moment it would open: a screen reader turned on meanwhile keeps it closed.
        if (!VoiceRules.opensWhenOpened(c.autoListen, spokenFeedbackOn(context))) return@LaunchedEffect
        if (c.phase == VoicePhase.Idle && !locked && c.turns.isEmpty() && input.isEmpty()) c.startListening(fromTap = false)
    }
    val permission = rememberLauncherForActivityResult(ActivityResultContracts.RequestPermission()) { granted -> c.permissionAnswered(granted) }

    Page {
        VoiceRules.aboutText(clientId, clientName, trackTitle)?.let { Text(it) }
        if (c.turns.isEmpty()) Text(VoiceRules.INTRO)
        // 4.45.0 (W2-5): a reply the status line is saying now (read by the screen reader) is one stop, there: its row
        // here is seen all the while, and becomes the stop once the line has let the words go (Aaa.kt, oneStopWith).
        c.turns.forEachIndexed { i, t ->
            val saidNow = i == c.turns.lastIndex && t.role != "user" && t.text == c.readerSay
            androidx.compose.foundation.layout.Box(Modifier.oneStopWith(if (saidNow) t.text else null)) { ListRow(listOf(VoiceRules.rowText(t.role, t.text))) }
        }
        // Full contrast: "not sent yet" is said in words, not by fading it.
        if (c.partial.isNotEmpty()) ListRow(listOf(VoiceRules.draftText(c.partial)))
        // A reply the screen reader reads, and a notice while the microphone is closed: each said once.
        // A reply is never a wait, whatever it says: it keeps its time on the line.
        Announce(c.readerSay, key = c.readerKey, wait = false)
        // One place for every problem: it takes focus and is read once.
        ErrorText(c.error, focusKey = c.errorKey)
        // 4.45.0: "I didn't hear anything": shown here until the microphone opens again; read once by the status line, and focus stays where it is.
        // 4.45.0 (W2-5): while the status line says these words this copy is not a second stop.
        c.quietNote?.let { Text(it, color = androidx.compose.material3.MaterialTheme.colorScheme.error, modifier = Modifier.oneStopWith(it)) }
        if (c.micDenied) SecondaryButton(VoiceRules.OPEN_SETTINGS) {
            openLink(context, Intent(android.provider.Settings.ACTION_APPLICATION_DETAILS_SETTINGS, android.net.Uri.fromParts("package", context.packageName, null)))
        }
        // Not a live region: read aloud while the microphone is open it would be heard as the request.
        Text(VoiceRules.statusText(c.phase, c.awaiting, c.handsFree), modifier = Modifier.semantics { contentDescription = VoiceRules.statusText(c.phase, c.awaiting, c.handsFree) })
        // Stop is always there while the assistant listens, works or speaks.
        if (c.phase != VoicePhase.Idle) SecondaryButton(VoiceRules.STOP_LABEL) { c.stopTapped() }
        if (c.awaiting) {
            PrimaryButton(VoiceRules.acceptLabel(c.pending?.retry == true), enabled = !busy) { c.answer(true) }
            SecondaryButton(VoiceRules.DECLINE_LABEL, enabled = !busy) { c.answer(false) }
        }
        c.link?.let { (route, label) -> SecondaryButton(label) { c.quiet(); nav.navigate(route) } }
        c.screen?.let { (route, name) -> SecondaryButton("Open " + name.replaceFirstChar { it.uppercase() }) { c.quiet(); nav.navigate(route) } }
        PrimaryButton(VoiceRules.micLabel(c.phase, c.awaiting), enabled = !busy) { c.micTapped() }
        Field("Type a request", input, { input = it }, singleLine = false)
        // 4.45.0 (4.1.3): the wait is said, once, when it starts (it can be a long one); also after an answer.
        PrimaryButton("Send", busy = busy, busyText = VOICE_WORKING, announceBusy = true, missing = if (input.isBlank()) "Still needed: a request. Say or type one first." else null) {
            val text = input
            input = ""
            c.typed(text)
        }
        Text(VoiceRules.ABOUT)
        Tick(VoiceRules.HANDS_FREE_LABEL, c.handsFree) { c.handsFree = it }
        Heading(VoiceRules.OPTIONS_HEADING)
        VoiceOptions(c.pauseMs, c.viaReader, c.autoListen, c.speakAloud, c::choosePause, c::chooseViaReader, c::chooseAutoListen, c::chooseSpeakAloud)
    }
    // The app says why before the phone asks, and the phone asks only because the microphone button was pressed.
    if (c.askPermission) Confirm(VoiceRules.PERMISSION_TITLE, VoiceRules.PERMISSION_TEXT, "Continue", {
        permission.launch(Manifest.permission.RECORD_AUDIO)
    }, { c.askPermission = false })
}
