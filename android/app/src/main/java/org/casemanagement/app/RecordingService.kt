package org.casemanagement.app

import android.Manifest
import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.app.Service
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.media.AudioAttributes
import android.media.AudioFormat
import android.media.AudioManager
import android.media.AudioRecord
import android.media.AudioRecordingConfiguration
import android.media.AudioTrack
import android.media.MediaRecorder
import android.os.Build
import android.os.IBinder
import android.speech.tts.TextToSpeech
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.core.app.NotificationCompat
import androidx.core.app.ServiceCompat
import androidx.core.content.ContextCompat
import java.io.FileOutputStream
import java.util.Locale

/** A recording that stopped: which, why, how long it is, and the words said once about it. */
data class RecordingStopped(val id: String, val reason: StopReason, val seconds: Int, val message: String, val kept: Boolean)

/**
 * 4.45.0: something that happened to the recording that the person is told once, wherever they are
 * in the app: it paused (and why), it is going again, it is near its limit, it stopped (and why).
 * [alerted]: the app was not in front (or was locked), so it was said by a notification instead and
 * is not said again in the app.
 */
data class RecorderEvent(val key: Int, val id: String, val kind: String, val text: String,
                         /** Nothing more to say in the app: a notification said it while the app was away, or the person did it themselves from the notification. */
                         val done: Boolean,
                         /** The recording's own panel on the note form says this one itself while it is on screen (a stop). A pause is said by [RecordingNews] alone, so each interruption is said once, the second one too. */
                         val byPanel: Boolean)

/** Whether the app's screens are in front of the person now (set by MainActivity): a recording's news is said there, otherwise by a notification. */
object AppFront {
    var started by mutableStateOf(false)
    /** Counts each time the app is left (set by MainActivity): whether it was away for some of a piece of work. */
    @Volatile var left = 0
    /** 4.45.0: the app lock is up (set by AppLock, whenever it changes). */
    var locked by mutableStateOf(false)
    /**
     * 4.45.0 (W2-3): the phone is handed over to a client, guardian or other signer for signing in person
     * (set by Api whenever its in-person signing changes): the person holding it is not the staff member.
     */
    var handedOver by mutableStateOf(false)
    /**
     * The person is at the app's screens: in front, and not behind the app lock. What the app says by
     * itself (a save that ended after its form was left, the status line) waits for this, so nothing
     * is said or shown under the lock and nothing is lost while the app is away.
     */
    val here: Boolean get() = PresenceRules.here(started, locked)
    /**
     * The STAFF MEMBER is at the app's screens: [here], and the phone is not handed over for signing in
     * person. What the app says to staff (it may name a client) waits for this, exactly as under the lock.
     */
    val staffHere: Boolean get() = PresenceRules.staffHere(started, locked, handedOver)
}

/** The rules of [AppFront.here] and [AppFront.staffHere], apart from Android so the unit tests run them. */
object PresenceRules {
    fun here(started: Boolean, locked: Boolean): Boolean = started && !locked
    fun staffHere(started: Boolean, locked: Boolean, handedOver: Boolean): Boolean = here(started, locked) && !handedOver
}

/**
 * 4.45.0: one recording's spoken notice ("This session is being recorded for case notes."), apart
 * from Android so the unit tests run it. Exactly one of two things happens, once: the phone's voice
 * said the whole notice ([played]: the note then records spoken_notice true), or it did not
 * ([notPlayed]: the voice could not start, failed, was cut off, or did not begin in time), and the
 * staff member is told, once, to say it themselves. A notice is never left unsaid in silence.
 */
class SpokenNoticeState {
    enum class Step { NONE, SPOKEN, NOT_SPOKEN }
    private var over = false
    @Synchronized fun played(): Step = if (over) Step.NONE else { over = true; Step.SPOKEN }
    @Synchronized fun notPlayed(): Step = if (over) Step.NONE else { over = true; Step.NOT_SPOKEN }
}

/** When a recording's news is said in the app, apart from Android so the unit tests run it. */
object RecordingNewsRules {
    /**
     * Whether [event] is said now on the open screen: once ([saidKey]: the last one said), not when
     * a notification already said it or the person did it from the notification, and not when the
     * note form's own panel for that recording ([panelFor]) is on screen and says it itself.
     */
    fun saysHere(event: RecorderEvent, saidKey: Int, panelFor: String?): Boolean =
        event.key > saidKey && !event.done && !(event.byPanel && panelFor == event.id)

    /** What becomes of an event raised while the app is away: [alertIfAway] and the notification went out, or it was the person's own doing. */
    fun doneWhenRaised(away: Boolean, alertIfAway: Boolean, posted: Boolean): Boolean = away && (!alertIfAway || posted)
}

/**
 * 4.45.0: the recording being made, for every screen (it outlives a turned phone, the app lock and
 * the screen that started it: the service below holds the microphone, not a screen).
 */
object SessionRecorder {
    var meta by mutableStateOf<RecordingMeta?>(null)
        internal set
    var paused by mutableStateOf(false)
        internal set
    var seconds by mutableIntStateOf(0)
        internal set
    /** Why it paused by itself (a call took the microphone); null when staff paused it. */
    var pausedWhy by mutableStateOf<String?>(null)
        internal set
    var lastStop by mutableStateOf<RecordingStopped?>(null)
    /** The latest thing to tell the person about the recording (see [RecorderEvent]); said once by the screen that is open. */
    var event by mutableStateOf<RecorderEvent?>(null)
        internal set
    private var events = 0
    /** The recording whose own panel (on the note form) is on screen now: that panel says its news itself. */
    @Volatile var panelFor: String? = null
    /** The spoken notice ("This session is being recorded…") has ended, or could not be said: counts up once for each recording that asked for it. */
    var noticeEnded by mutableIntStateOf(0)
        internal set

    /**
     * 4.45.0: the recording being made whose spoken notice was asked for and could not be played: the
     * recording's panel and the bar on every other screen say so, in words, for as long as it records.
     */
    var noticeNotSpoken by mutableStateOf<String?>(null)
        internal set

    /** The recording being made whose microphone has given no sound for a minute ([MicrophoneWatch]); null again as soon as there is some. */
    var micSilent by mutableStateOf<String?>(null)
        internal set

    /** The last event said in the app (each is said once, whichever screen is open and however often it is redrawn). */
    @Volatile var saidKey = 0

    @Synchronized internal fun tell(id: String, kind: String, text: String, done: Boolean, byPanel: Boolean) { event = RecorderEvent(++events, id, kind, text, done, byPanel) }

    const val RESUMED = RecordingRules.RESUMED

    /**
     * Said once, ten minutes before the limit (2.2.1): when it will stop, and how to record more. 4.45.0 (W2-6):
     * from then until the recording ends the recording's panel and the bar say it too (RecordingRules.limitNote).
     */
    const val LIMIT_WARNING = RecordingRules.LIMIT_SOON + " " + RecordingRules.RECORD_MORE

    fun stopMessage(reason: StopReason, seconds: Int): String = when (reason) {
        StopReason.STAFF -> RecordingRules.stoppedMessage(seconds) + ". The recording stays on this phone."
        StopReason.LIMIT -> "Recording stopped at 6 hours, the longest one recording can be. It is kept on this phone. " + RecordingRules.RECORD_MORE
        StopReason.NO_SPACE -> "Recording stopped because this phone is almost out of free space. The recording so far is kept on this phone."
        StopReason.FAILED -> "Recording stopped because the microphone stopped working. The recording so far is kept on this phone."
        StopReason.COULD_NOT_START -> "Recording: the microphone could not be started. Close any other app that is using it, then try again."
        StopReason.CANCELLED -> "Recording stopped and removed."
    }
}

/**
 * Holds the microphone while a session is recorded: a foreground service of the microphone type,
 * with a notification that says a recording is being made and has Stop on it, so a recording is
 * never made out of sight and can always be stopped, from the app or from the notification.
 * The sound goes only into the encrypted file under noBackupFilesDir (Recording.kt).
 */
class RecordingService : Service() {
    @Volatile private var stopping = false
    @Volatile private var reason = StopReason.STAFF
    @Volatile private var cancelled = false
    private val wantPaused = java.util.concurrent.atomic.AtomicBoolean(false)
    private var worker: Thread? = null
    private var speech: TextToSpeech? = null

    override fun onBind(intent: Intent?): IBinder? = null

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        when (intent?.action) {
            ACTION_STOP -> { finish(StopReason.STAFF); return START_NOT_STICKY }
            ACTION_ABANDON -> { cancelled = true; finish(StopReason.CANCELLED); return START_NOT_STICKY }
            ACTION_PAUSE -> { pause(null); return START_NOT_STICKY }
            ACTION_RESUME -> { resume(); return START_NOT_STICKY }
        }
        val meta = SessionRecorder.meta
        val microphone = ContextCompat.checkSelfPermission(this, Manifest.permission.RECORD_AUDIO) == PackageManager.PERMISSION_GRANTED
        // Consent is confirmed every time: no confirmation on it, no recording (and never a second one at once).
        if (intent?.action != ACTION_START || meta == null || !RecordingRules.mayStart(meta) || worker != null || !microphone) {
            if (worker == null) {
                // 4.45.0: it was started as a foreground service, so it goes to the foreground before it stops (Android
                // ends an app whose service stops without doing so), and the screen is told it could not start. With
                // the microphone permission just taken away, Android 14 and later refuse a microphone foreground
                // service: it goes there as a short service instead, records nothing, and says why in plain words.
                if (intent?.action == ACTION_START) foregroundToStop(microphone)
                if (intent?.action == ACTION_START && meta != null) ended(meta, StopReason.COULD_NOT_START, 0, 0, if (microphone) null else RecordingRules.MIC_OFF)
                else { SessionRecorder.meta = null; ServiceCompat.stopForeground(this, ServiceCompat.STOP_FOREGROUND_REMOVE); stopSelf() }
            }
            return START_NOT_STICKY
        }
        if (!foregroundAs(ServiceTypes.toRecord(Build.VERSION.SDK_INT), notification(false))) {
            // The phone refused (the app was not in front, or the permission went in this moment): nothing is recorded
            // out of sight, and the service still goes to the foreground before it stops.
            foregroundToStop(microphone = false)
            ended(meta, StopReason.COULD_NOT_START, 0, 0, if (microphoneAllowed(this)) null else RecordingRules.MIC_OFF)
            return START_NOT_STICKY
        }
        stopping = false; cancelled = false; wantPaused.set(false); reason = StopReason.STAFF; nearLimit = false
        SessionRecorder.paused = false; SessionRecorder.pausedWhy = null; SessionRecorder.seconds = 0
        val notice = intent.getBooleanExtra(EXTRA_SPOKEN_NOTICE, false)
        worker = Thread({ record(meta) }, "session-recording").also { it.start() }
        if (notice) sayNotice(meta.id)
        return START_NOT_STICKY
    }

    /** Goes to the foreground as [type] with [shown]; false when the phone refused (a SecurityException, or a start it does not allow now). */
    private fun foregroundAs(type: Int, shown: Notification): Boolean = try {
        ServiceCompat.startForeground(this, NOTIFICATION_ID, shown, type)
        true
    } catch (e: Exception) { false }

    /**
     * For a start that will record nothing: the service goes to the foreground anyway, with a type the
     * phone allows now ([ServiceTypes.toStop]), so stopping it does not end the app. Its notification
     * says only that the recording did not start, and goes with the service at once.
     */
    private fun foregroundToStop(microphone: Boolean) {
        for (type in ServiceTypes.toStop(Build.VERSION.SDK_INT, microphone)) if (foregroundAs(type, notStartedNotification())) return
    }

    private val store: RecordingStore get() = (application as CmsApp).api.recordings

    /**
     * The app's screens are in front and not behind the app lock: news of the recording is said there.
     * 4.45.0 (W2-3): not while the phone is handed over for signing in person: then, as under the lock, it
     * goes out as a notification (one of the fixed sentences, which name nobody), not on the signer's screen.
     */
    private fun inFront(): Boolean = PresenceRules.staffHere(AppFront.started, (application as CmsApp).lock.locked, AppFront.handedOver)

    /**
     * Tells the person once ([RecorderEvent]): on the screen that is open, or, when the app is not in
     * front (or is locked), by a notification that makes the phone's own alert sound. No client's
     * name is in it. [alertIfAway] = false for something the person did themselves from the notification.
     */
    private fun tell(id: String, kind: String, text: String, alertIfAway: Boolean = true, byPanel: Boolean = false, seconds: Int = 0) {
        val away = !inFront()
        // 4.45.0: the notification can show on a locked phone, so it says only one of the app's own fixed sentences
        // (none has a place for a name): anything else would go out as a sentence that says nothing ([RecordingAlerts]).
        val posted = away && alertIfAway && alert(RecordingAlerts.text(text, seconds))
        SessionRecorder.tell(id, kind, text, done = RecordingNewsRules.doneWhenRaised(away, alertIfAway, posted), byPanel = byPanel)
    }

    /** True when the notification went out (notifications are allowed for the app). */
    private fun alert(text: String): Boolean {
        lastAlert = text
        try {
            if (!androidx.core.app.NotificationManagerCompat.from(this).areNotificationsEnabled()) return false
            val manager = getSystemService(NotificationManager::class.java) ?: return false
            if (manager.getNotificationChannel(ALERT_CHANNEL) == null) {
                manager.createNotificationChannel(NotificationChannel(ALERT_CHANNEL, "Session recording: paused or stopped", NotificationManager.IMPORTANCE_DEFAULT).apply {
                    description = "Tells you when a recording pauses or stops by itself while the app is not in front."
                })
            }
            val open = PendingIntent.getActivity(this, 0, Intent(this, MainActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_SINGLE_TOP),
                PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE)
            manager.notify(ALERT_ID, NotificationCompat.Builder(this, ALERT_CHANNEL)
                .setSmallIcon(R.drawable.ic_stat_recording)
                .setContentTitle(RecordingAlerts.title(text))
                .setContentText(text).setStyle(NotificationCompat.BigTextStyle().bigText(text))
                .setAutoCancel(true).setContentIntent(open)
                .setVisibility(NotificationCompat.VISIBILITY_PUBLIC).build())
            return true
        } catch (e: Exception) { return false /* notifications are off: the app says it when it is next in front */ }
    }

    /** What the alert notification last said. */
    private var lastAlert = ""

    private val main = android.os.Handler(android.os.Looper.getMainLooper())

    /**
     * The spoken notice ("This session is being recorded for case notes."), said by the phone's own
     * voice as the recording starts. The note says it was spoken only when the voice said all of it.
     * 4.45.0: when it could not be played (no voice on this phone, the voice failed or did not begin
     * within [RecordingRules.NOTICE_START_MS]), the staff member is told once, in words (on the open
     * screen, or by a notification when the app is away) and on screen for as long as it records, to
     * say it to the client themselves. Nothing here names a client.
     */
    private fun sayNotice(id: String) {
        val state = SpokenNoticeState()
        val began = java.util.concurrent.atomic.AtomicBoolean(false)
        // The screen waits for the notice to end before TalkBack is told "Recording started.", so the two voices
        // do not talk over each other; it is told once, however the notice ended (or failed to start).
        fun played() = main.post {
            if (state.played() != SpokenNoticeState.Step.SPOKEN) return@post
            // Held here too: when it cannot be written now (the phone is full), it is written with the recording's end.
            store.update(id) { it.copy(spokenNotice = true) }
            SessionRecorder.meta?.let { if (it.id == id) SessionRecorder.meta = it.copy(spokenNotice = true) }
            SessionRecorder.noticeEnded++
        }
        fun notPlayed() = main.post {
            if (state.notPlayed() != SpokenNoticeState.Step.NOT_SPOKEN) return@post
            // Nothing is said late, after the person was told to say it themselves.
            try { speech?.stop() } catch (e: Exception) { }
            if (SessionRecorder.meta?.id == id && !stopping) {
                SessionRecorder.noticeNotSpoken = id
                tell(id, "notice", RecordingRules.NOTICE_NOT_SPOKEN)
            }
            SessionRecorder.noticeEnded++
        }
        try {
            speech = TextToSpeech(applicationContext) { status ->
                if (status != TextToSpeech.SUCCESS || stopping) { notPlayed(); return@TextToSpeech }
                val tts = speech ?: run { notPlayed(); return@TextToSpeech }
                try {
                    tts.language = Locale.US
                    tts.setOnUtteranceProgressListener(object : android.speech.tts.UtteranceProgressListener() {
                        override fun onStart(utteranceId: String?) { began.set(true) }
                        override fun onDone(utteranceId: String?) { played() }
                        @Deprecated("Deprecated in Java") override fun onError(utteranceId: String?) { notPlayed() }
                        override fun onError(utteranceId: String?, errorCode: Int) { notPlayed() }
                        override fun onStop(utteranceId: String?, interrupted: Boolean) { notPlayed() }
                    })
                    if (tts.speak(RecordingRules.SPOKEN_NOTICE, TextToSpeech.QUEUE_ADD, null, "notice") != TextToSpeech.SUCCESS) notPlayed()
                } catch (e: Exception) { notPlayed() }
            }
        } catch (e: Exception) { notPlayed() }
        // A voice that never answers, or has not begun to speak by now, counts as not played.
        main.postDelayed({ if (!began.get()) notPlayed() }, RecordingRules.NOTICE_START_MS)
    }

    /** On the main thread, as [resume], so the two are told in their order. [why]: the phone took the microphone; null when staff paused it. Each pause is told once: one already paused is left as it is. */
    private fun pause(why: String?) {
        if (worker == null || stopping) return
        if (wantPaused.getAndSet(true)) return
        SessionRecorder.paused = true; SessionRecorder.pausedWhy = why
        notifyNow(true)
        // 4.45.0 (4.1.3): said once wherever the person is. A pause the phone made (a call) also alerts when the app is away.
        SessionRecorder.meta?.let { tell(it.id, "paused", why ?: RecordingRules.PAUSED, alertIfAway = why != null) }
    }

    private fun resume() {
        if (worker == null || stopping) return
        if (!wantPaused.get()) return
        SessionRecorder.paused = false; SessionRecorder.pausedWhy = null
        // The last of these: an interruption noticed from here on is a new pause, and is told again.
        wantPaused.set(false)
        notifyNow(false)
        try { getSystemService(NotificationManager::class.java)?.cancel(ALERT_ID) } catch (e: Exception) { }
        SessionRecorder.meta?.let { tell(it.id, "resumed", SessionRecorder.RESUMED, alertIfAway = false) }
    }

    /** The microphone gives nothing ([MicrophoneWatch.Step.SILENT]), said once, or there is sound again. Run on the main thread. */
    private fun microphone(id: String, silent: Boolean) {
        if (SessionRecorder.meta?.id != id || stopping) return
        SessionRecorder.micSilent = if (silent) id else null
        if (silent) tell(id, "microphone", RecordingRules.MIC_SILENT)
        else if (lastAlert == RecordingRules.MIC_SILENT) try { getSystemService(NotificationManager::class.java)?.cancel(ALERT_ID) } catch (e: Exception) { }
    }

    /**
     * 4.49.0: the microphone changed while recording ([name]: the one used now): said once in the app, by name. When the
     * app is not in front the notification says only that it changed (it can show on a locked phone, and a headset's
     * name may be a person's), and the name is said when the app is next in front. Run on the main thread.
     */
    private fun microphoneChanged(id: String, name: String) {
        if (SessionRecorder.meta?.id != id || stopping) return
        if (!inFront()) alert(RecordingAlerts.text(RecordingRules.MIC_CHANGED))
        // 4.49.0: the sentence said next is the app's own: remembered (in memory) so it is kept out of the transcript.
        MicRules.noteSaid(name)
        SessionRecorder.tell(id, "microphone", MicRules.changedMessage(name), done = false, byPanel = false)
    }

    private fun finish(why: StopReason) {
        if (worker == null) { stopSelf(); return }
        if (!stopping) { reason = why; stopping = true }
    }

    private fun notifyNow(paused: Boolean) {
        try { getSystemService(NotificationManager::class.java)?.notify(NOTIFICATION_ID, notification(paused)) } catch (e: Exception) { }
    }

    /** Ten minutes before the 6-hour limit: said once, and the notification says it from then on. */
    @Volatile private var nearLimit = false

    private fun warnNearLimit(id: String) {
        if (nearLimit) return
        nearLimit = true
        notifyNow(wantPaused.get())
        tell(id, "warning", SessionRecorder.LIMIT_WARNING)
    }

    /** The phone gives this recorder silence (a call or another app has the microphone), also when that was so before it started. */
    private fun silencedNow(rec: AudioRecord): Boolean =
        Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q && try { rec.activeRecordingConfiguration?.isClientSilenced == true } catch (e: Exception) { false }

    private fun record(meta: RecordingMeta) {
        var bytes = 0L
        // Of those, what is in the file: what is left when a write fails.
        var written = 0L
        var noRoom = false
        var why = StopReason.COULD_NOT_START
        var recorder: AudioRecord? = null
        var silenced: AudioManager.AudioRecordingCallback? = null
        // 4.49.0: which microphone is used: the phone's own is asked for when a Bluetooth headset's could be chosen
        // ([MicRules.preferred], again whenever a device comes or goes), and a change of microphone is said once.
        val audio = getSystemService(AudioManager::class.java)
        val onMain = android.os.Handler(android.os.Looper.getMainLooper())
        var devices: android.media.AudioDeviceCallback? = null
        var routing: android.media.AudioRouting.OnRoutingChangedListener? = null
        try {
            val rate = RecordingRules.SAMPLE_RATE
            val least = AudioRecord.getMinBufferSize(rate, AudioFormat.CHANNEL_IN_MONO, AudioFormat.ENCODING_PCM_16BIT)
            @Suppress("MissingPermission") // Checked in onStartCommand, before the service went to the foreground.
            val rec = AudioRecord(MediaRecorder.AudioSource.VOICE_RECOGNITION, rate, AudioFormat.CHANNEL_IN_MONO,
                AudioFormat.ENCODING_PCM_16BIT, maxOf(least, RecordingRules.CHUNK_BYTES * 2))
            recorder = rec
            if (rec.state != AudioRecord.STATE_INITIALIZED) return
            // A call or another app taking the microphone pauses the recording, and says so; nothing is recorded as silence unnoticed.
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
                silenced = object : AudioManager.AudioRecordingCallback() {
                    override fun onRecordingConfigChanged(configs: MutableList<AudioRecordingConfiguration>?) {
                        if (configs?.any { it.clientAudioSessionId == rec.audioSessionId && it.isClientSilenced } == true) pause(RecordingRules.INTERRUPTED)
                    }
                }
                // Before it starts, so an interruption in its first moment is not missed.
                rec.registerAudioRecordingCallback(mainExecutor, silenced)
            }
            // What the consent question named; a different one in use is said once, by name.
            var named: String? = try { MicRules.expected(microphones(audio))?.let { MicRules.name(it) } } catch (e: Exception) { null }
            val prefer = Runnable {
                try {
                    val inputs = audio?.getDevices(AudioManager.GET_DEVICES_INPUTS) ?: emptyArray()
                    val want = MicRules.preferred(inputs.map { mic(it) })
                    rec.setPreferredDevice(want?.let { w -> inputs.firstOrNull { it.id == w.id } })
                } catch (e: Exception) { }
            }
            val nameNow = Runnable {
                val now = try { rec.routedDevice?.let { MicRules.name(mic(it)) } } catch (e: Exception) { null }
                if (!stopping && !wantPaused.get() && MicRules.changed(named, now)) { named = now; microphoneChanged(meta.id, now ?: return@Runnable) }
            }
            prefer.run()
            devices = object : android.media.AudioDeviceCallback() {
                override fun onAudioDevicesAdded(added: Array<out android.media.AudioDeviceInfo>?) { prefer.run() }
                override fun onAudioDevicesRemoved(removed: Array<out android.media.AudioDeviceInfo>?) { prefer.run() }
            }
            try { audio?.registerAudioDeviceCallback(devices, onMain) } catch (e: Exception) { devices = null }
            routing = android.media.AudioRouting.OnRoutingChangedListener { nameNow.run() }
            try { rec.addOnRoutingChangedListener(routing, onMain) } catch (e: Exception) { routing = null }
            rec.startRecording()
            if (rec.recordingState != AudioRecord.RECORDSTATE_RECORDING) return
            // Once it runs the phone says which microphone it gave: looked at a moment after the start too.
            onMain.postDelayed(nameNow, 1500)
            val interrupted = Runnable { pause(RecordingRules.INTERRUPTED) }
            if (silencedNow(rec)) mainExecutor().execute(interrupted)
            why = StopReason.STAFF
            val key = SoundFile.key(meta)
            val chunk = ByteArray(RecordingRules.CHUNK_BYTES)
            var filled = 0
            var index = 0L
            val watch = MicrophoneWatch()
            FileOutputStream(store.soundFile(meta.id), false).use { out ->
                while (!stopping) {
                    if (wantPaused.get()) {
                        if (rec.recordingState == AudioRecord.RECORDSTATE_RECORDING) rec.stop()
                        try { Thread.sleep(100) } catch (e: InterruptedException) { }
                        continue
                    }
                    if (rec.recordingState != AudioRecord.RECORDSTATE_RECORDING) {
                        rec.startRecording()
                        if (rec.recordingState != AudioRecord.RECORDSTATE_RECORDING) {
                            mainExecutor().execute(interrupted)
                            try { Thread.sleep(200) } catch (e: InterruptedException) { }
                            continue
                        }
                        if (silencedNow(rec)) mainExecutor().execute(interrupted)
                        // 4.49.0: the microphone may be another one after a pause.
                        onMain.postDelayed(nameNow, 1500)
                    }
                    val n = rec.read(chunk, filled, minOf(chunk.size - filled, 3200))
                    if (n < 0) { why = StopReason.FAILED; break }
                    when (watch.heard(RecordingRules.peak(chunk, filled, n), n / 2)) {
                        MicrophoneWatch.Step.SILENT -> mainExecutor().execute { microphone(meta.id, true) }
                        MicrophoneWatch.Step.SOUND -> mainExecutor().execute { microphone(meta.id, false) }
                        MicrophoneWatch.Step.NONE -> { }
                    }
                    filled += n; bytes += n
                    if (filled < chunk.size) continue
                    out.write(SoundFile.seal(key, index++, chunk))
                    filled = 0; written = bytes
                    if (silencedNow(rec)) mainExecutor().execute(interrupted)
                    val seconds = (bytes / RecordingRules.CHUNK_BYTES).toInt()
                    SessionRecorder.seconds = seconds
                    if (index % 5 == 0L) out.fd.sync()
                    // Its length so far is kept, so a recording the app closed on is still described rightly.
                    if (index % 15 == 0L) {
                        store.update(meta.id) { it.copy(durationSeconds = seconds) }
                        if (!RecordingRules.enoughToGoOn(store.availableBytes())) { why = StopReason.NO_SPACE; break }
                    }
                    if (RecordingRules.warnNow(seconds) && !nearLimit) mainExecutor().execute { warnNearLimit(meta.id) }
                    if (seconds >= RecordingRules.MAX_SECONDS) { why = StopReason.LIMIT; break }
                }
                if (filled > 0) out.write(SoundFile.seal(key, index, chunk, filled))
                written = bytes
                out.fd.sync()
            }
            if (stopping) why = reason
        } catch (e: Exception) {
            // A full phone is said as that, not as a fault of the microphone.
            noRoom = RecordingRules.isDiskFull(e) || (e is java.io.IOException && !RecordingRules.enoughToGoOn(store.availableBytes()))
            why = if (bytes == 0L) StopReason.COULD_NOT_START else if (noRoom) StopReason.NO_SPACE else StopReason.FAILED
            bytes = written
        } finally {
            try { if (silenced != null && Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) recorder?.unregisterAudioRecordingCallback(silenced) } catch (e: Exception) { }
            onMain.removeCallbacksAndMessages(null)
            try { devices?.let { audio?.unregisterAudioDeviceCallback(it) } } catch (e: Exception) { }
            try { routing?.let { recorder?.removeOnRoutingChangedListener(it) } } catch (e: Exception) { }
            try { recorder?.stop() } catch (e: Exception) { }
            try { recorder?.release() } catch (e: Exception) { }
            val seconds = RecordingRules.durationFromBytes(bytes)
            val said = if (noRoom && bytes < KEPT_BYTES) RecordingAlerts.NO_ROOM_TO_START else null
            mainExecutor().execute { ended(meta, if (cancelled) StopReason.CANCELLED else why, bytes, seconds, said) }
        }
    }

    private fun mainExecutor() = ContextCompat.getMainExecutor(this)

    /** The recording is closed: kept (with its length, marked finished) unless it was abandoned or never started. */
    private fun ended(meta: RecordingMeta, why: StopReason, bytes: Long, seconds: Int, said: String? = null) {
        worker = null
        val kept = why != StopReason.CANCELLED && bytes >= KEPT_BYTES
        val spoken = SessionRecorder.meta?.let { it.id == meta.id && it.spokenNotice } == true
        // False when its details could not be written (the phone is full): said with the stop.
        val noted = !kept || store.update(meta.id) { it.copy(finished = true, durationSeconds = seconds, spokenNotice = it.spokenNotice || spoken) } != null
        if (!kept) store.delete(meta.id)
        val shown = if (!kept && why != StopReason.CANCELLED) StopReason.COULD_NOT_START else why
        if (SessionRecorder.meta?.id == meta.id) SessionRecorder.meta = null
        if (SessionRecorder.noticeNotSpoken == meta.id) SessionRecorder.noticeNotSpoken = null
        if (SessionRecorder.micSilent == meta.id) SessionRecorder.micSilent = null
        SessionRecorder.paused = false; SessionRecorder.pausedWhy = null
        // [said]: a plainer reason than the general one (the microphone permission was taken away).
        val message = (said ?: SessionRecorder.stopMessage(shown, seconds)) + if (noted) "" else " " + RecordingRules.DETAILS_NOT_SAVED
        SessionRecorder.lastStop = RecordingStopped(meta.id, shown, seconds, message, kept)
        // 4.45.0 (4.1.3): a stop is said once wherever the person is, in words that say why. One the person asked for
        // (Stop, sign-out) makes no alert when the app is away; one that happened by itself does.
        if (shown != StopReason.CANCELLED) tell(meta.id, "stopped", message, alertIfAway = shown != StopReason.STAFF, byPanel = true, seconds = seconds)
        try { speech?.stop(); speech?.shutdown() } catch (e: Exception) { }
        speech = null
        ServiceCompat.stopForeground(this, ServiceCompat.STOP_FOREGROUND_REMOVE)
        stopSelf()
    }

    override fun onDestroy() {
        // The system is closing the service: the sound written so far is kept and found again when the app next starts.
        stopping = true
        main.removeCallbacksAndMessages(null)
        try { speech?.shutdown() } catch (e: Exception) { }
        super.onDestroy()
    }

    /** No client's name, nothing private: it only says a recording is being made, and how to stop it. */
    private fun notification(paused: Boolean): Notification {
        val manager = getSystemService(NotificationManager::class.java)
        if (manager?.getNotificationChannel(CHANNEL) == null) {
            manager?.createNotificationChannel(NotificationChannel(CHANNEL, "Session recording", NotificationManager.IMPORTANCE_LOW).apply {
                description = "Shown while a session is being recorded, with Stop."
            })
        }
        fun action(a: String): PendingIntent = PendingIntent.getService(this, a.hashCode(), Intent(this, RecordingService::class.java).setAction(a),
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE)
        val open = PendingIntent.getActivity(this, 0, Intent(this, MainActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_SINGLE_TOP),
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE)
        return NotificationCompat.Builder(this, CHANNEL)
            .setSmallIcon(R.drawable.ic_stat_recording)
            .setContentTitle(if (paused) NOTIFICATION_PAUSED else NOTIFICATION_TITLE)
            .setContentText(if (nearLimit) NOTIFICATION_NEAR_LIMIT else NOTIFICATION_TEXT)
            .setOngoing(true).setOnlyAlertOnce(true).setContentIntent(open)
            .setCategory(NotificationCompat.CATEGORY_SERVICE)
            .setVisibility(NotificationCompat.VISIBILITY_PUBLIC)
            .setForegroundServiceBehavior(NotificationCompat.FOREGROUND_SERVICE_IMMEDIATE)
            .addAction(0, if (paused) "Resume recording" else "Pause recording", action(if (paused) ACTION_RESUME else ACTION_PAUSE))
            .addAction(0, "Stop recording", action(ACTION_STOP))
            .build()
    }

    /** For a start that records nothing: it says only that, and is removed with the service at once. No client's name. */
    private fun notStartedNotification(): Notification {
        val manager = getSystemService(NotificationManager::class.java)
        if (manager?.getNotificationChannel(CHANNEL) == null) {
            manager?.createNotificationChannel(NotificationChannel(CHANNEL, "Session recording", NotificationManager.IMPORTANCE_LOW).apply {
                description = "Shown while a session is being recorded, with Stop."
            })
        }
        return NotificationCompat.Builder(this, CHANNEL)
            .setSmallIcon(R.drawable.ic_stat_recording)
            .setContentTitle(NOTIFICATION_NOT_STARTED)
            .setOnlyAlertOnce(true)
            .setCategory(NotificationCompat.CATEGORY_SERVICE)
            .setVisibility(NotificationCompat.VISIBILITY_PUBLIC)
            .build()
    }

    companion object {
        const val CHANNEL = "session_recording"
        const val NOTIFICATION_NOT_STARTED = "The recording did not start"
        const val NOTIFICATION_ID = 4450
        const val NOTIFICATION_TITLE = "Recording a session"
        const val NOTIFICATION_PAUSED = "Recording paused"
        const val NOTIFICATION_TEXT = "The recording stays on this phone. Choose Stop recording to end it."
        const val NOTIFICATION_NEAR_LIMIT = "It stops by itself at 6 hours, in a few minutes. Choose Stop recording to end it now."
        const val ALERT_CHANNEL = "session_recording_alerts"
        const val ALERT_ID = 4451
        const val ACTION_START = "org.casemanagement.app.recording.START"
        const val ACTION_STOP = "org.casemanagement.app.recording.STOP"
        const val ACTION_PAUSE = "org.casemanagement.app.recording.PAUSE"
        const val ACTION_RESUME = "org.casemanagement.app.recording.RESUME"
        const val ACTION_ABANDON = "org.casemanagement.app.recording.ABANDON"
        const val EXTRA_SPOKEN_NOTICE = "spoken_notice"
        /** Less sound than this (half a second) is not a recording. */
        private const val KEPT_BYTES = RecordingRules.CHUNK_BYTES / 2L

        fun microphoneAllowed(context: Context): Boolean =
            ContextCompat.checkSelfPermission(context, Manifest.permission.RECORD_AUDIO) == PackageManager.PERMISSION_GRANTED

        /** 4.49.0: one of the phone's sound devices as [MicRules] sees it. */
        internal fun mic(d: android.media.AudioDeviceInfo): MicRules.Mic = MicRules.Mic(d.id, when (d.type) {
            android.media.AudioDeviceInfo.TYPE_BUILTIN_MIC -> MicRules.Kind.OWN
            android.media.AudioDeviceInfo.TYPE_WIRED_HEADSET -> MicRules.Kind.WIRED
            android.media.AudioDeviceInfo.TYPE_USB_DEVICE, android.media.AudioDeviceInfo.TYPE_USB_HEADSET, android.media.AudioDeviceInfo.TYPE_USB_ACCESSORY -> MicRules.Kind.USB
            android.media.AudioDeviceInfo.TYPE_BLUETOOTH_SCO, android.media.AudioDeviceInfo.TYPE_BLUETOOTH_A2DP, BLE_HEADSET, BLE_SPEAKER, android.media.AudioDeviceInfo.TYPE_HEARING_AID -> MicRules.Kind.BLUETOOTH
            else -> MicRules.Kind.OTHER
        }, d.productName?.toString().orEmpty())
        /** AudioDeviceInfo.TYPE_BLE_HEADSET and TYPE_BLE_SPEAKER (Android 12), by number so older phones compare them too. */
        private const val BLE_HEADSET = 26
        private const val BLE_SPEAKER = 27

        /** The microphones the phone has now (the telephone line and the like are not microphones). */
        internal fun microphones(audio: AudioManager?): List<MicRules.Mic> =
            (audio?.getDevices(AudioManager.GET_DEVICES_INPUTS) ?: emptyArray()).filter { it.type != android.media.AudioDeviceInfo.TYPE_TELEPHONY && it.type != REMOTE_SUBMIX && it.type != android.media.AudioDeviceInfo.TYPE_FM_TUNER && it.type != android.media.AudioDeviceInfo.TYPE_TV_TUNER && it.type != ECHO_REFERENCE }.map { mic(it) }
        private const val REMOTE_SUBMIX = 25
        private const val ECHO_REFERENCE = 28

        /** 4.49.0: the end of the consent question: the microphone a recording started now would use ("" when the phone does not say). Nothing is switched on. */
        fun consentMicrophone(context: Context): String = try {
            val audio = context.getSystemService(AudioManager::class.java)
            val headset = audio?.getDevices(AudioManager.GET_DEVICES_OUTPUTS)?.map { mic(it) }?.firstOrNull { it.kind == MicRules.Kind.BLUETOOTH }?.let { MicRules.name(it) }
            MicRules.consentLine(microphones(audio), headset)
        } catch (e: Exception) { "" }

        /**
         * Starts recording [meta]. Refused (false) without the consent confirmation on it, without the
         * microphone permission, or while another recording is being made.
         */
        fun start(context: Context, store: RecordingStore, meta: RecordingMeta, spokenNotice: Boolean): Boolean {
            if (!RecordingRules.mayStart(meta) || SessionRecorder.meta != null || !microphoneAllowed(context)) return false
            if (!store.save(meta)) return false
            SessionRecorder.lastStop = null
            try { context.getSystemService(NotificationManager::class.java)?.cancel(ALERT_ID) } catch (e: Exception) { }
            SessionRecorder.seconds = 0; SessionRecorder.paused = false; SessionRecorder.pausedWhy = null
            SessionRecorder.noticeNotSpoken = null; SessionRecorder.micSilent = null
            SessionRecorder.meta = meta
            return try {
                ContextCompat.startForegroundService(context, Intent(context, RecordingService::class.java).setAction(ACTION_START).putExtra(EXTRA_SPOKEN_NOTICE, spokenNotice))
                true
            } catch (e: Exception) {
                SessionRecorder.meta = null; store.delete(meta.id); false
            }
        }

        private fun send(context: Context, action: String) {
            if (SessionRecorder.meta == null) return
            try { context.startService(Intent(context, RecordingService::class.java).setAction(action)) } catch (e: Exception) { }
        }

        fun stop(context: Context) = send(context, ACTION_STOP)
        fun pause(context: Context) = send(context, ACTION_PAUSE)
        fun resume(context: Context) = send(context, ACTION_RESUME)
        /** Signing out, a lost-phone wipe, another server: the recording being made is stopped and not kept. */
        fun abandon(context: Context) = send(context, ACTION_ABANDON)
    }
}

/**
 * 4.45.0: what the recording's alert notification may say. It can show on a locked phone, so it is
 * only ever one of the app's own fixed sentences about a recording (it paused, it stops soon, it
 * stopped and why, the spoken notice was not played): none of them has a place for a client's name.
 * A text that is not one of them is not shown: [GENERIC] goes out in its place. Apart from Android,
 * so the unit tests run it.
 */
object RecordingAlerts {
    const val GENERIC = "Session recording: open the app to see what happened."
    /** The phone was full before anything was recorded. */
    const val NO_ROOM_TO_START = "Recording: " + RecordingRules.NO_SPACE

    /** Whether [text] is one of the app's own sentences about a recording ([seconds]: its length, which a stop says in words). */
    fun isOwn(text: String, seconds: Int): Boolean =
        text in setOf(RecordingRules.PAUSED, RecordingRules.INTERRUPTED, SessionRecorder.LIMIT_WARNING, SessionRecorder.RESUMED, RecordingRules.NOTICE_NOT_SPOKEN, RecordingRules.MIC_OFF, RecordingRules.MIC_SILENT, RecordingRules.MIC_CHANGED, NO_ROOM_TO_START) ||
            StopReason.values().any { r -> SessionRecorder.stopMessage(r, seconds).let { it == text || it + " " + RecordingRules.DETAILS_NOT_SAVED == text } }

    /** What the notification says for [text]. */
    fun text(text: String, seconds: Int = 0): String = if (isOwn(text, seconds)) text else GENERIC

    /** The notification's title: the start of its sentence. */
    fun title(text: String): String = text.substringBefore('.').substringBefore(':').take(60)
}

/**
 * 4.45.0: the foreground-service types the recording service goes to the foreground with, apart from
 * Android so the unit tests run the rule. A recording is only ever made as a microphone service. A
 * start that will record nothing must still go to the foreground before the service stops (Android
 * ends the app otherwise): Android 14 and later refuse the microphone type without the microphone
 * permission, so there it goes as a short service, which needs no permission; it is stopped at once.
 */
object ServiceTypes {
    /** ServiceInfo.FOREGROUND_SERVICE_TYPE_MICROPHONE and FOREGROUND_SERVICE_TYPE_SHORT_SERVICE. */
    const val MICROPHONE = 0x80
    const val SHORT = 0x800

    /** The type a recording is made with on Android API level [sdk]: the microphone type, which exists from API 30. */
    fun toRecord(sdk: Int): Int = if (sdk >= 30) MICROPHONE else 0

    /** The types to try, in order, for a start that will stop without recording, on Android API level [sdk]. */
    fun toStop(sdk: Int, microphoneAllowed: Boolean): List<Int> = when {
        sdk >= 34 -> if (microphoneAllowed) listOf(MICROPHONE, SHORT) else listOf(SHORT)
        sdk >= 30 -> listOf(MICROPHONE)
        else -> listOf(0)
    }
}

/** Plays a recording kept on this phone, from its encrypted file, through the phone's speaker or headphones. Nothing is written anywhere. */
object RecordingPlayer {
    var playingId by mutableStateOf<String?>(null)
        private set
    /**
     * 4.45.0: each Play (and each Stop) is a new turn. A player goes on only while its own turn is the
     * current one, so Stop then Play of the same recording, quickly, can never leave the first player
     * running under the second (it compared the recording's id before, which was the same).
     */
    private val turn = java.util.concurrent.atomic.AtomicInteger(0)

    /** The recording that could not be played (or not to its end), until the screen has said so. */
    var failedId by mutableStateOf<String?>(null)

    fun stop() { turn.incrementAndGet(); playingId = null }

    fun play(store: RecordingStore, meta: RecordingMeta) {
        val mine = turn.incrementAndGet()
        playingId = meta.id; failedId = null
        Thread({
            var track: AudioTrack? = null
            var ok = false
            try {
                val rate = RecordingRules.SAMPLE_RATE
                val format = AudioFormat.Builder().setSampleRate(rate).setEncoding(AudioFormat.ENCODING_PCM_16BIT).setChannelMask(AudioFormat.CHANNEL_OUT_MONO).build()
                track = AudioTrack.Builder()
                    .setAudioAttributes(AudioAttributes.Builder().setUsage(AudioAttributes.USAGE_MEDIA).setContentType(AudioAttributes.CONTENT_TYPE_SPEECH).build())
                    .setAudioFormat(format).setTransferMode(AudioTrack.MODE_STREAM)
                    .setBufferSizeInBytes(maxOf(AudioTrack.getMinBufferSize(rate, AudioFormat.CHANNEL_OUT_MONO, AudioFormat.ENCODING_PCM_16BIT), RecordingRules.CHUNK_BYTES)).build()
                track.play()
                val key = SoundFile.key(meta)
                val file = store.soundFile(meta.id)
                val total = SoundFile.pcmBytes(key, file)
                var at = 0L
                while (PlayTurns.mine(turn.get(), mine)) {
                    val pcm = SoundFile.read(key, file, at, RecordingRules.CHUNK_BYTES)
                    if (pcm.isEmpty()) break
                    val n = track.write(pcm, 0, pcm.size)
                    if (n <= 0) break
                    at += n
                }
                ok = total > 0 && at >= total
                if (PlayTurns.mine(turn.get(), mine)) {
                    // stop() lets what was written play out, but release() cuts it off: waited for first (a Stop meanwhile still stops at once).
                    val until = System.nanoTime() + PlayTurns.drainMs(at / 2, track.playbackHeadPosition.toLong(), rate) * 1_000_000
                    track.stop()
                    while (PlayTurns.mine(turn.get(), mine) && System.nanoTime() < until) Thread.sleep(20)
                }
                if (!PlayTurns.mine(turn.get(), mine)) { track.pause(); track.flush() }
            } catch (e: Exception) {
                ok = false
            } finally {
                try { track?.release() } catch (e: Exception) { }
                // Only the player whose turn it still is says "not playing", and whether it failed (on the main thread, where Play and Stop run).
                android.os.Handler(android.os.Looper.getMainLooper()).post { if (PlayTurns.mine(turn.get(), mine)) { playingId = null; if (!ok) failedId = meta.id } }
            }
        }, "recording-player").start()
    }
}

/** The rule of [RecordingPlayer]: a player may go on only while its own turn is the latest one. */
object PlayTurns {
    fun mine(current: Int, mine: Int): Boolean = current == mine

    /** A little over what the phone's own sound path adds. */
    const val DRAIN_EXTRA_MS = 300L

    /** How long until [written] samples have been heard, when [played] have been so far. */
    fun drainMs(written: Long, played: Long, rate: Int): Long = (written - played).coerceIn(0L, 4L * rate) * 1000 / rate + DRAIN_EXTRA_MS
}
