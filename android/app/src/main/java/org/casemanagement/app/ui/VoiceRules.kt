package org.casemanagement.app.ui

import org.json.JSONObject

/*
 * 4.45.0: the hands-free voice assistant's rules that need no phone, as the iPhone app has them
 * (VoiceAssistant.swift): how long a pause sends what was heard, when the microphone opens again
 * by itself, who reads a reply, what each control is called, and what is told about the record the
 * assistant was opened from.
 */

enum class VoicePhase { Idle, Listening, Confirming, Thinking, Speaking }

/** Who reads a reply: the screen reader (so it also reaches a braille display), the assistant's own voice, or nobody (it is shown). */
enum class ReplyRoute { Reader, Voice, Shown }

object VoiceRules {
    /** Seconds of silence after speech before what was heard is sent, in milliseconds; 0 = only when the microphone button is pressed. */
    const val DEFAULT_PAUSE_MS = 1800
    val PAUSE_CHOICES = listOf("1800" to "1.8 seconds", "3000" to "3 seconds", "5000" to "5 seconds", "0" to "Until I tap the microphone")
    // Each hint is part of its label, so it is read with it and adds no stop.
    const val PAUSE_LABEL = "Pause before sending (how long a pause in speech sends what was heard)"
    const val VIA_READER_LABEL = "Read replies with the screen reader (with TalkBack on, replies are read by it and shown on a braille display, instead of in the assistant's own voice; the microphone then waits for its button after each reply)"
    const val AUTO_LISTEN_LABEL = "Start listening when opened (the microphone opens by itself when the assistant opens, once the microphone is allowed; with a screen reader on, it waits for the microphone button)"

    /**
     * 4.45.0: whether the microphone opens by itself when the assistant opens. Never while a screen
     * reader or another service that speaks is on ([spokenFeedback]): it would be reading the screen
     * aloud, and the microphone would take that reading for the request. Then the microphone waits
     * for its button. Without one, the person's own setting ([autoListen]) decides.
     */
    fun opensWhenOpened(autoListen: Boolean, spokenFeedback: Boolean): Boolean = autoListen && !spokenFeedback
    const val HANDS_FREE_LABEL = "Hands-free (listens again after each reply, without tapping the microphone)"
    const val OPTIONS_HEADING = "Listening options"

    /** Nobody has touched the phone for this long while it listens: it stops, so the phone can sleep and the app lock engage. */
    const val UNATTENDED_MS = 180_000L
    const val UNATTENDED_CHECK_MS = 15_000L

    const val PERMISSION_TITLE = "Allow the microphone for the voice assistant?"
    const val PERMISSION_TEXT = "The phone will ask to let this app use the microphone. The assistant listens only while this screen says it is listening, and you can stop it at any time. " +
        "What you say is turned into text on this phone when the phone can do that; otherwise by the phone's own speech service. You can always type instead."
    const val MIC_OFF = "Microphone access is off, so the assistant cannot listen. Turn the microphone on for this app in the phone's Settings, then try again. You can type your request instead."
    const val OPEN_SETTINGS = "Open this app's settings"
    const val NO_RECOGNISER = "This phone has no speech recognition. Type your request instead."
    const val NOT_AVAILABLE = "Speech recognition isn't available right now. It may need a network connection. Try again in a moment, or type your request."
    const val NOT_HEARD = "I didn't hear anything. Tap the microphone and speak after the tone. If this keeps happening, check that the microphone is allowed for this app in the phone's Settings."
    const val NOT_MADE_OUT = "I couldn't make that out. Tap the microphone to try again."
    const val NO_MICROPHONE = "The microphone could not be started. Close any other app that is using it, then try again."
    const val STILL_WAITING = " Nothing is saved yet. Choose Accept and save, or Decline."
    /** 4.45.0: said once on the assistant's screen when the phone's own voice could not read a reply aloud. */
    const val VOICE_NOT_STARTED = "The phone's voice could not be started, so replies are shown on this screen and not read aloud. Check that a text-to-speech voice is set up in the phone's Settings; hands-free listening is off until then."

    /**
     * What the screen reader is given when the phone's voice could not read [reply] aloud: with one on,
     * the reply itself (so it is still heard), after the notice the [first] time; with none on, nothing
     * (the notice and the reply are on the screen, and nothing would read a status line).
     */
    fun unspokenSay(reply: String, first: Boolean, screenReader: Boolean): String? =
        if (!screenReader) null else listOfNotNull(VOICE_NOT_STARTED.takeIf { first }, reply.trim().takeIf { it.isNotEmpty() }).joinToString(" ").takeIf { it.isNotEmpty() }
    const val ABOUT = "Nothing is saved until you say yes. Speech is turned into text on this phone when it can be, otherwise by the phone's own speech service."
    const val INTRO = "Tap the microphone and speak, or type below. Try: “What’s my next appointment?”, “Read me Jordan’s latest note”, “Log 2 hours for Jordan, screen-reader training”, or “What can you do?”"

    /** A saved pause that is not one of the choices reads as the usual one. */
    fun pauseMs(saved: Int): Int = if (PAUSE_CHOICES.any { it.first == saved.toString() }) saved else DEFAULT_PAUSE_MS

    /** How long the microphone waits for speech to START before saying it heard nothing. */
    fun startWindowMs(pauseMs: Int): Long = maxOf(7000L, pauseMs * 3L)

    /**
     * Who reads a reply. With a screen reader on, it reads the reply when asked to ([viaReader]) or
     * when the assistant's own voice is off; otherwise the assistant's voice does, when
     * [speakAloud] is ticked; otherwise the reply is only shown.
     */
    fun replyRoute(speakAloud: Boolean, screenReader: Boolean, viaReader: Boolean): ReplyRoute = when {
        screenReader && (viaReader || !speakAloud) -> ReplyRoute.Reader
        speakAloud -> ReplyRoute.Voice
        else -> ReplyRoute.Shown
    }

    /**
     * How long a reply read by the screen reader is shown as being read ("Speaking…", with Stop):
     * Android does not say when TalkBack has finished, so this is a guess at a slow rate, about 8
     * characters a second (4.45.0: it was 12), after a moment for "Working", and at most a minute.
     * The microphone never opens on this guess (see [relisten]).
     */
    fun readerWaitMs(text: String): Long = minOf(60_000L, 2500L + text.length * 1000L / READER_CHARS_PER_SECOND)
    const val READER_CHARS_PER_SECOND = 8

    /**
     * Whether the microphone opens by itself after a reply. Never after a typed or tapped turn, nor
     * when the loop was ended. Never after a reply the screen reader read ([viaReader]), a
     * confirmation question or not (4.45.0: hands-free opened it after a guessed reading time):
     * the app cannot know when the screen reader has finished, and the microphone would hear the
     * end of the reply as the next request, so it waits for its button. After the assistant's own
     * voice, whose end is known, a confirmation question is listened for, and anything else in hands-free.
     */
    fun relisten(endLoop: Boolean, typedTurn: Boolean, awaiting: Boolean, handsFree: Boolean, viaReader: Boolean): Boolean =
        !endLoop && !typedTurn && !viaReader && (awaiting || handsFree)

    /** What the microphone button does right now. While an answer is listened for the name has no answer word in it: TalkBack may read it into the open microphone. */
    fun micLabel(phase: VoicePhase, awaiting: Boolean): String = when (phase) {
        VoicePhase.Listening -> "Stop listening and send"
        VoicePhase.Confirming -> "Send answer"
        VoicePhase.Speaking -> "Stop speaking and listen"
        VoicePhase.Thinking, VoicePhase.Idle -> if (awaiting) "Answer by voice" else "Start listening"
    }

    fun statusText(phase: VoicePhase, awaiting: Boolean, handsFree: Boolean): String = when (phase) {
        VoicePhase.Listening -> "Listening…"
        VoicePhase.Confirming -> "Listening for your answer…"
        VoicePhase.Thinking -> "Working…"
        VoicePhase.Speaking -> "Speaking…"
        VoicePhase.Idle -> if (awaiting) "Waiting for your answer. Nothing is saved yet." else if (handsFree) "Hands-free is on. Tap the microphone to start." else "Tap the microphone to speak."
    }

    /** The answer buttons. Their names avoid the words that answer by voice ("yes", "no", "cancel"): heard by the microphone they are unclear, never an answer. */
    fun acceptLabel(retry: Boolean): String = if (retry) "Accept and try again" else "Accept and save"
    const val DECLINE_LABEL = "Decline"
    const val STOP_LABEL = "Stop"

    /** A conversation row as TalkBack reads it. "said" keeps a row read into the open microphone ("You said: Yes") from being an answer. */
    fun rowText(role: String, text: String): String = (if (role == "user") "You said: " else "Assistant said: ") + text
    fun draftText(heard: String): String = "Heard so far, not sent yet: $heard"

    fun droppedText(retry: Boolean): String = if (retry) "Not retried. It may already have been saved, so check before trying again." else "Cancelled. Nothing was saved."

    fun unattendedText(awaiting: Boolean): String = "Stopped listening after 3 minutes without a tap, so the phone can lock. Tap the microphone to carry on." +
        if (awaiting) STILL_WAITING else ""

    /** Two stretches of speech heard one after the other, as one request. */
    fun joinHeard(before: String, after: String): String = listOf(before.trim(), after.trim()).filter { it.isNotEmpty() }.joinToString(" ")

    /* ---------- The record the assistant was opened from ---------- */

    /** Told to the interpreter as the person's own first words, so "her latest note" and "this track" mean what is on screen; null when opened from no record. */
    fun contextSpoken(clientId: Int, clientName: String, trackTitle: String?): String? {
        if (clientId <= 0) return null
        return "I'm looking at $clientName's record" + (if (!trackTitle.isNullOrBlank()) ", on the training track $trackTitle" else "") + "."
    }

    /** Sent with each request as `context`, as the iPhone app sends it; null when opened from no record. */
    fun contextParams(clientId: Int, clientName: String, trackId: Int, trackTitle: String?): JSONObject? {
        if (clientId <= 0) return null
        val p = JSONObject().put("client_id", clientId).put("client_name", clientName)
        if (trackId > 0) p.put("track_id", trackId)
        if (!trackTitle.isNullOrBlank()) p.put("track_title", trackTitle)
        return p
    }

    /** "Asking about Jordan Example, Screen reader training." */
    fun aboutText(clientId: Int, clientName: String, trackTitle: String?): String? =
        if (clientId <= 0) null else "Asking about $clientName" + (if (!trackTitle.isNullOrBlank()) ", $trackTitle" else "") + "."

    /** The assistant's screen for a client, and for one of their tracks ([encode] makes a name safe in a route). */
    fun route(clientId: Int, clientName: String, trackId: Int = 0, trackTitle: String = "", encode: (String) -> String): String =
        "voice/$clientId/" + encode(clientName.ifEmpty { "-" }) + if (trackId > 0) "?track=$trackId&title=" + encode(trackTitle) else ""
}
