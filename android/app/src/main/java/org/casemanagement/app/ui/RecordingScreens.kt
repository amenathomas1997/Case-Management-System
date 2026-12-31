package org.casemanagement.app.ui

import android.Manifest
import android.content.Context
import android.os.Build
import androidx.activity.compose.BackHandler
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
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
import kotlinx.coroutines.async
import kotlinx.coroutines.launch
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.withContext
import kotlinx.coroutines.withTimeoutOrNull
import org.casemanagement.app.Api
import org.casemanagement.app.ApiException
import org.casemanagement.app.CondensedParts
import org.casemanagement.app.OnDeviceSpeech
import org.casemanagement.app.RecordingMeta
import org.casemanagement.app.RecordingPlayer
import org.casemanagement.app.RecordingRules
import org.casemanagement.app.RecordingService
import org.casemanagement.app.SessionRecorder
import org.casemanagement.app.SpeechCheck
import org.casemanagement.app.StartGate
import org.casemanagement.app.Transcriptions
import org.json.JSONObject

/*
 * 4.45.0: session recording on the note form, and the recordings kept on this phone (My account),
 * as the iPhone app (4.40.0). The owner's decisions are kept in Recording.kt, RecordingService.kt
 * and OnDeviceTranscriber.kt; this file is what staff see and hear.
 */

/** The recording a new note is to be written from, handed from Recordings on this phone to the note form. */
object RecordingHandoff {
    private var id: String? = null
    fun give(recordingId: String) { id = recordingId }
    fun take(): String? = id.also { id = null }
}

/** The rough notes box is kept in the recording's own encrypted file, not the saved screen state, when it holds a long transcript. */
const val ROUGH_STATE_LIMIT = 40_000
/** Longer than this never goes in the saved screen state: Android ends an app whose state is too large. */
const val ROUGH_STATE_MOST = 150_000
const val ROUGH_KEPT_WITH_RECORDING = "\u0000kept-with-recording"

const val RECORDING_BUSY = "Another session is being recorded. Stop that recording first."
const val RECORDING_STILL_ON = "Stop the recording before saving the note."
const val RECORDING_NOTIFICATIONS_OFF = "Notifications are off for this app, so the recording has no notification. Stop recording stays here on this screen."
const val RECORDING_NOT_STARTED = "Recording: the recording could not be started. Try again."
const val RECORDINGS_TITLE = "Recordings on this phone"

fun recordedLine(meta: RecordingMeta): String =
    "Recorded ${whenText(meta.recordedAt)}, ${RecordingRules.durationWords(meta.durationSeconds)}. The recording stays on this phone."

fun playFailed(client: String, whenWords: String): String = "The recording of $client, $whenWords, could not be played to its end. It is still kept on this phone."

fun recordingsAbout(keepDays: Int): String =
    "Recordings stay on this phone, encrypted. They are never sent anywhere and are not in the phone's backups. Each is deleted ${RecordingRules.keepDays(keepDays)} days after it was made, and all of them when you sign out."

/**
 * A long transcript goes to the AI in condensed parts first (ai_condense_transcript), as the iPhone
 * app and the server's own limits; parts already condensed are kept with the recording, so a
 * failure half way does not start again, with whether the server shortened any of them. Only this text is ever sent: never the sound.
 */
suspend fun condensedForNote(api: Api, clientId: Int, recordingId: String, text: String, status: (String) -> Unit): CondensedParts {
    if (!RecordingRules.needsCondensing(text)) return CondensedParts(listOf(text), false)
    val parts = RecordingRules.splitTranscript(text)
    if (parts.size > RecordingRules.MAX_CONDENSE_PARTS) throw ApiException(RecordingRules.TOO_LONG)
    val key = RecordingRules.transcriptKey(text)
    var done = withContext(Dispatchers.IO) { api.recordings.load(recordingId) }?.takeIf { it.condensedKey == key }
        ?.let { CondensedParts(it.condensedParts, it.condensedShortened) } ?: CondensedParts(emptyList(), false)
    for (i in done.parts.size until parts.size) {
        status(RecordingRules.condensingStatus(i + 1, parts.size))
        val r = api.call("ai_condense_transcript", body = JSONObject().put("client_id", clientId).put("part", i + 1).put("parts", parts.size).put("text", parts[i]))
        done = done.plus(r)
        val kept = done
        // Not written (a full phone): only this part is asked for again next time.
        withContext(Dispatchers.IO) { api.recordings.update(recordingId) { it.copy(condensedKey = key, condensedParts = kept.parts, condensedShortened = kept.shortened) } }
    }
    return done
}

/**
 * "Session recording" on a new case note: Record session, the consent confirmed every time, the
 * recording's panel (time, Pause, Stop), then the recording turned into text on this phone and put
 * in the rough notes box for Generate structured note. [recordingId] is the note's recording;
 * [notice] what the form's notice says now.
 */
@Composable
fun RecordingSection(api: Api, clientId: Int, trackId: Int, sessionId: Int, recordingId: String?, onRecordingId: (String?) -> Unit,
                     rough: () -> String, onRough: (String) -> Unit, onError: (String?) -> Unit, notice: () -> String?, onNotice: (String?) -> Unit) {
    val context = LocalContext.current
    val view = LocalView.current
    val scope = rememberCoroutineScope()
    val reader = rememberScreenReaderOn()
    val edits = LocalFormEdits.current
    var explaining by rememberSaveable { mutableStateOf(false) }
    var asking by rememberSaveable { mutableStateOf(false) }
    var leaving by remember { mutableStateOf(false) }
    var deleting by remember { mutableStateOf(false) }
    // The phone's check, before the consent question: it goes on after the phone is turned.
    var checking by rememberSaveable { mutableStateOf(false) }
    // This form, for a start that waits for the consent record ([RecordingStarts]): the same form after the phone is turned.
    val form = rememberSaveable { java.util.UUID.randomUUID().toString() }
    val started = RecordingStarts.result
    val starting = RecordingStarts.form == form || started?.form == form
    // Read again when the recording or its text changes.
    var version by remember { mutableIntStateOf(0) }
    val active = SessionRecorder.meta
    val mine = active != null && active.id == recordingId
    // 4.45.0: read off the main thread (the file is opened with the phone's Keystore, which can take a moment);
    // until it is read nothing of the recording is offered, so no button shows and then changes.
    var readMeta by remember { mutableStateOf<RecordingMeta?>(null) }
    var metaRead by remember { mutableStateOf(recordingId == null) }
    val turning = Transcriptions.runningId == recordingId
    LaunchedEffect(recordingId, version, mine, turning) {
        readMeta = recordingId?.let { id -> withContext(Dispatchers.IO) { api.recordings.load(id) } }
        metaRead = true
    }
    val meta = readMeta?.takeIf { it.id == recordingId }
    /** Says [text] once, in the form's notice; words already there are no change to a screen reader, so they are said by the status line. */
    fun say(text: String) { if (notice() == text) announce(view, text) else onNotice(text) }
    fun put(o: org.casemanagement.app.TranscriptOutcome, box: String) {
        onRough(box)
        edits?.dirty = true
        val kept = Transcriptions.placed(api.recordings, o.id, o.text)
        scope.launch { kept.join(); version++ }
        say(o.message)
    }
    /** Puts a recording's text in the rough notes box and says so; asks first when its earlier text there was edited. */
    fun place(o: org.casemanagement.app.TranscriptOutcome) {
        val box = RecordingRules.placing(o.text, rough(), o.earlier)
        if (box == null) Transcriptions.asking = o else put(o, box)
    }
    // 4.45.0: while this panel is on screen it says its own recording's stop itself.
    androidx.compose.runtime.DisposableEffect(recordingId) {
        SessionRecorder.panelFor = recordingId
        onDispose { if (SessionRecorder.panelFor == recordingId) SessionRecorder.panelFor = null }
    }
    val name = rememberLoaded(clientId) {
        try { parseClientDetailName(api.callCached("client", mapOf("id" to clientId.toString()), "client.$clientId").first) } catch (e: ApiException) { null }
    }
    val clientName = meta?.clientName?.ifBlank { null } ?: name.data ?: ""

    Heading("Session recording")

    val permission = rememberLauncherForActivityResult(ActivityResultContracts.RequestMultiplePermissions()) { got ->
        if (!RecordingService.microphoneAllowed(context)) { onError(RecordingRules.MIC_OFF); return@rememberLauncherForActivityResult }
        if (got[Manifest.permission.POST_NOTIFICATIONS] == false) onNotice(RECORDING_NOTIFICATIONS_OFF)
        asking = true
    }

    // The recording stopped (here, from the notification, at the limit): said once, then turned into text.
    val stopped = SessionRecorder.lastStop
    LaunchedEffect(stopped) {
        val s = stopped ?: return@LaunchedEffect
        if (s.id != recordingId) return@LaunchedEffect
        SessionRecorder.lastStop = null
        version++
        if (!s.kept) { onRecordingId(null); onError(s.message); return@LaunchedEffect }
        if (s.reason == org.casemanagement.app.StopReason.STAFF) onNotice(s.message) else onError(s.message)
        Transcriptions.start(context, api.recordings, s.id)
    }
    // Turned into text (or not): said once; the text goes into the rough notes box, after anything typed there or in
    // place of its earlier text. The outcome brings the text with it and nothing here waits, so clearing the outcome
    // (this effect's own key) can never cut it off before the text is in the box.
    val outcome = Transcriptions.outcome
    LaunchedEffect(outcome) {
        val o = outcome ?: return@LaunchedEffect
        if (o.id != recordingId) return@LaunchedEffect
        // 4.45.0 (W2-4): the wait leaves the status line now that it is over.
        Spoken.over(RecordingRules.TURNING)
        if (o.ok) place(o) else onError(o.message)
        version++
        Transcriptions.outcome = null
    }
    Transcriptions.asking?.takeIf { it.id == recordingId }?.let { o ->
        // Confirm closes before it does what was chosen, so which it was is known a moment after it has closed.
        val replaced = remember(o) { booleanArrayOf(false) }
        Confirm(RecordingRules.REPLACE_TITLE, RecordingRules.REPLACE_TEXT, RecordingRules.REPLACE_YES, { replaced[0] = true; put(o, o.text.trim()) }, {
            Transcriptions.asking = null
            scope.launch { if (!replaced[0]) say(RecordingRules.NOT_REPLACED) }
        })
    }

    // The start that waited for the consent record: it follows this form (turned, left), and how it ended comes back here.
    val lifecycle = androidx.lifecycle.compose.LocalLifecycleOwner.current.lifecycle
    androidx.compose.runtime.DisposableEffect(form, lifecycle) {
        val observer = androidx.lifecycle.LifecycleEventObserver { _, e ->
            if (e == androidx.lifecycle.Lifecycle.Event.ON_RESUME) RecordingStarts.onScreen(form, true)
            if (e == androidx.lifecycle.Lifecycle.Event.ON_PAUSE) RecordingStarts.onScreen(form, false)
        }
        lifecycle.addObserver(observer)
        onDispose { lifecycle.removeObserver(observer); RecordingStarts.gone(form, turned = context.findActivity()?.isChangingConfigurations == true) }
    }
    LaunchedEffect(started) {
        val r = started ?: return@LaunchedEffect
        if (r.form != form) return@LaunchedEffect
        if (r.recordingId != null) { onRecordingId(r.recordingId); edits?.dirty = true } else onError(r.error)
        RecordingStarts.result = null
    }
    // Back during that wait: nothing will be recorded; then Back does what it does on this form.
    val back = androidx.activity.compose.LocalOnBackPressedDispatcherOwner.current?.onBackPressedDispatcher
    var goingBack by remember { mutableStateOf(false) }
    BackHandler(enabled = RecordingStarts.form == form) { RecordingStarts.leave(form); goingBack = true }
    LaunchedEffect(goingBack) { if (goingBack) { back?.onBackPressed(); goingBack = false } }

    LaunchedEffect(checking) {
        if (!checking) return@LaunchedEffect
        // On this phone or not at all: a phone that cannot turn speech into text itself cannot record.
        when (val can = OnDeviceSpeech.check(context)) {
            SpeechCheck.Cannot -> onError(RecordingRules.CANNOT)
            is SpeechCheck.NeedsModel -> onError(OnDeviceSpeech.needsModelMessage(can.language))
            is SpeechCheck.Ready -> {
                val needsNotifications = Build.VERSION.SDK_INT >= 33 &&
                    androidx.core.content.ContextCompat.checkSelfPermission(context, Manifest.permission.POST_NOTIFICATIONS) != android.content.pm.PackageManager.PERMISSION_GRANTED &&
                    !api.store.bool("recordingAskedNotifications")
                // The phone's own question comes only now, after the app has said why.
                if (!RecordingService.microphoneAllowed(context) || needsNotifications) explaining = true else asking = true
            }
        }
        checking = false
    }

    when {
        mine -> {
            val seconds = SessionRecorder.seconds
            val paused = SessionRecorder.paused
            // The time is read when focused, not as it changes.
            // 4.45.0 (W2-6): in its last ten minutes the same line says, until the recording ends, that it stops at
            // 6 hours and in about how many minutes (one stop, not a live region: it changes once a minute without a word).
            val limit = RecordingRules.limitNote(seconds)
            Text((if (paused) "Paused " else "Recording ") + RecordingRules.clock(seconds) + (limit?.let { ". $it" } ?: ""),
                modifier = Modifier.semantics { contentDescription = RecordingRules.elapsedLabel(seconds, paused) })
            // 4.45.0: the spoken notice was asked for and the phone could not say it: said once by the recording itself
            // (RecordingNews, or a notification when the app is away), and here in words for as long as it records.
            SpokenNoticeNotPlayed(recordingId)
            MicrophoneSilent(recordingId)
            // Why the phone paused it, for as long as it is paused: said once each time by RecordingNews, gone on Resume.
            val pausedWhy = SessionRecorder.pausedWhy
            if (paused && pausedWhy != null) Text(pausedWhy, modifier = Modifier.oneStopWith(pausedWhy))
            // 4.45.0: "Recording paused…" and "Recording again." are said once by the recording itself (RecordingNews), wherever it is paused from.
            SecondaryButton(if (paused) "Resume recording" else "Pause recording") {
                if (paused) RecordingService.resume(context) else RecordingService.pause(context)
            }
            PrimaryButton("Stop recording") { RecordingService.stop(context) }
            // Back while recording asks first; the recording so far is kept either way.
            BackHandler(enabled = !leaving) { leaving = true }
            if (leaving) Confirm(RecordingRules.STOP_TO_LEAVE, "", "Stop recording", { RecordingService.stop(context) }, { leaving = false }, no = "Keep recording")
        }
        meta != null && meta.finished -> {
            Text(recordedLine(meta))
            when {
                Transcriptions.runningId == meta.id -> {
                    val percent = Transcriptions.percent
                    Text(RecordingRules.TURNING, modifier = Modifier.semantics { contentDescription = RecordingRules.TURNING + " $percent percent done." })
                    SecondaryButton("Stop turning into text") {
                        Transcriptions.cancel()
                        Spoken.over(RecordingRules.TURNING)
                        scope.launch {
                            val now = withContext(Dispatchers.IO) { api.recordings.load(meta.id) }
                            version++
                            say(RecordingRules.stoppedTurning(now))
                        }
                    }
                }
                Transcriptions.runningId != null -> Text("Another recording is being turned into text. This one can be done when that has finished.")
                else -> {
                    val turn = { again: Boolean ->
                        onError(null); onNotice(null)
                        Transcriptions.start(context, api.recordings, meta.id, again)
                        announce(view, RecordingRules.TURNING)
                    }
                    if (meta.canGoOn && meta.transcriptPartial) SecondaryButton(RecordingRules.TURN_REST) { turn(false) }
                    if (meta.transcriptComplete || meta.transcriptPartial) SecondaryButton(RecordingRules.TURN_AGAIN) { turn(true) }
                    else SecondaryButton(RecordingRules.TURN_INTO_TEXT) { turn(false) }
                }
            }
            // Part of a recording's text is never offered as if it were all of it.
            if (Transcriptions.runningId != meta.id && RecordingRules.offersText(meta, rough())) {
                SecondaryButton(if (meta.transcriptPartial) RecordingRules.PUT_PART_TEXT else RecordingRules.PUT_TEXT) {
                    place(org.casemanagement.app.TranscriptOutcome(meta.id, true, if (meta.transcriptPartial) RecordingRules.NOW_PART_TEXT else RecordingRules.NOW_TEXT,
                        meta.transcript.orEmpty(), listOfNotNull(meta.boxTranscript)))
                }
            }
            SecondaryButton("Delete this recording") { deleting = true }
            if (deleting) Confirm(RecordingRules.deleteTitle(meta, whenText(meta.recordedAt)), RecordingRules.DELETE_TEXT, "Delete the recording", {
                if (Transcriptions.runningId == meta.id) Transcriptions.cancel()
                if (RecordingPlayer.playingId == meta.id) RecordingPlayer.stop()
                api.recordings.delete(meta.id)
                onRecordingId(null); version++
                val said = "Recording deleted from this phone. What is in the rough notes box stays."
                onNotice(said)
            }, { deleting = false })
        }
        !metaRead -> Text("Reading the recording…")
        else -> {
            SecondaryButton(if (checking) "Checking this phone…" else if (starting) "Starting the recording…" else RecordingRules.recordLabel(reader)) {
                if (checking || starting) return@SecondaryButton
                onError(null)
                if (SessionRecorder.meta != null) { onError(RECORDING_BUSY); return@SecondaryButton }
                // As the iPhone needs a passcode: no recording is kept on a phone without a screen lock.
                if (!api.store.phoneCanKeepClientData) { onError(RecordingRules.NO_SCREEN_LOCK); return@SecondaryButton }
                if (!RecordingRules.enoughToStart(api.recordings.availableBytes())) { onError("Recording: " + RecordingRules.NO_SPACE); return@SecondaryButton }
                checking = true
            }
        }
    }
    if (explaining) Confirm(RecordingRules.PERMISSION_TITLE, RecordingRules.PERMISSION_TEXT, "Continue", {
        api.store.put("recordingAskedNotifications", true)
        permission.launch(if (Build.VERSION.SDK_INT >= 33) arrayOf(Manifest.permission.RECORD_AUDIO, Manifest.permission.POST_NOTIFICATIONS) else arrayOf(Manifest.permission.RECORD_AUDIO))
    }, { explaining = false })
    // Consent, confirmed every time, before anything is recorded.
    // 4.49.0: the question ends with the microphone a recording started now would use, read as the question opens.
    if (asking) Confirm(RecordingRules.consentTitle(clientName), RecordingRules.consentText(api.recordingKeepDays, remember { RecordingService.consentMicrophone(context) }), RecordingRules.CONSENT_YES, {
        if (!starting) RecordingStarts.begin(context, api, form, clientId, clientName, trackId, sessionId)
    }, { asking = false })
}

/** How a start ended, for its form: the recording being made, or why there is none. */
class RecordingStart(val form: String, val recordingId: String?, val error: String? = null)

/**
 * The one start under way, from "Everyone agreed, record" until the recording is made. It is held
 * here, not by the form's screen, so turning the phone while the consent record is waited for does
 * not lose it; and it is tied to its form ([StartGate]): once the person has left the form nothing
 * starts, because a recording with no Stop on the screen must never be made.
 */
object RecordingStarts {
    /** The form whose start is under way. */
    var form by mutableStateOf<String?>(null)
        private set
    var result by mutableStateOf<RecordingStart?>(null)
    private var gate = StartGate()

    fun onScreen(of: String, now: Boolean) { if (form == of) gate.onScreen(now) }
    fun gone(of: String, turned: Boolean) {
        if (result?.form == of && !turned) result = null
        if (form != of) return
        gate.gone(turned)
        if (!turned) leave(of)
    }

    /** The person left the form: nothing starts, and that is said once. */
    fun leave(of: String) {
        if (form != of) return
        gate.leave(); form = null
        announce(null, RecordingRules.NOT_STARTED_LEFT)
    }

    fun begin(from: Context, api: Api, of: String, clientId: Int, clientName: String, trackId: Int, sessionId: Int) {
        if (form != null) return
        val context = from.applicationContext
        val mine = StartGate()
        gate = mine; form = of; result = null
        val owner = api.userId; val server = api.base
        fun ended(recordingId: String?, error: String? = null) { if (gate === mine && form == of) { form = null; result = RecordingStart(of, recordingId, error) } }
        consentScope.launch {
            try {
                val zone = api.serverZone
                val local = RecordingRules.siteTimestamp(System.currentTimeMillis(), zone)
                val body = JSONObject().put("client_id", clientId).put("idem_key", java.util.UUID.randomUUID().toString())
                if (trackId > 0) body.put("track_id", trackId)
                if (sessionId > 0) body.put("session_id", sessionId)
                // The confirmation goes into the audit log (recording_consent), as on the iPhone. It is waited
                // for at most 5 seconds; with no answer the recording starts and the note carries the confirmation.
                val sent = consentScope.async { try { Result.success(api.call("recording_consent", body = body)) } catch (e: ApiException) { Result.failure(e) } }
                val answer = withTimeoutOrNull(RecordingRules.CONSENT_WAIT_MS) { sent.await() }
                val refusal = answer?.exceptionOrNull() as? ApiException
                if (refusal != null && (RecordingRules.consentRefuses(refusal.status) || refusal.status == 401)) { ended(null, refusal.message); return@launch }
                // The form must be on the screen now. A phone being turned is waited for a moment; a form that was left starts nothing.
                fun gateNow() = mine.answer(org.casemanagement.app.AppFront.staffHere)
                withTimeoutOrNull(RecordingRules.FORM_WAIT_MS) { while (gateNow() == StartGate.Answer.WAIT) kotlinx.coroutines.delay(50) }
                when (gateNow()) {
                    StartGate.Answer.NEVER -> return@launch
                    StartGate.Answer.WAIT -> { ended(null, RecordingRules.NOT_STARTED_AWAY); return@launch }
                    StartGate.Answer.GO -> { }
                }
                if (api.userId != owner || api.base != server) { ended(null); return@launch }
                val startedAt = System.currentTimeMillis()
                val recordedAt = RecordingRules.siteTimestamp(startedAt, zone)
                val made = RecordingMeta(RecordingMeta.newId(), owner, server, clientId, clientName, trackId.takeIf { it > 0 }, sessionId.takeIf { it > 0 },
                    recordedAt, startedAt, consentConfirmedAt = RecordingRules.consentTime(answer?.getOrNull()?.optString("confirmed_at"), local, recordedAt),
                    soundKey = RecordingMeta.newSoundKey())
                val spoken = api.recording?.spokenNotice == true
                val noticesBefore = SessionRecorder.noticeEnded
                if (!RecordingService.start(context, api.recordings, made, spoken)) { ended(null, RECORDING_NOT_STARTED); return@launch }
                ended(made.id)
                // 4.45.0: with the spoken notice on, the phone's own voice says "This session is being recorded…" for the
                // client; a screen reader is told "Recording started." only when that voice has ended (or after 8 seconds),
                // so the two do not talk over each other.
                announceScope.launch {
                    if (RecordingRules.waitsForNotice(spoken, screenReaderOn(context))) withTimeoutOrNull(RecordingRules.NOTICE_WAIT_MS) {
                        androidx.compose.runtime.snapshotFlow { SessionRecorder.noticeEnded }.first { it != noticesBefore }
                    }
                    // 4.45.0: when the phone could not say the notice, what is said instead is that, with what to do
                    // (RecordingRules.NOTICE_NOT_SPOKEN, said once by the recording itself): it ends "The recording has started."
                    if (SessionRecorder.meta?.id == made.id && SessionRecorder.noticeNotSpoken != made.id) announce(null, RecordingRules.STARTED)
                }
            } finally { if (gate === mine && form == of) form = null }
        }
    }
}

/** The note form for a recording: its client, and its track and session when it has them. */
fun recordingNoteRoute(m: RecordingMeta): String =
    (if ((m.trackId ?: 0) > 0) "trackNote/${m.clientId}/${m.trackId}" else "note/${m.clientId}") + if ((m.sessionId ?: 0) > 0) "?session=${m.sessionId}" else ""

/**
 * A recording being made is said on every screen but the note form (which has its own panel), with
 * Stop: it is never out of sight, even with the notification turned off.
 */
@Composable
fun RecordingBar() {
    val recording = SessionRecorder.meta ?: return
    val context = LocalContext.current
    // 4.45.0 (W2-6): in its last ten minutes the bar says so too, until the recording ends (the same stop, not a live region).
    Text(RecordingRules.barText(SessionRecorder.paused, SessionRecorder.seconds))
    SpokenNoticeNotPlayed(recording.id)
    MicrophoneSilent(recording.id)
    // 4.45.0: a paused recording can be taken up again from here too (a call paused it while another screen was open).
    if (SessionRecorder.paused) SecondaryButton("Resume recording") { RecordingService.resume(context) }
    SecondaryButton("Stop recording") { RecordingService.stop(context) }
}

/**
 * 4.45.0: the spoken notice ("This session is being recorded for case notes.") was asked for and the
 * phone could not say it: in words, for as long as [recordingId] is being recorded, that it was not
 * played and that the staff member says it to the client themselves. It is said once by the
 * recording itself (the status line); while the status line holds these words this copy is not a
 * second stop for a screen reader.
 */
@Composable
fun SpokenNoticeNotPlayed(recordingId: String?) {
    if (recordingId == null || SessionRecorder.noticeNotSpoken != recordingId) return
    Text(RecordingRules.NOTICE_NOT_SPOKEN, color = androidx.compose.material3.MaterialTheme.colorScheme.error,
        modifier = Modifier.oneStopWith(RecordingRules.NOTICE_NOT_SPOKEN))
}

/** The microphone gives nothing (muted, or the wrong one): in words for as long as that is so; said once by the recording itself, as above. */
@Composable
fun MicrophoneSilent(recordingId: String?) {
    if (recordingId == null || SessionRecorder.micSilent != recordingId) return
    Text(RecordingRules.MIC_SILENT, color = androidx.compose.material3.MaterialTheme.colorScheme.error, modifier = Modifier.oneStopWith(RecordingRules.MIC_SILENT))
}

/**
 * 4.45.0 (4.1.3): what happens to a recording is said once, on whatever screen is open: it paused
 * (and why: a call or another app took the microphone), it is going again, it stops in ten minutes,
 * it stopped (and why: Stop was pressed, the 6-hour limit, no space left, the microphone failed).
 * Said by the status line, so focus does not move. Not said here when a notification already said
 * it (the app was away or locked), nor when the note form's own panel says it. What stopped stays
 * with the recording, so the note form still shows it when it is opened again.
 */
@Composable
fun RecordingNews() {
    val event = SessionRecorder.event ?: return
    val locked = LocalAppLocked.current
    val front = org.casemanagement.app.AppFront.started
    LaunchedEffect(event.key, locked, front) {
        if (locked || !front) return@LaunchedEffect
        // A moment, so the note form's panel (when that is the screen) has said which recording it shows.
        kotlinx.coroutines.delay(150)
        if (org.casemanagement.app.RecordingNewsRules.saysHere(event, SessionRecorder.saidKey, SessionRecorder.panelFor)) announce(null, event.text)
        if (event.key > SessionRecorder.saidKey) SessionRecorder.saidKey = event.key
    }
}

private val consentScope = CoroutineScope(SupervisorJob() + Dispatchers.Main)
/** Outlives the consent question (which closes as the recording starts), so "Recording started." is still said. */
private val announceScope = CoroutineScope(SupervisorJob() + Dispatchers.Main)

/** The client's name from a `client` reply. */
fun parseClientDetailName(r: JSONObject): String? = r.optJSONObject("client")?.optString("name")?.takeIf { it.isNotBlank() }

/**
 * My account, Recordings on this phone: each recording with who, when, how long and how long it
 * is kept; play it, write its note, or delete it. Recordings past their days go when this opens.
 */
@Composable
fun RecordingsScreen(api: Api, nav: NavHostController) {
    var version by remember { mutableIntStateOf(0) }
    var deleting by remember { mutableStateOf<RecordingMeta?>(null) }
    // 4.49.0: the recording a second note is asked about (one was saved from it already).
    var another by remember { mutableStateOf<RecordingMeta?>(null) }
    fun writeNote(m: RecordingMeta) {
        RecordingPlayer.stop()
        RecordingHandoff.give(m.id)
        nav.navigate(recordingNoteRoute(m))
    }
    var notice by remember { mutableStateOf<String?>(null) }
    // The recording that could not be played: said once, without moving the person (it can come long after Play was chosen), by its Play button.
    var notPlayed by remember { mutableStateOf<String?>(null) }
    val recordingNow = SessionRecorder.meta?.id
    val turning = Transcriptions.runningId
    // 4.45.0: read off the main thread (each recording's details are opened with the phone's Keystore).
    var items by remember { mutableStateOf<List<RecordingMeta>?>(null) }
    LaunchedEffect(version, recordingNow, turning, api.userId) {
        val keepDays = api.recordingKeepDays; val owner = api.userId; val server = api.base
        items = withContext(Dispatchers.IO) {
            api.recordings.purgeExpired(System.currentTimeMillis(), keepDays, recordingNow)
            api.recordings.all(owner, server).filter { it.finished }
        }
    }
    // 4.45.0: a recording being played stops when the app locks or leaves the screen (Stop would be behind the lock),
    // as well as when this screen is left.
    val locked = LocalAppLocked.current
    LaunchedEffect(locked) { if (locked) RecordingPlayer.stop() }
    val lifecycle = androidx.lifecycle.compose.LocalLifecycleOwner.current.lifecycle
    androidx.compose.runtime.DisposableEffect(lifecycle) {
        val observer = androidx.lifecycle.LifecycleEventObserver { _, e -> if (e == androidx.lifecycle.Lifecycle.Event.ON_STOP) RecordingPlayer.stop() }
        lifecycle.addObserver(observer)
        onDispose { lifecycle.removeObserver(observer) }
    }
    Page {
        Text(recordingsAbout(api.recordingKeepDays))
        NoticeText(notice)
        if (recordingNow != null) Text("A session is being recorded now. It is listed here once it is stopped.")
        val items = items ?: run { Loading("recordings"); return@Page }
        if (items.isEmpty()) Text("There are no recordings on this phone.")
        val now = System.currentTimeMillis()
        val failed = RecordingPlayer.failedId
        LaunchedEffect(failed) { if (failed != null) { notPlayed = failed; RecordingPlayer.failedId = null } }
        items.forEach { m ->
            val whenWords = whenText(m.recordedAt)
            val which = "${m.clientName.ifBlank { "client ${m.clientId}" }}, $whenWords"
            Heading(which)
            Text(RecordingRules.summary(m, now, api.recordingKeepDays, whenWords))
            val playing = RecordingPlayer.playingId == m.id
            SecondaryButton(if (playing) "Stop playing: $which" else "Play: $which") {
                notPlayed = null
                if (playing) RecordingPlayer.stop() else RecordingPlayer.play(api.recordings, m)
            }
            if (notPlayed == m.id) ErrorText(playFailed(m.clientName.ifBlank { "client ${m.clientId}" }, whenWords), takeFocus = false)
            // 4.49.0: offered after a note was saved from it too, asked about first ("Write another"), as the iPhone app.
            if (api.recordingAllowed) SecondaryButton("Write the note: $which") {
                if (m.noteSaved) another = m else writeNote(m)
            }
            if (turning == m.id) Text(RecordingRules.TURNING)
            SecondaryButton("Delete: $which") { deleting = m }
        }
    }
    another?.let { m -> Confirm(RecordingRules.WRITE_ANOTHER_TITLE, "", RecordingRules.WRITE_ANOTHER_YES, { writeNote(m) }, { another = null }) }
    deleting?.let { m ->
        Confirm(RecordingRules.deleteTitle(m, whenText(m.recordedAt)), RecordingRules.DELETE_TEXT, "Delete the recording", {
            if (Transcriptions.runningId == m.id) Transcriptions.cancel()
            if (RecordingPlayer.playingId == m.id) RecordingPlayer.stop()
            api.recordings.delete(m.id)
            version++
            notice = "Recording deleted from this phone."
        }, { deleting = null })
    }
    androidx.compose.runtime.DisposableEffect(Unit) { onDispose { RecordingPlayer.stop() } }
}
