package org.casemanagement.app

import org.casemanagement.app.ui.DIALOG_STATUS_LINES
import org.casemanagement.app.ui.Flash
import org.casemanagement.app.ui.Said
import org.casemanagement.app.ui.SpokenBook
import org.casemanagement.app.ui.SpokenPlace
import org.casemanagement.app.ui.SpokenRules
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.io.File

/**
 * 4.45.0, the second accessibility round on the Android app (W2-1 to W2-8): the status line that
 * `announce()` writes to. The rules are run as the app runs them ([SpokenBook], [SpokenRules],
 * [RecordingRules]); where a rule is a matter of how a screen is put together, the screen's text is
 * read ("text"). Made-up names only. Nothing here was run on a phone or heard with TalkBack.
 */
class V445WcagR2Test {
    private val app = File("src/main/java/org/casemanagement/app")
    private fun source(name: String) = File(app, name).readText()

    private val screen = Any()
    private val dialog = Any()
    private fun at(front: Any? = screen, here: Boolean = true, signing: Boolean = false, question: Boolean = false) = SpokenPlace(here, signing, front, question)

    /** Runs the book until it has nothing more to do by itself, as the app's loop does; returns the time it stopped at. */
    private fun SpokenBook.settle(place: SpokenPlace, from: Long, seen: MutableList<String> = ArrayList()): Long {
        var now = from
        var last: Said? = onLine
        repeat(200) {
            val again = step(place, now)
            if (onLine !== last) { last = onLine; onLine?.let { seen.add(it.words) } }
            if (again == null) return now
            now += again
        }
        throw AssertionError("the status line never came to rest")
    }

    /* ---------- W2-1: when the line is a stop ---------- */

    @Test fun anEmptyStatusLineIsNoStopAndTheVisibleCopyNeverIs() {
        assertFalse(SpokenRules.isStop("")); assertFalse(SpokenRules.isStop("  ")); assertTrue(SpokenRules.isStop("Saved."))
        // text: the copy that is seen has no semantics at all; the one a screen reader hears has words only while it is a stop,
        // and is always a polite live region; the empty one-line-high text of before is gone.
        val aaa = source("ui/Aaa.kt")
        val seen = aaa.substring(aaa.indexOf("fun SpokenLine("), aaa.indexOf("fun SpokenVoice("))
        assertTrue(seen.contains("modifier.fillMaxWidth().clearAndSetSemantics { }"))
        assertFalse(seen.contains("liveRegion")); assertFalse(seen.contains("contentDescription ="))
        assertTrue(seen.contains("if (shown.isNotEmpty()) androidx.compose.material3.Text("))
        val heard = aaa.substring(aaa.indexOf("fun SpokenVoice("), aaa.indexOf("fun SpokenQuestion("))
        assertTrue(heard.contains("liveRegion = LiveRegionMode.Polite"))
        assertTrue(heard.contains("if (SpokenRules.isStop(words)) contentDescription = words"))
        assertFalse(heard.contains("focusable")); assertFalse(heard.contains("Text("))
        assertFalse(aaa.contains("Modifier.height(1.dp)"))
        // text: in every window that has the line, what is heard is the last item: after the tabs, after a dialog's buttons,
        // at the foot of sign-in and of the signing screen.
        val root = source("ui/RootScreen.kt")
        assertTrue(root.indexOf("SpokenVoice(statusLine, Modifier.align(Alignment.BottomEnd))") > root.indexOf("TabBar(tabs, tabRoute)"))
        val dialogs = source("ui/LockAware.kt")
        assertTrue(dialogs.indexOf("SpokenVoice(line, Modifier.align(androidx.compose.ui.Alignment.BottomEnd))") > dialogs.indexOf("confirmButton()"))
        listOf("ui/LoginScreen.kt", "ui/SignaturesScreen.kt").forEach { f ->
            val s = source(f)
            assertTrue(f, s.indexOf("SpokenVoice(statusLine, Modifier.align(androidx.compose.ui.Alignment.End))") > s.indexOf("SpokenLine(Modifier.padding(horizontal = 16.dp), statusLine"))
        }
        // A screen reader will land on the node while it has words (so the last message can be read again there).
        assertTrue(SpokenRules.VOICE_PX >= 15)
    }

    /* ---------- W2-2: a message moves nothing ---------- */

    @Test fun theLineKeepsItsRoomSoNothingMovesUnderAFinger() {
        // A dialog has one line's room from the start, at any text size (the line's height is in the text's own units).
        assertEquals(1, DIALOG_STATUS_LINES)
        assertEquals(0, SpokenRules.reservedPx(0, 42f, 16f))
        assertEquals(58, SpokenRules.reservedPx(1, 42f, 16f))
        assertEquals(142, SpokenRules.reservedPx(1, 126f, 16f))             // text at 200% of a larger display size
        // Words that fit the room change nothing; longer ones take more, and the room is never given back while the screen is open.
        assertEquals(58, SpokenRules.roomPx(wordsPx = 0, tallestPx = 0, reservedPx = 58))
        assertEquals(58, SpokenRules.roomPx(wordsPx = 50, tallestPx = 58, reservedPx = 58))
        assertEquals(100, SpokenRules.roomPx(wordsPx = 100, tallestPx = 58, reservedPx = 58))
        assertEquals(100, SpokenRules.roomPx(wordsPx = 0, tallestPx = 100, reservedPx = 58))     // the message went: nothing moves back
        assertEquals(100, SpokenRules.roomPx(wordsPx = 50, tallestPx = 100, reservedPx = 0))
        assertTrue(SpokenRules.MOST_OF_SCREEN > 0.2f && SpokenRules.MOST_OF_SCREEN <= 0.5f)
        // text: in the main window the line is under the screens (which take the room that is left), not above them;
        // on sign-in and the signing screen it is under the part that scrolls; in a dialog its room is reserved.
        val root = source("ui/RootScreen.kt")
        val screens = root.indexOf("Box(Modifier.weight(1f).fillMaxWidth()) { Graph(api, nav) }")
        assertTrue(screens > 0 && root.indexOf("SpokenLine(Modifier.padding(horizontal = 16.dp), statusLine, screen = entryKey)") > screens)
        val signIn = source("ui/LoginScreen.kt")
        assertTrue(signIn.indexOf("SpokenLine(") > signIn.indexOf("SecondaryButton(\"Start over\")"))
        val signing = source("ui/SignaturesScreen.kt")
        assertTrue(signing.indexOf("SpokenLine(Modifier.padding(horizontal = 16.dp), statusLine, own = true)") > signing.indexOf("SecondaryButton(w.handBack, lang = lang)"))
        assertTrue(source("ui/LockAware.kt").contains("SpokenLine(me = line, reservedLines = DIALOG_STATUS_LINES)"))
        // Words the screen shows by itself (a saved-notice, a reply's row) are not drawn a second time, and take no room.
        assertEquals("Saved.", SpokenRules.drawn("Saved.", emptyList()))
        assertEquals("Saved.", SpokenRules.drawn("Saved.", listOf("Sent.")))
        assertEquals("", SpokenRules.drawn("Saved.", listOf("Sent.", " Saved. ")))
        assertEquals("", SpokenRules.drawn("", listOf("Saved.")))
        // text: the words are shown in full (no line is cut off).
        val aaa = source("ui/Aaa.kt")
        assertFalse(aaa.substring(aaa.indexOf("fun SpokenLine("), aaa.indexOf("fun SpokenVoice(")).contains("maxLines"))
    }

    /* ---------- W2-3: nothing for staff on the screen a signer holds ---------- */

    @Test fun staffMessagesWaitWhileThePhoneIsHandedOverForSigning() {
        assertTrue(PresenceRules.staffHere(started = true, locked = false, handedOver = false))
        assertFalse(PresenceRules.staffHere(started = true, locked = false, handedOver = true))
        assertFalse(PresenceRules.staffHere(started = true, locked = true, handedOver = false))
        assertFalse(PresenceRules.staffHere(started = false, locked = false, handedOver = false))
        // Only the signing screen's own line may hold anything while the phone is handed over, and it only then.
        assertTrue(SpokenRules.lineMayShow(locked = false, here = true, signing = true, ownLine = true))
        assertFalse(SpokenRules.lineMayShow(locked = false, here = true, signing = true, ownLine = false))
        assertFalse(SpokenRules.lineMayShow(locked = false, here = true, signing = false, ownLine = true))
        assertTrue(SpokenRules.lineMayShow(locked = false, here = true, signing = false, ownLine = false))
        assertFalse(SpokenRules.lineMayShow(locked = true, here = true, signing = false, ownLine = false))
        assertFalse(SpokenRules.lineMayShow(locked = false, here = false, signing = false, ownLine = false))

        val signingLine = Any()
        val book = SpokenBook()
        val seen = ArrayList<String>()
        // A save about another client ends while the signer holds the phone: it is not put on the signing screen's line.
        book.add(Said("“Session note: Pat Example”: Saved."))
        book.add(Said("Finished loading documents."))
        var now = book.settle(at(front = signingLine, signing = true), 10_000, seen)
        assertNull(book.onLine); assertEquals(emptyList<String>(), seen); assertEquals(2, book.waiting)
        // The signing screen's own words are said there.
        book.add(Said("Please wait…", wait = true, own = true))
        now = book.settle(at(front = signingLine, signing = true), now + 100, seen)
        assertEquals("Please wait…", book.onLine?.words); assertEquals(signingLine, book.lineOf)
        // Staff unlock the phone: the signing screen's words are for nobody else, and what waited is said once, after a moment.
        val back = now + 5_000
        assertEquals(SpokenRules.BACK_MS, book.step(at(front = screen), back))
        assertNull(book.onLine)
        book.settle(at(front = screen), back, seen)
        assertEquals(listOf("Please wait…", "“Session note: Pat Example”: Saved.", "Finished loading documents."), seen)
        assertEquals(screen, book.lineOf); assertEquals(0, book.waiting)

        // The saved-notice itself waits the same way, and how the signing ended is said first, with it, as one message.
        Flash.forget(); Flash.message = null; Flash.live = false
        Flash.say("“Session note: Pat Example”: Saved.", now = 1_000, here = PresenceRules.staffHere(started = true, locked = false, handedOver = true))
        assertNull(Flash.message); assertEquals(1, Flash.waiting)
        Flash.hold("Consent form was signed in person.")
        assertEquals(2, Flash.waiting)
        assertTrue(Flash.returned(now = 9_000))
        assertEquals("Consent form was signed in person. “Session note: Pat Example”: Saved.", Flash.message)
        Flash.forget(); Flash.message = null; Flash.live = false

        // text: the signing screen's window is known as the signer's before any of its content speaks.
        val host = source("ui/SignaturesScreen.kt")
        assertTrue(host.indexOf("SpokenWindow(statusLine, own = true)") in 1 until host.indexOf("Announce(\"Staff: unlock to continue.\")"))
        // text: the app is told the moment signing starts and ends; the signing screen's line is its own; the screens under it
        // say nothing to a screen reader meanwhile; and a recording's news goes out as a notification, as under the lock.
        assertTrue(source("Api.kt").contains("private set(value) { signingState.value = value; AppFront.handedOver = value != null }"))
        assertTrue(source("ui/Saving.kt").contains("here: Boolean = org.casemanagement.app.AppFront.staffHere"))
        assertTrue(source("ui/RootScreen.kt").contains("else if (handedOver) Modifier.clearAndSetSemantics { }"))
        assertTrue(source("RecordingService.kt").contains("PresenceRules.staffHere(AppFront.started, (application as CmsApp).lock.locked, AppFront.handedOver)"))
    }

    /* ---------- W2-4: how long a message stays ---------- */

    @Test fun aMessageStaysUntilTheNextOneOrUntilThePersonMovesOn() {
        // No fixed time: it is still there an hour later.
        val book = SpokenBook()
        book.add(Said("Question 2 is now question 3."))
        val said = book.settle(at(), 1_000)
        assertEquals("Question 2 is now question 3.", book.onLine?.words)
        assertNull(book.step(at(), said + 3_600_000))
        assertEquals("Question 2 is now question 3.", book.onLine?.words)

        // The next message waits until this one has had time to be read: longer for more words, within limits.
        assertEquals(2_500L, SpokenRules.holdMs("Saved."))
        assertEquals(1_500L + 70L * 29, SpokenRules.holdMs("Question 2 is now question 3."))
        assertTrue(SpokenRules.holdMs("x".repeat(100)) > SpokenRules.holdMs("x".repeat(50)))
        assertEquals(SpokenRules.HOLD_MOST_MS, SpokenRules.holdMs("x".repeat(2_000)))
        assertTrue(SpokenRules.HOLD_LEAST_MS >= 2_000 && SpokenRules.HOLD_MOST_MS <= 20_000)
        val t0 = said + 3_600_000
        book.add(Said("Draft placed in Instructions."))
        // Read for an hour already: the next one takes the line after the short empty moment.
        val seen = ArrayList<String>()
        book.settle(at(), t0, seen)
        assertEquals(listOf("Draft placed in Instructions."), seen)
        // Two close together: the first keeps the line for its reading time, then the second takes it.
        val two = SpokenBook()
        two.add(Said("Guardian consent loaded.")); two.add(Said("3 clients found"))
        assertNull(two.onLine)
        val first = two.step(at(), 0)                       // the window has only just come in front: a moment first
        assertEquals(SpokenRules.BACK_MS, first)
        assertEquals(SpokenRules.holdMs("Guardian consent loaded."), two.step(at(), 600))
        assertEquals("Guardian consent loaded.", two.onLine?.words)
        assertEquals(1_000L, two.step(at(), 600 + SpokenRules.holdMs("Guardian consent loaded.") - 1_000))
        assertEquals("Guardian consent loaded.", two.onLine?.words)
        val due = 600 + SpokenRules.holdMs("Guardian consent loaded.")
        assertEquals(SpokenRules.GAP_MS, two.step(at(), due))                 // empty for a moment between the two
        assertNull(two.onLine)
        assertNull(two.step(at(), due + SpokenRules.GAP_MS))
        assertEquals("3 clients found", two.onLine?.words)

        // A wait gives way at once, and leaves the line when its wait is over, without a word.
        assertTrue(SpokenRules.isWait("Please wait…")); assertTrue(SpokenRules.isWait("Drafting… This can take up to a minute."))
        assertFalse(SpokenRules.isWait("Saved.")); assertFalse(SpokenRules.isWait(null))
        assertEquals(SpokenRules.MIN_SHOWN_MS, SpokenRules.holdMs("Please wait…", wait = true))
        val waits = SpokenBook()
        waits.add(Said("Please wait…", wait = true))
        var now = waits.settle(at(), 0)
        assertEquals("Please wait…", waits.onLine?.words)
        waits.over("Please wait…", now + 2_000)
        assertNull(waits.onLine); assertNull(waits.step(at(), now + 2_001))
        // One that was over before its turn came is never said.
        waits.add(Said("Saved.")); now = waits.settle(at(), now + 3_000)
        waits.add(Said("Loading clients…", wait = true)); waits.over("Loading clients…", now + 10)
        assertNull(waits.step(at(), now + 20)); assertEquals("Saved.", waits.onLine?.words); assertEquals(0, waits.waiting)

        // Another screen: the message goes, unless it was said in this very moment (it was said for the new screen); a wait always goes.
        val moved = SpokenBook()
        moved.add(Said("3 clients found")); now = moved.settle(at(), 0)
        moved.movedOn(now + SpokenRules.MOVED_KEEP_MS - 1); assertEquals("3 clients found", moved.onLine?.words)
        moved.movedOn(now + SpokenRules.MOVED_KEEP_MS); assertNull(moved.onLine)
        moved.add(Said("Loading notes…", wait = true)); now = moved.settle(at(), now + 5_000)
        moved.movedOn(now + 10); assertNull(moved.onLine)

        // Words that stay elsewhere on the screen are let go by the line once they have had time to be read aloud.
        assertEquals(4_000L, SpokenRules.readMs("Saved."))
        assertTrue(SpokenRules.readMs("x".repeat(400)) >= 30_000L); assertEquals(60_000L, SpokenRules.readMs("x".repeat(5_000)))
        // The same words waiting twice are one message.
        val same = SpokenBook()
        same.add(Said("Saved.")); same.add(Said("Saved.")); assertEquals(1, same.waiting)
        // text: the fixed twelve seconds are gone, and the callers that wait say when the wait is over.
        val aaa = source("ui/Aaa.kt")
        assertFalse(aaa.contains("val KEEP_MS")); assertFalse(aaa.contains("12_000"))
        assertTrue(source("ui/Common.kt").contains("try { kotlinx.coroutines.awaitCancellation() } finally { Spoken.over(busyText) }"))
        assertTrue(source("ui/Common.kt").contains("onDispose { if (whileTrue) Spoken.over(message) }"))
        assertTrue(source("ui/Loader.kt").contains("if (waitSaid[0]) Spoken.over(LoadWords.wait(what))"))
        assertTrue(source("ui/RootScreen.kt").contains("Spoken.movedOn()"))
    }

    /* ---------- W2-5: one result, one stop ---------- */

    @Test fun oneResultIsOneStopInTheThreePlacesNamed() {
        // text: "I didn't hear anything" and a reply read by the screen reader are not a second stop while the line says them;
        // the confirmation above an Administration heading that carries it in its description is not a stop of its own.
        val voice = source("ui/VoiceScreen.kt")
        assertTrue(voice.contains("modifier = Modifier.oneStopWith(it))"))
        assertTrue(voice.contains("Box(Modifier.oneStopWith(if (saidNow) t.text else null)) { ListRow(listOf(VoiceRules.rowText(t.role, t.text))) }"))
        val admin = source("ui/AdminScreens.kt")
        val heading = admin.substring(admin.indexOf("private fun AdminHeading("), admin.indexOf("private fun AdminTable("))
        assertTrue(heading.contains("Modifier.fillMaxWidth().padding(vertical = 6.dp).clearAndSetSemantics { }"))
        assertTrue(heading.contains("contentDescription = \"\$notice \${h.text}\""))
        // The rule both use: the copy is silent only while the line holds the very same words.
        assertTrue(SpokenRules.alsoOnLine("I didn't hear anything.", onLine = "I didn't hear anything."))
        assertFalse(SpokenRules.alsoOnLine("I didn't hear anything.", onLine = ""))
        assertFalse(SpokenRules.alsoOnLine(null, onLine = "I didn't hear anything."))
    }

    /* ---------- W2-6: the ten-minute warning stays ---------- */

    @Test fun theLimitIsOnThePanelAndTheBarUntilTheRecordingEnds() {
        val max = RecordingRules.MAX_SECONDS
        assertNull(RecordingRules.limitNote(0)); assertNull(RecordingRules.limitNote(max - 601))
        val ten = RecordingRules.limitNote(max - 600)!!
        assertEquals("It stops by itself at 6 hours: about 10 minutes of recording are left. " + RecordingRules.RECORD_MORE, ten)
        assertTrue(RecordingRules.limitNote(max - 301)!!.contains("about 6 minutes of recording are left"))
        assertTrue(RecordingRules.limitNote(max - 60)!!.contains("about 1 minute of recording is left"))
        assertTrue(RecordingRules.limitNote(max - 1)!!.contains("about 1 minute of recording is left"))
        // There for every second of the last ten minutes: it does not go after a few seconds.
        for (s in max - 600 until max) assertTrue(RecordingRules.limitNote(s) != null)
        assertNull(RecordingRules.limitNote(max))
        // Part of the line that says the time (one stop), seen and read, paused or not; and on the bar of every other screen.
        assertEquals("Recording, 5 hours 50 minutes. $ten", RecordingRules.elapsedLabel(max - 600, false))
        assertTrue(RecordingRules.elapsedLabel(max - 600, true).startsWith("Recording paused, 5 hours 50 minutes. It stops by itself"))
        assertEquals("Recording, 12 minutes", RecordingRules.elapsedLabel(720, false))
        assertEquals("A session is being recorded.", RecordingRules.barText(false, 720))
        assertEquals("A session recording is paused.", RecordingRules.barText(true, 720))
        assertEquals("A session is being recorded. $ten", RecordingRules.barText(false, max - 600))
        assertEquals(RecordingRules.LIMIT_SOON + " " + RecordingRules.RECORD_MORE, SessionRecorder.LIMIT_WARNING)
        val panel = source("ui/RecordingScreens.kt")
        assertTrue(panel.contains("RecordingRules.clock(seconds) + (limit?.let { \". \$it\" } ?: \"\")"))
        assertTrue(panel.contains("Text(RecordingRules.barText(SessionRecorder.paused, SessionRecorder.seconds))"))
    }

    /* ---------- W2-7: the app's own sentences are not in the rough text ---------- */

    @Test fun whatTheScreenReaderSaidAboutTheRecordingIsTakenOutOfTheTranscript() {
        fun clean(t: String) = RecordingRules.removingOwnPhrases(t)
        assertEquals("We began. Then we stopped.", clean("We began. Recording paused. Choose Resume to go on. Then we stopped."))
        assertEquals("We began. Then we went on.", clean("We began. Recording again. Then we went on."))
        assertEquals("we began then we went on", clean("we began recording again then we went on"))
        // The sentence said when the spoken notice could not be played, as the phone may write it down: no capitals, no punctuation.
        assertEquals("Hello Pat.", clean(RecordingRules.NOTICE_NOT_SPOKEN + " Hello Pat."))
        assertEquals("hello pat", clean("the spoken notice was not played say it to the client yourself now this session is being recorded for case notes the recording has started hello pat"))
        // Only part of it was heard: its fixed sentences still go.
        assertEquals("hello pat", clean("the spoken notice was not played hello pat the recording has started"))
        // The ten-minute warning, with its numbers as figures or as words.
        assertEquals("And then the cane.", clean("And then " + SessionRecorder.LIMIT_WARNING + " the cane."))
        assertEquals("and then the cane", clean("and then this recording stops in ten minutes at six hours the longest one recording can be to record more of this session save this note then record again in a new note the cane"))
        assertEquals("and then the cane", clean("and then this recording stops in 10 minutes at 6 hours, the longest one recording can be the cane"))
        assertEquals("Start.", clean("Recording started. Start."))
        // The notice itself, said by the phone's voice or by the staff member, stays: it documents itself.
        assertEquals(RecordingRules.SPOKEN_NOTICE + " Hello Pat.", clean(RecordingRules.SPOKEN_NOTICE + " Hello Pat."))
        // Ordinary speech is left alone, also where it shares a word with the app's sentences.
        val talk = "Today we worked on recording a voice memo, and Pat paused to ask about the notice."
        assertEquals(talk, clean(talk))
        assertEquals("Prerecording again is fine.", clean("Prerecording again is fine."))
        assertTrue(RecordingRules.OWN_PHRASES.containsAll(listOf(RecordingRules.RESUMED, RecordingRules.NOTICE_NOT_SPOKEN, SessionRecorder.LIMIT_WARNING, RecordingRules.PAUSED, RecordingRules.STARTED)))
        assertEquals(RecordingRules.RESUMED, SessionRecorder.RESUMED)
    }

    /* ---------- W2-8: said while a question is in front, or as a window opens or closes ---------- */

    @Test fun aMessageSaidBehindAQuestionOrAsAWindowChangesIsHeldAndSaidOnce() {
        // A question with no line of its own is in front ("Discard what you typed?"): the recording pauses meanwhile.
        val book = SpokenBook()
        val seen = ArrayList<String>()
        var now = book.settle(at(), 0, seen)
        book.add(Said(RecordingRules.INTERRUPTED))
        now = book.settle(at(question = true), now + 1_000, seen)
        assertNull(book.onLine); assertEquals(1, book.waiting)
        // Answered: said once, a moment after, in the window in front.
        assertEquals(SpokenRules.BACK_MS, book.step(at(), now + 4_000))
        book.settle(at(), now + 4_000, seen)
        assertEquals(listOf(RecordingRules.INTERRUPTED), seen); assertEquals(screen, book.lineOf)

        // A message that was on the line when the question opened had been heard: it is not said a second time.
        now = book.settle(at(question = true), now + 60_000, seen)
        assertNull(book.onLine)
        book.settle(at(), now + 5_000, seen)
        assertEquals(1, seen.size)

        // Put on the screen's line in the instant a dialog opens over it: not heard there, so it is said in the dialog.
        val opens = SpokenBook(); val heard = ArrayList<String>()
        opens.add(Said("Due date: that is not a date the app can read."))
        now = opens.settle(at(front = screen), 0, heard)
        assertEquals(screen, opens.lineOf)
        now = opens.settle(at(front = dialog), now + SpokenRules.HEARD_MS - 1, heard)
        assertEquals(dialog, opens.lineOf)
        assertEquals(listOf("Due date: that is not a date the app can read.", "Due date: that is not a date the app can read."), heard)
        // And one put on a dialog's line as the dialog closes is said on the screen under it; one heard there for a second is not.
        now = opens.settle(at(front = screen), now + 200, heard)
        assertEquals(3, heard.size); assertEquals(screen, opens.lineOf)
        now = opens.settle(at(front = dialog), now + SpokenRules.HEARD_MS, heard)
        assertNull(opens.onLine); assertEquals(3, heard.size)

        // No window with a line is in front at all: held, then said.
        val none = SpokenBook(); val later = ArrayList<String>()
        none.add(Said("Recording again."))
        none.settle(at(front = null), 0, later); assertNull(none.onLine)
        none.settle(at(front = screen), 2_000, later); assertEquals(listOf("Recording again."), later)

        // Locked or away (as before): held; back, each message once, the newest few.
        val away = SpokenBook(); val back = ArrayList<String>()
        listOf("a", "b", "a", "c", "d").forEach { away.add(Said(it)) }
        away.settle(at(here = false), 0, back); assertNull(away.onLine)
        away.settle(at(), 50_000, back)
        assertEquals(listOf("b", "c", "d"), back)

        // text: the two bare questions are marked as such.
        assertTrue(source("ui/LockAware.kt").contains("SpokenQuestion()"))
        assertTrue(source("ui/RootScreen.kt").contains("SpokenQuestion()"))
    }
}
