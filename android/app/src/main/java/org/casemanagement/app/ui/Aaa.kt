package org.casemanagement.app.ui

import android.content.Context
import android.view.View
import android.view.accessibility.AccessibilityManager
import androidx.compose.foundation.layout.RowScope
import kotlinx.coroutines.sync.withLock
import androidx.compose.ui.semantics.clearAndSetSemantics
import kotlinx.coroutines.launch
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.verticalScroll
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.layout.layout
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.unit.sp
import androidx.compose.material3.MaterialTheme
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.compositionLocalOf
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateMapOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.Saver
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.composed
import androidx.compose.ui.draw.drawWithContent
import androidx.compose.ui.focus.onFocusChanged
import androidx.compose.ui.geometry.CornerRadius
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.input.InputMode
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalInputModeManager
import androidx.compose.ui.unit.dp

/*
 * 4.45.0 (WCAG 2.2 AAA): the pieces every screen shares for it: the keyboard focus ring, whether a
 * screen reader is on, "something was typed here" (so Back and a stray tap ask before discarding),
 * a screen's own title, and the one place that speaks to TalkBack without showing anything.
 */

/**
 * The keyboard focus ring (2.4.7, 2.4.13): a 3dp ring in the theme's primary colour with a 2dp ring
 * of the page colour inside it, so one of the two always stands out (the outer on a page, a row or
 * an outlined button; the inner on a filled button). Shown only while a hardware keyboard is
 * driving focus: a touch or TalkBack user never sees it. Nothing moves when it shows. Goes before
 * the control's clickable or focusable modifier.
 *
 * 4.45.0 (AN2): the ring never lies on the control's own text. On a button ([round], [inside]) it is
 * drawn inside the edge, in the button's own padding. Around anything else (a title, a heading, the
 * error summary, a confirmation) it is drawn just outside the control's bounds, in the space around
 * it: it was drawn 5dp inside before, on top of the first letters. [focusRingRow] is for a row.
 */
fun Modifier.focusRing(round: Boolean = false, inside: Boolean = round): Modifier = ring(round, outX = !inside, outY = !inside)

/**
 * The focus ring of a row as wide as its page (a list row, a tick box, an option of a list): its
 * sides are drawn just outside the row, in the page's margin, so they do not cover the first
 * letters or the tick box; its top and bottom are drawn inside the row's own 48dp, above and below
 * its text, so they do not lie on the row before or after it.
 */
fun Modifier.focusRingRow(): Modifier = ring(round = false, outX = true, outY = false)

private fun Modifier.ring(round: Boolean, outX: Boolean, outY: Boolean): Modifier = composed {
    var focused by remember { mutableStateOf(false) }
    val keyboard = LocalInputModeManager.current.inputMode == InputMode.Keyboard
    val outer = MaterialTheme.colorScheme.primary
    val inner = MaterialTheme.colorScheme.surface
    onFocusChanged { focused = it.isFocused }.drawWithContent {
        drawContent()
        if (focused && keyboard) {
            val o = FOCUS_RING_OUTER_DP.dp.toPx()
            val i = FOCUS_RING_INNER_DP.dp.toPx()
            val r = if (round) size.minDimension / 2 else 4.dp.toPx()
            // The outer edge of the whole ring, measured from the control's own edge: outside it, or the edge itself.
            val edge = FocusRingRules.outerEdge(o, i, outX, outY, size.width, size.height) ?: return@drawWithContent
            val (ex, ey) = edge
            drawRoundRect(outer, topLeft = Offset(-ex + o / 2, -ey + o / 2), size = Size(size.width + 2 * ex - o, size.height + 2 * ey - o),
                cornerRadius = CornerRadius((r + minOf(ex, ey) - o / 2).coerceAtLeast(0f)), style = Stroke(o))
            drawRoundRect(inner, topLeft = Offset(-ex + o + i / 2, -ey + o + i / 2), size = Size(size.width + 2 * ex - 2 * o - i, size.height + 2 * ey - 2 * o - i),
                cornerRadius = CornerRadius((r + minOf(ex, ey) - o - i / 2).coerceAtLeast(0f)), style = Stroke(i))
        }
    }
}

/** Where the focus ring is drawn, apart from Compose so the unit tests run it. */
object FocusRingRules {
    /**
     * How far outside the control's edge the ring's outer edge lies, across and down: the ring's
     * whole width ([outer] + [inner]) where it is drawn outside, 0 where it is drawn inside. Null
     * when a ring drawn inside would not fit the control ([width] by [height]).
     */
    fun outerEdge(outer: Float, inner: Float, outX: Boolean, outY: Boolean, width: Float, height: Float): Pair<Float, Float>? {
        val whole = outer + inner
        if (!outX && width <= 2 * whole) return null
        if (!outY && height <= 2 * whole) return null
        return (if (outX) whole else 0f) to (if (outY) whole else 0f)
    }

    /** How far into the control's own bounds the ring reaches on a side: nothing when it is drawn outside there. */
    fun covers(outer: Float, inner: Float, outside: Boolean): Float = if (outside) 0f else outer + inner
}

const val FOCUS_RING_OUTER_DP = 3
const val FOCUS_RING_INNER_DP = 2

/**
 * The app's text buttons (every dialog's buttons): Material's, with the keyboard focus ring. Every
 * screen uses this one (by name, in this package), as with [AlertDialog].
 */
@Composable
fun TextButton(onClick: () -> Unit, modifier: Modifier = Modifier, enabled: Boolean = true, content: @Composable RowScope.() -> Unit) =
    androidx.compose.material3.TextButton(onClick = onClick, modifier = modifier.focusRing(round = true), enabled = enabled, content = content)

/**
 * True while TalkBack (or another screen reader that explores by touch) is on; follows it being
 * turned on or off while a screen is open. The screen title, the error summary and a confirmation
 * take focus only then: with it off they are not a stop for the keyboard or Switch Access.
 */
@Composable
fun rememberScreenReaderOn(): Boolean {
    val context = LocalContext.current
    val manager = remember { context.getSystemService(Context.ACCESSIBILITY_SERVICE) as? AccessibilityManager }
    var on by remember { mutableStateOf(manager?.isTouchExplorationEnabled == true) }
    DisposableEffect(manager) {
        val listener = AccessibilityManager.TouchExplorationStateChangeListener { on = it }
        manager?.addTouchExplorationStateChangeListener(listener)
        on = manager?.isTouchExplorationEnabled == true
        onDispose { manager?.removeTouchExplorationStateChangeListener(listener) }
    }
    return on
}

/** Whether a screen reader is on right now (asked at the moment it matters, not when a screen opened). */
fun screenReaderOn(context: Context): Boolean =
    (context.getSystemService(Context.ACCESSIBILITY_SERVICE) as? AccessibilityManager)?.isTouchExplorationEnabled == true

/**
 * Whether anything that speaks the screen is on right now: TalkBack (exploring by touch), or any
 * other accessibility service that gives spoken feedback (Select to Speak reading, a third-party
 * screen reader). The voice assistant keeps its microphone closed until its button is pressed then.
 */
fun spokenFeedbackOn(context: Context): Boolean {
    val manager = context.getSystemService(Context.ACCESSIBILITY_SERVICE) as? AccessibilityManager ?: return false
    if (manager.isTouchExplorationEnabled) return true
    return try { manager.getEnabledAccessibilityServiceList(android.accessibilityservice.AccessibilityServiceInfo.FEEDBACK_SPOKEN).isNotEmpty() } catch (e: Exception) { false }
}

/**
 * Says [message] to TalkBack without moving the person. The one place the app does this.
 * 4.45.0 (AN20): it no longer uses Android's announcement call (deprecated from Android 16, and a
 * screen reader may ignore it). The words are put in the open window's status line ([SpokenLine],
 * [SpokenVoice]): a polite live region reads them once when they change, and they stay there until
 * the next message or until the person moves on, so they can be read again (on a braille display too).
 * [view] says which window asked (the in-person signing screen shows only what it asked itself).
 * [wait]: a wait ("Please wait…", "Loading clients…"): it is over as soon as anything else is said,
 * and its sayer takes it back when the wait ends ([Spoken.over]).
 */
fun announce(view: View?, message: String?, wait: Boolean = SpokenRules.isWait(message)) = Spoken.say(message, view, wait)

/** The rules of [Spoken], apart from Android so the unit tests run them. */
object SpokenRules {
    /**
     * Between two messages the line is empty for a moment, so the same words said twice are two changes
     * (each is read once). Longer than the tenth of a second Compose gathers changes over before it tells
     * the screen reader, so the empty moment is never folded away.
     */
    const val GAP_MS = 250L
    /** A wait ("Please wait…") is on the line at least this long before the next message replaces it. */
    const val MIN_SHOWN_MS = 400L

    /* 4.45.0 (W2-4): no message leaves the line after a fixed time. It stays until the next message, until
       the person moves on (another screen, the dialog closes, the app locks or is left), or until its wait is
       over. What is timed is only how soon the NEXT message may take its place: long enough to read it. */
    const val HOLD_BASE_MS = 1500L
    const val HOLD_PER_CHARACTER_MS = 70L
    const val HOLD_LEAST_MS = 2500L
    const val HOLD_MOST_MS = 15_000L

    /** How long [words] are on the line before the next message may replace them: longer for more words; a [wait] gives way at once. */
    fun holdMs(words: String, wait: Boolean = false): Long =
        if (wait) MIN_SHOWN_MS else (HOLD_BASE_MS + HOLD_PER_CHARACTER_MS * words.length).coerceIn(HOLD_LEAST_MS, HOLD_MOST_MS)

    /**
     * Time enough for [words] to be read aloud once, slowly. Only for words that also stay somewhere else on
     * the screen (a saved-notice, a reply in the conversation): after this the line lets them go and the
     * copy that stays is the one stop ([oneStopWith]).
     */
    fun readMs(words: String): Long = (2000L + 70L * words.length).coerceIn(4000L, 60_000L)

    /** A message on the front window's line this long has been said; one there for less when its window goes is said again in the next. */
    const val HEARD_MS = 1000L
    /** Moving to another screen takes the message off the line, unless it was said in this last moment (it was said for the new screen). */
    const val MOVED_KEEP_MS = 1500L

    /** Whether [message] is a wait: the app's waits all say so with "…" ("Please wait…", "Drafting… This can take up to a minute."). */
    fun isWait(message: String?): Boolean = message?.contains('…') == true

    /**
     * Whether the status line of window [mine] shows the message: only the window in [front] says it,
     * and only when the message was said while that window was in front ([saidIn]). So a message is
     * read in one window, once: it is not read again by the screen under a dialog when the dialog closes.
     */
    fun shows(mine: Any, front: Any?, saidIn: Any?): Boolean = mine === front && mine === saidIn

    /**
     * 4.45.0 (W2-3): whether a window's line may hold anything at all: never under the app lock or while the
     * app is away; and while the phone is handed over for signing in person ([signing]) only the signing
     * screen's own line ([ownLine]) may, and it only then.
     */
    fun lineMayShow(locked: Boolean, here: Boolean, signing: Boolean, ownLine: Boolean): Boolean = !locked && here && signing == ownLine

    /** What is put on the line for [message]: its words, or nothing for an empty one. */
    fun words(message: String?): String? = message?.trim()?.takeIf { it.isNotEmpty() }

    /**
     * 4.45.0 (W2-1): whether the status line is a stop for a screen reader: only while it has [words] to
     * say. With none it has no text, no description and nothing to focus: only the mark that it is a live region.
     */
    fun isStop(words: String): Boolean = words.isNotBlank()

    /**
     * 4.45.0: a moment after the app is unlocked or returned to, a question is answered or another window
     * comes in front, before anything is put on the line, so the screen reader has finished saying where the person is.
     */
    const val BACK_MS = 600L
    /** After a return at most this many messages that waited are said (the newest), each once. */
    const val MAX_AFTER_RETURN = 3
    /** At most this many messages wait their turn (the newest are kept). */
    const val MAX_WAITING = 16

    /** What is said after a return, of [waited] (oldest first): each message once, the newest [MAX_AFTER_RETURN]. */
    fun afterReturn(waited: List<String>): List<String> = waited.distinct().takeLast(MAX_AFTER_RETURN)

    /**
     * 4.45.0 (one message, one stop): whether [shown], a message that stays on the screen, is the very
     * message the window's status line holds now ([onLine]; "" for none). While it is, the status line
     * is the one stop for a screen reader and the copy that stays is not a second one.
     */
    fun alsoOnLine(shown: String?, onLine: String): Boolean = onLine.isNotEmpty() && shown?.trim() == onLine

    /**
     * What the visible line draws of [shown]: nothing while the screen shows the very same words somewhere
     * else ([elsewhere]: a saved-notice, a reply's row): they are seen there, once, and take no room at the foot
     * of the window. A screen reader still hears them from the line, once.
     */
    fun drawn(shown: String, elsewhere: List<String>): String = if (elsewhere.any { alsoOnLine(it, shown) }) "" else shown

    /* 4.45.0 (W2-2): the visible line never moves what is under a finger. It sits at the foot of its window,
       under the part that scrolls, so the room it needs comes off the bottom of that part and no row moves;
       and room once taken is kept until the person moves on, so nothing moves back either. */

    /** The visible line's own padding above and below its words. */
    const val LINE_PAD_DP = 4
    /** The line takes at most this share of the screen's height; longer words scroll inside it. */
    const val MOST_OF_SCREEN = 0.33f
    /** The side of the invisible live-region node, in pixels: the least a screen reader will land on, so the last message can be read again there. */
    const val VOICE_PX = 16

    /** The room kept in a dialog, where the line is between the text and the buttons: [lines] lines of [linePx] and the padding. */
    fun reservedPx(lines: Int, linePx: Float, padPx: Float): Int = if (lines <= 0) 0 else Math.ceil((lines * linePx + padPx).toDouble()).toInt()

    /** The line's height: what its words need ([wordsPx]), never less than it has been on this screen ([tallestPx]) or than is [reservedPx]. */
    fun roomPx(wordsPx: Int, tallestPx: Int, reservedPx: Int): Int = maxOf(wordsPx, tallestPx, reservedPx)
}

/** One message for the status line. [wait]: a wait, over as soon as anything else is said. [own]: said by the in-person signing screen itself. */
class Said(val words: String, val wait: Boolean = false, val own: Boolean = false)

/**
 * Where the person is, for the status line: at the app's screens ([here]: in front and unlocked); the
 * phone handed over for signing in person ([signing]); the window in front that has a status line
 * ([front]); a bare question in front of it, which has none ([question]).
 */
data class SpokenPlace(val here: Boolean, val signing: Boolean, val front: Any?, val question: Boolean)

/**
 * 4.45.0: what is on the status line, what waits and what is held, apart from Android and from time
 * itself (every call is told the time), so the unit tests run all of it.
 *
 * - One message at a time, in the window in front, each said once.
 * - Held, and said once afterwards (the newest few, a moment after): while the app is locked or away;
 *   while a bare question is in front ("Discard what you typed?", the no-screen-lock warning); while
 *   no window with a line is in front; and, for everything but the signing screen's own messages,
 *   while the phone is handed over for signing in person (W2-3: no staff message, so no client's
 *   name, is ever on the screen a different person is holding).
 * - A message whose window goes (a dialog opens over it or closes, the app locks) before it has been
 *   on the line for a second is said again in the next window; it is never lost (W2-8).
 * - No message leaves after a fixed time (W2-4): see [SpokenRules.holdMs].
 */
class SpokenBook {
    var onLine: Said? = null
        private set
    /** The window whose line holds [onLine]. */
    var lineOf: Any? = null
        private set
    private var since = 0L
    private var quietUntil = 0L
    private var wasOpen = false
    private var lastFront: Any? = null
    private val toSay = ArrayDeque<Said>()
    private val parked = ArrayList<Said>()

    /** How many messages wait their turn or are held. */
    val waiting: Int get() = toSay.size + parked.size

    /** [m] is to be said. The same words already waiting are one message. */
    fun add(m: Said) {
        if (toSay.any { it.words == m.words && it.own == m.own } || parked.any { it.words == m.words }) return
        toSay.addLast(m)
        while (toSay.size > SpokenRules.MAX_WAITING) toSay.removeFirst()
    }

    /** [words] are no longer true (the wait ended) or are kept elsewhere on the screen: off the line, and not said if they still waited. */
    fun over(words: String, now: Long) {
        toSay.removeAll { it.words == words }; parked.removeAll { it.words == words }
        if (onLine?.words == words) clear(now)
    }

    /** The person went to another screen: the message goes, unless it was said in this last moment (it was said for the new screen). A wait always goes. */
    fun movedOn(now: Long) {
        val m = onLine ?: return
        if (m.wait || now - since >= SpokenRules.MOVED_KEEP_MS) clear(now)
        toSay.removeAll { it.wait }
    }

    private fun clear(now: Long) { onLine = null; lineOf = null; quietUntil = maxOf(quietUntil, now + SpokenRules.GAP_MS) }

    private fun settle(now: Long) { quietUntil = maxOf(quietUntil, now + SpokenRules.BACK_MS) }

    private fun newest(list: List<Said>): List<Said> {
        val keep = SpokenRules.afterReturn(list.map { it.words })
        return keep.map { w -> list.last { it.words == w } }
    }

    /**
     * Brings the line up to [now] with the person at [place]. Returns after how many milliseconds to look
     * again (a message is waiting for its turn), or null when only something new can change the line.
     */
    fun step(place: SpokenPlace, now: Long): Long? {
        if (place.front !== lastFront) { lastFront = place.front; settle(now) }
        val open = place.here && !place.question && place.front != null
        // The message on the line and its window: gone from in front, locked, handed over, handed back.
        onLine?.let { m ->
            if (!(open && place.front === lineOf && m.own == place.signing)) {
                val heard = now - since >= SpokenRules.HEARD_MS
                clear(now)
                if (!heard) toSay.addFirst(m)
            }
        }
        if (place.signing) {
            // Handed over: everything but the signing screen's own words is held until staff have the phone back.
            val staff = toSay.filter { !it.own }
            if (staff.isNotEmpty()) {
                toSay.removeAll(staff)
                staff.forEach { s -> if (parked.none { it.words == s.words }) parked.add(s) }
            }
        } else {
            // Handed back: the signing screen's words are for nobody else; what was held is said now, the newest few.
            toSay.removeAll { it.own }
            if (parked.isNotEmpty()) {
                val back = newest(parked); parked.clear()
                back.asReversed().forEach { toSay.addFirst(it) }
                settle(now)
            }
        }
        if (open && !wasOpen) {
            // Back (unlocked, returned, the question answered): each message that waited once, the newest few, after a moment.
            if (toSay.size > 1) { val back = newest(toSay.toList()); toSay.clear(); toSay.addAll(back) }
            settle(now)
        }
        wasOpen = open
        if (!open) return null
        val next = toSay.firstOrNull() ?: return null
        onLine?.let { m ->
            val due = since + SpokenRules.holdMs(m.words, m.wait)
            if (now < due) return due - now
            clear(now)
        }
        if (now < quietUntil) return quietUntil - now
        toSay.removeFirst()
        onLine = next; lineOf = place.front; since = now
        return if (toSay.isEmpty()) null else SpokenRules.holdMs(next.words, next.wait)
    }
}

/** What the app says without moving the person: one message at a time, each once, in the window in front. */
object Spoken {
    /** The words on the status line now ("" for none). */
    var text by mutableStateOf("")
        private set
    /** The window the words were said in. */
    var saidIn by mutableStateOf<Any?>(null)
        private set
    /** The windows that have a status line, the one in front last (a dialog is above its screen). */
    internal val windows = androidx.compose.runtime.mutableStateListOf<Any>()
    /** Bare questions open now ("Discard what you typed?", the no-screen-lock warning): they have no line, so what is said waits for the answer. */
    internal val questions = androidx.compose.runtime.mutableStateListOf<Any>()
    /** Words a screen keeps showing by itself ([oneStopWith]), with the status line of its window: that line does not draw them a second time. */
    internal val elsewhere = androidx.compose.runtime.mutableStateListOf<Pair<Any, String>>()
    /** The status line of the in-person signing screen, while it is open, and the window it is in. */
    private var ownLine by mutableStateOf<Any?>(null)
    private var ownRoot: java.lang.ref.WeakReference<View>? = null

    private sealed class Event {
        class Say(val m: Said) : Event()
        class Over(val words: String) : Event()
        object MovedOn : Event()
        object Look : Event()
    }
    private val events = kotlinx.coroutines.channels.Channel<Event>(64, kotlinx.coroutines.channels.BufferOverflow.DROP_OLDEST)
    private val one = kotlinx.coroutines.sync.Mutex()
    private val book = SpokenBook()

    /** [from]: the view of the window that asked; [wait]: see [announce]. */
    fun say(message: String?, from: View? = null, wait: Boolean = SpokenRules.isWait(message)) {
        val words = SpokenRules.words(message) ?: return
        val root = ownRoot?.get()
        val own = root != null && from != null && from.rootView === root
        events.trySend(Event.Say(Said(words, wait, own)))
    }

    /** [message] is over: a wait that ended, or words the screen keeps showing somewhere else. It leaves the line, and is not said if it still waited. */
    fun over(message: String?) { SpokenRules.words(message)?.let { events.trySend(Event.Over(it)) } }

    /** The person went to another screen of the same window. */
    fun movedOn() { events.trySend(Event.MovedOn) }

    internal fun open(line: Any, ownRoot: View?) {
        if (windows.none { it === line }) windows.add(line)
        if (ownRoot != null) { ownLine = line; this.ownRoot = java.lang.ref.WeakReference(ownRoot) }
    }

    internal fun close(line: Any) {
        windows.remove(line)
        if (ownLine === line) { ownLine = null; ownRoot = null }
    }

    private fun place() = SpokenPlace(org.casemanagement.app.AppFront.here, org.casemanagement.app.AppFront.handedOver, windows.lastOrNull(), questions.isNotEmpty())

    /**
     * Keeps the line: run by the app's root while it is on screen (one at a time). The rules are
     * [SpokenBook]'s. 4.45.0: nothing is put on any line while the app is locked or not in front, while a
     * bare question is in front, or (but for the signing screen's own words) while the phone is handed
     * over for signing in person; what is said then waits, and is said once when that is over.
     */
    suspend fun run() = one.withLock {
        try {
            kotlinx.coroutines.coroutineScope {
                // Whatever changes about where the person is (lock, away, handed over, a window opening or closing) is looked at at once.
                val watch = launch { androidx.compose.runtime.snapshotFlow { place() }.collect { events.trySend(Event.Look) } }
                try {
                    var again: Long? = 0L
                    while (true) {
                        // A message waiting for its turn is looked at again when its turn comes (nothing that is said meanwhile is lost).
                        val turn = again?.let { ms -> launch { kotlinx.coroutines.delay(ms.coerceAtLeast(1)); events.trySend(Event.Look) } }
                        var e: Event? = events.receive()
                        turn?.cancel()
                        val now = android.os.SystemClock.uptimeMillis()
                        while (e != null) {
                            when (e) {
                                is Event.Say -> book.add(e.m)
                                is Event.Over -> book.over(e.words, now)
                                Event.MovedOn -> book.movedOn(now)
                                Event.Look -> { }
                            }
                            e = events.tryReceive().getOrNull()
                        }
                        again = book.step(place(), now)
                        saidIn = book.lineOf; text = book.onLine?.words ?: ""
                    }
                } finally { watch.cancel() }
            }
        } finally { text = ""; saidIn = null }
    }

    /**
     * What the status line of window [me] shows now: the words said in it while it is in front; nothing
     * under the app lock (in any window, the lock screen's own question included), while the app is away,
     * or, on any line but the signing screen's own, while the phone is handed over for signing in person.
     */
    fun shownIn(me: Any, locked: Boolean): String =
        if (SpokenRules.lineMayShow(locked, org.casemanagement.app.AppFront.here, org.casemanagement.app.AppFront.handedOver, me === ownLine) &&
            SpokenRules.shows(me, windows.lastOrNull(), saidIn)) text else ""
}

/** The status line of the window a screen is in (the main screen provides its own), for a message that stays on the screen and must not be a second stop. */
val LocalStatusLine = compositionLocalOf<Any?> { null }

/**
 * For a message that stays on the screen while the status line says the same words ([text]): it is
 * not a stop of its own for a screen reader until the status line has let the words go (4.45.0: a
 * result is one stop, not two). Seen all the while. The line lets them go once they have had time to
 * be read aloud ([SpokenRules.readMs]); from then on this copy is the one stop, and the one place the words are seen.
 */
@Composable
fun Modifier.oneStopWith(text: String?): Modifier {
    val line = LocalStatusLine.current ?: return this
    val same = SpokenRules.alsoOnLine(text, Spoken.shownIn(line, LocalAppLocked.current))
    // Seen here, so the visible line does not show the same words a second time (SpokenRules.drawn).
    DisposableEffect(line, text) {
        val mark = text?.trim()?.takeIf { it.isNotEmpty() }?.let { line to it }
        if (mark != null) Spoken.elsewhere.add(mark)
        onDispose { if (mark != null) Spoken.elsewhere.remove(mark) }
    }
    LaunchedEffect(same, text) {
        if (same && text != null) { kotlinx.coroutines.delay(SpokenRules.readMs(text.trim())); Spoken.over(text) }
    }
    return if (same) this.clearAndSetSemantics { } else this
}

/**
 * The status line of a window (the main screen, sign-in, the signing screen, each dialog), as it is
 * SEEN: where [announce] puts its words. [me] names the window; [SpokenVoice] with the same [me] is
 * what a screen reader hears.
 *
 * 4.45.0 (W2-1): this copy has no semantics at all, so it is never a stop for a screen reader, empty or not.
 * 4.45.0 (W2-2): it never moves what is under a finger. It is placed at the foot of its window, under
 * the part that scrolls; the room it needs comes off the bottom of that part, and room once taken is
 * kept (empty) until the person moves on ([screen] changes, or the dialog closes), so no row moves when
 * a message comes, changes or goes, at any text size. In a dialog, where it sits between the text and
 * the buttons, [reservedLines] of room are there from the start. The words are shown in full (no
 * line is cut); words longer than a third of the screen scroll inside the line.
 * [own]: the in-person signing screen's line (it shows only what that screen itself says).
 */
@Composable
fun SpokenLine(modifier: Modifier = Modifier, me: Any = remember { Any() }, reservedLines: Int = 0, screen: Any? = null, own: Boolean = false) {
    SpokenWindow(me, own)
    val shown = SpokenRules.drawn(Spoken.shownIn(me, LocalAppLocked.current), Spoken.elsewhere.filter { it.first === me }.map { it.second })
    val style = MaterialTheme.typography.bodyMedium
    val density = androidx.compose.ui.platform.LocalDensity.current
    val reserved = with(density) {
        SpokenRules.reservedPx(reservedLines, (if (style.lineHeight.isSp) style.lineHeight else 21.sp).toPx(), (2 * SpokenRules.LINE_PAD_DP).dp.toPx())
    }
    // The tallest the line has been on this screen (or in this dialog): room once taken is kept until the person moves on.
    val tallest = remember(me, screen) { intArrayOf(0) }
    val most = (androidx.compose.ui.platform.LocalConfiguration.current.screenHeightDp * SpokenRules.MOST_OF_SCREEN).dp
    val edge = MaterialTheme.colorScheme.outline
    androidx.compose.foundation.layout.Box(modifier.fillMaxWidth().clearAndSetSemantics { }.layout { measurable, constraints ->
        val words = measurable.measure(constraints.copy(minHeight = 0))
        val height = SpokenRules.roomPx(words.height, tallest[0], reserved).coerceAtMost(constraints.maxHeight)
        tallest[0] = height
        layout(words.width, height) { words.place(0, 0) }
    }) {
        if (shown.isNotEmpty()) androidx.compose.material3.Text(shown, style = style, color = MaterialTheme.colorScheme.onSurface,
            modifier = Modifier.fillMaxWidth().heightIn(max = most)
                // At the foot of a window a thin line marks it off from the page above it.
                .drawBehind { if (reservedLines == 0) drawLine(edge, Offset(0f, 0f), Offset(size.width, 0f), 1.dp.toPx()) }
                .verticalScroll(androidx.compose.foundation.rememberScrollState()).padding(vertical = SpokenRules.LINE_PAD_DP.dp))
    }
}

/**
 * Window [me] has a status line. [SpokenLine] says so itself; a window whose content may speak as it is
 * first composed (the in-person signing screen, back from a turn of the phone at "Staff: unlock to
 * continue") says so before that content, so those words are known as its [own].
 */
@Composable
fun SpokenWindow(me: Any, own: Boolean = false) {
    val root = androidx.compose.ui.platform.LocalView.current.rootView
    DisposableEffect(me) { Spoken.open(me, if (own) root else null); onDispose { Spoken.close(me) } }
}

/**
 * The status line of window [me] as a screen reader HEARS it: a small node that is always there (so a
 * message is a change to it, which a polite live region reads once, and not a new item), with nothing
 * drawn, placed by the caller as the LAST item of its window (after the tab bar; after a dialog's
 * buttons), where it stands between nothing and nothing.
 *
 * 4.45.0 (W2-1): with nothing to say it has no text, no description and no action: only the mark that
 * it is a live region, so no screen reader stops on it, on any screen, in any dialog. While a message
 * is current it carries the words: read once as they arrive, and, being the last item of the window,
 * never a stop the person must pass to reach anything; moving to the last item reads the message again.
 */
@Composable
fun SpokenVoice(me: Any, modifier: Modifier = Modifier) {
    val words = Spoken.shownIn(me, LocalAppLocked.current)
    val side = with(androidx.compose.ui.platform.LocalDensity.current) { SpokenRules.VOICE_PX.toDp() }
    androidx.compose.foundation.layout.Box(modifier.size(side).clearAndSetSemantics {
        liveRegion = LiveRegionMode.Polite
        if (SpokenRules.isStop(words)) contentDescription = words
    })
}

/**
 * A bare question in front (the "Discard what you typed?" question, the no-screen-lock warning): it
 * has no status line of its own, so what is said while it is open waits, and is said once, a moment
 * after it is answered, in the window that is in front then (4.45.0, W2-8).
 */
@Composable
fun SpokenQuestion() {
    val me = remember { Any() }
    DisposableEffect(me) { Spoken.questions.add(me); onDispose { Spoken.questions.remove(me) } }
}

/* ---------- Typed text is never lost silently (3.3.6) ---------- */

/** Whether something was typed or chosen in a form ([dirty]), and whether it is being saved now. */
class FormEdits(dirty: Boolean = false) {
    var dirty by mutableStateOf(dirty)
    var saving by mutableStateOf(false)
}

/** The form a field belongs to: a dialog (LockAware.kt) or a screen in [FormScreen]; null elsewhere. */
val LocalFormEdits = compositionLocalOf<FormEdits?> { null }

private val formEditsSaver = Saver<FormEdits, Boolean>(save = { it.dirty }, restore = { FormEdits(it) })

@Composable
fun rememberFormEdits(): FormEdits = rememberSaveable(saver = formEditsSaver) { FormEdits() }

const val DISCARD_TEXT = "What you typed has not been saved and cannot be brought back."
const val DISCARD_YES = "Discard"
const val DISCARD_NO = "Keep editing"
fun discardTitle(what: String?): String = if (what.isNullOrBlank()) "Discard what you typed?" else "Discard $what?"

/**
 * A form that is a whole screen: once something is typed or chosen in it, Back (the system's or the
 * title bar's) asks before discarding, naming [what] ("this case note"). Leaving after a save does
 * not ask, and while a save is under way [HoldBackWhileSaving] answers Back instead.
 */
@Composable
fun FormScreen(what: String, content: @Composable () -> Unit) {
    val edits = rememberFormEdits()
    var ask by rememberSaveable { mutableStateOf(false) }
    var leaving by remember { mutableStateOf(false) }
    val back = androidx.activity.compose.LocalOnBackPressedDispatcherOwner.current?.onBackPressedDispatcher
    // Before the content, so a Back handler of the screen's own (still saving) is asked first.
    androidx.activity.compose.BackHandler(enabled = edits.dirty && !edits.saving && !leaving) { ask = true }
    CompositionLocalProvider(LocalFormEdits provides edits) { content() }
    if (ask) Confirm(discardTitle(what), DISCARD_TEXT, DISCARD_YES, { leaving = true }, { ask = false }, no = DISCARD_NO)
    LaunchedEffect(leaving) {
        if (leaving) { back?.onBackPressed(); leaving = false }
    }
}

/* ---------- A screen's own title (2.4.2, 2.4.8) ---------- */

/** The titles screens gave themselves once loaded, by back stack entry. */
object ScreenTitles {
    val byEntry = mutableStateMapOf<String, String>()

    /**
     * 4.45.0 (AN10): the routes whose screen names itself once its record has loaded. On these the
     * title takes TalkBack's focus when the name is there (so "Jordan Example" is said, not
     * "Client"), or after [NAME_WAIT_MS] (a second and a half) when the record is slow or cannot be read. A route that
     * names itself and is not listed is learned the first time it does ([learned]).
     */
    val SELF_NAMED = setOf("client/{id}", "track/{clientId}/{trackId}", "equipmentItem/{id}", "at/{kind}", "atRecord/{id}", "atEdit/{kind}/{id}/{parent}",
        "referral/{id}", "thread/{clientId}", "cohort/{id}", "contract/{id}", "deviceRequest/{id}", "quiz/{id}", "quizNew/{trackId}", "quizAi/{trackId}",
        "adminSection/{section}")
    val learned: MutableSet<String> = java.util.concurrent.ConcurrentHashMap.newKeySet()
    const val NAME_WAIT_MS = 1500L

    /** Whether the title of [route] (its query left off) waits for the screen's own name before it takes focus. */
    fun waitsForName(route: String?): Boolean {
        val r = route?.substringBefore('?') ?: return false
        return r in SELF_NAMED || r in learned
    }
}

/**
 * Names the open screen after what it shows ("Jordan Example", "Edit repair: Braille display"),
 * once that is known; until then the title bar shows the screen's kind ("Client").
 */
@Composable
fun ScreenTitle(text: String?) {
    val entry = androidx.lifecycle.viewmodel.compose.LocalViewModelStoreOwner.current as? androidx.navigation.NavBackStackEntry ?: return
    val id = entry.id
    val route = entry.destination.route?.substringBefore('?')
    val title = text?.trim().orEmpty()
    DisposableEffect(id, title) {
        if (title.isNotEmpty()) { ScreenTitles.byEntry[id] = title; if (route != null) ScreenTitles.learned.add(route) }
        onDispose { }
    }
}
