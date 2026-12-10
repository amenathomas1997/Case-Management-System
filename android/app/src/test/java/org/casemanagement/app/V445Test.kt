package org.casemanagement.app

import org.casemanagement.app.ui.BUSY_ANNOUNCE_AFTER_MS
import org.casemanagement.app.ui.DISCARD_ENTRY_TEXT
import org.casemanagement.app.ui.FOCUS_RING_INNER_DP
import org.casemanagement.app.ui.FOCUS_RING_OUTER_DP
import org.casemanagement.app.ui.PAGE_MAX_WIDTH_DP
import org.casemanagement.app.ui.SELECTED_TAB_BAR_DP
import org.casemanagement.app.ui.SLOW_LOAD_MS
import org.casemanagement.app.ui.STILL_SAVING_TITLE
import org.casemanagement.app.ui.WHEN_FORMAT
import org.casemanagement.app.ui.atAddChildLabel
import org.casemanagement.app.ui.atAddLabel
import org.casemanagement.app.ui.atEditLabel
import org.casemanagement.app.ui.atEditTitle
import org.casemanagement.app.ui.closeReferralText
import org.casemanagement.app.ui.closeReferralTitle
import org.casemanagement.app.ui.conversationTitle
import org.casemanagement.app.ui.discardEntryTitle
import org.casemanagement.app.ui.discardTitle
import org.casemanagement.app.ui.openConversationLabel
import org.casemanagement.app.ui.removeKeptTitle
import org.casemanagement.app.ui.removePreparedTitle
import org.casemanagement.app.ui.shouldSpeakAloud
import org.casemanagement.app.ui.textTooTitle
import org.casemanagement.app.ui.undoLabel
import org.casemanagement.app.ui.whenText
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import java.io.File
import kotlin.math.pow

/** 4.45.0: the WCAG 2.2 AAA pass (findings AN1 to AN20 of the 12-08 audit). */
class V445Test {
    private val ui = File("src/main/java/org/casemanagement/app/ui")
    private fun source(name: String) = File(ui, name).readText()
    private fun uiFiles() = ui.listFiles { f -> f.name.endsWith(".kt") }!!.toList()

    /* ---------- Colour (AN2, AN5, AN16): worked out from Theme.kt itself ---------- */

    private fun scheme(name: String): Map<String, Int> {
        val block = Regex("private val $name = \\w+ColorScheme\\((.*?)\\n\\)", RegexOption.DOT_MATCHES_ALL).find(source("Theme.kt"))!!.groupValues[1]
        return Regex("(\\w+) = Color(?:\\(0xFF([0-9A-Fa-f]{6})\\)|\\.White)").findAll(block)
            .associate { it.groupValues[1] to (it.groupValues[2].ifEmpty { "FFFFFF" }.toInt(16)) }
    }
    private fun channel(v: Int): Double = (v / 255.0).let { if (it <= 0.03928) it / 12.92 else ((it + 0.055) / 1.055).pow(2.4) }
    private fun luminance(c: Int) = 0.2126 * channel(c shr 16 and 255) + 0.7152 * channel(c shr 8 and 255) + 0.0722 * channel(c and 255)
    private fun ratio(a: Int, b: Int): Double { val x = luminance(a); val y = luminance(b); return (maxOf(x, y) + 0.05) / (minOf(x, y) + 0.05) }
    /** [fg] at [alpha] over [bg] (the tinted box behind an error). */
    private fun over(fg: Int, bg: Int, alpha: Double): Int = listOf(16, 8, 0).fold(0) { acc, s ->
        acc or (Math.round(alpha * (fg shr s and 255) + (1 - alpha) * (bg shr s and 255)).toInt() shl s)
    }
    private val backgrounds = listOf("surface", "background", "surfaceContainerLowest", "surfaceContainerLow", "surfaceContainer", "surfaceContainerHigh", "surfaceContainerHighest")

    @Test fun everyTextColourIsSevenToOneOnEveryBackground() {
        for (name in listOf("Light", "Dark")) {
            val c = scheme(name)
            for (bg in backgrounds) {
                val b = c[bg] ?: error("$name sets no $bg (it would fall back to Material's default)")
                for (fg in listOf("onSurface", "onSurfaceVariant", "primary", "error")) {
                    assertTrue("$name $fg on $bg is ${ratio(c[fg]!!, b)}", ratio(c[fg]!!, b) >= 7.0)
                }
                // ErrorText: the error colour on its own 8% tint over the background (a page or a dialog).
                val tint = over(c["error"]!!, b, 0.08)
                assertTrue("$name error text on its tint over $bg is ${ratio(c["error"]!!, tint)}", ratio(c["error"]!!, tint) >= 7.0)
            }
            assertTrue(ratio(c["onPrimary"]!!, c["primary"]!!) >= 7.0)
            assertTrue(ratio(c["onError"]!!, c["error"]!!) >= 7.0)
            assertTrue(ratio(c["onPrimaryContainer"]!!, c["primaryContainer"]!!) >= 7.0)
            assertTrue(ratio(c["onSecondary"]!!, c["secondary"]!!) >= 7.0)
        }
        assertTrue(source("Common.kt").contains("MaterialTheme.colorScheme.error.copy(alpha = 0.08f)"))
        assertEquals(0x7F1D1D, scheme("Light")["error"])
    }

    @Test fun focusRingAndSelectedTabStandOutThreeToOne() {
        for (name in listOf("Light", "Dark")) {
            val c = scheme(name)
            // The outer ring (primary) against every background, the inner ring (surface) against a filled button.
            for (bg in backgrounds) assertTrue("$name ring on $bg", ratio(c["primary"]!!, c[bg]!!) >= 3.0)
            assertTrue(ratio(c["surface"]!!, c["primary"]!!) >= 3.0)
            // The selected tab's bar against the tab bar.
            assertTrue(ratio(c["primary"]!!, c["surfaceContainer"]!!) >= 3.0)
            // Field borders are still 3:1 on a page and in a dialog.
            assertTrue(ratio(c["outline"]!!, c["surface"]!!) >= 3.0)
            assertTrue(ratio(c["outline"]!!, c["surfaceContainerHigh"]!!) >= 3.0)
        }
        assertTrue(FOCUS_RING_OUTER_DP >= 2 && FOCUS_RING_INNER_DP >= 2)
        assertTrue(SELECTED_TAB_BAR_DP >= 3)
        val aaa = source("Aaa.kt")
        assertTrue(aaa.contains("InputMode.Keyboard"))
        // Every shared control carries the ring.
        val common = source("Common.kt")
        assertTrue(Regex("\\.focusRing(Row)?\\(").findAll(common).count() >= 6)
        // A row of text (a tick box) has its ring beside the words, not over them; a tab keeps it inside its own edges.
        assertTrue(source("ClientEditScreen.kt").contains(".focusRingRow().toggleable("))
        val root = source("RootScreen.kt")
        assertTrue(root.contains(".focusRing(inside = true)\n") && root.contains("drawRect(marker"))
    }

    @Test fun everyTextButtonIsTheAppsOwn() {
        // As with AlertDialog: no screen imports Material's, so every dialog button has the focus ring.
        uiFiles().filter { it.name != "Aaa.kt" }.forEach { f ->
            assertFalse(f.name, f.readText().contains("material3.TextButton"))
        }
    }

    /* ---------- Nothing typed is lost silently (AN1, AN3, AN11) ---------- */

    @Test fun discardingAnOfflineEntryOrAKeptSignatureAsksFirst() {
        assertEquals("Discard “Case note: Jordan Example”?", discardEntryTitle("Case note: Jordan Example"))
        assertTrue(DISCARD_ENTRY_TEXT.contains("cannot be brought back"))
        val more = source("MoreScreen.kt")
        assertTrue(more.contains("Confirm(discardEntryTitle(label), DISCARD_ENTRY_TEXT, \"Discard\""))
        // 4.45.0 (parity): an entry is shown in full on the screen itself, so its Discard button (which names it) asks from there.
        assertTrue(more.contains("SecondaryButton(discardEntryLabel(label)) { confirmDiscard = item }"))
        // The one call that discards is inside the confirmation.
        assertEquals(1, Regex("api\\.discardQueued\\(").findAll(more).count())
        assertTrue(more.indexOf("api.discardQueued(") > more.indexOf("Confirm(discardEntryTitle"))

        assertEquals("Remove “Loan agreement” from this phone?", removePreparedTitle("Loan agreement"))
        assertEquals("Remove the signature on “Loan agreement” from this phone?", removeKeptTitle("Loan agreement"))
        val sig = source("SignaturesScreen.kt")
        // Two places remove a prepared document: this question, and Withdraw (which already asked).
        assertEquals(2, Regex("api\\.removePrepared\\(").findAll(sig).count())
        assertEquals(1, Regex("api\\.discardKeptSignature\\(").findAll(sig).count())
        assertTrue(sig.indexOf("api.removePrepared(") > sig.indexOf("Confirm(removePreparedTitle("))
        assertTrue(sig.indexOf("api.discardKeptSignature(") > sig.indexOf("Confirm(removeKeptTitle("))
    }

    @Test fun aDialogOrFormWithSomethingTypedAsksBeforeDiscarding() {
        assertEquals("Discard what you typed?", discardTitle(null))
        assertEquals("Discard this case note?", discardTitle("this case note"))
        val lock = source("LockAware.kt")
        assertTrue(lock.contains("if (edits.dirty) askDiscard = true else onDismissRequest()"))
        assertTrue(lock.contains("LocalFormEdits provides edits"))
        assertTrue(source("ProgramsScreens.kt").contains("discardWhat = \"what you typed in “\$title”\", busy = busy"))
        // Typing in a field, choosing from a list and ticking a box each mark the form as changed.
        val common = source("Common.kt")
        assertTrue(common.contains("onValueChange = { edits?.dirty = true; onChange(it) }"))
        assertTrue(common.contains("if (v != value) edits?.dirty = true"))
        assertTrue(source("ClientEditScreen.kt").contains("onValueChange = { edits?.dirty = true; onChange(it) }"))
        // The form screens the audit named, each in FormScreen.
        val root = source("RootScreen.kt")
        listOf("AddNoteScreen(", "LogHoursScreen(", "ClientEditScreen(", "TrackEditScreen(", "NewSessionScreen(", "EvalReportScreen(", "AtEditScreen(", "KnowledgeEditScreen(").forEach { screen ->
            Regex(Regex.escape(screen)).findAll(root).forEach { m ->
                val line = root.lastIndexOf('\n', m.range.first).let { root.substring(it + 1, m.range.first) }
                assertTrue("$screen is not in FormScreen", line.contains("FormScreen(\""))
            }
        }
        assertEquals(4, Regex("FormScreen\\(\"[^\"]+\"\\) \\{ AddNoteScreen\\(").findAll(root).count())
    }

    @Test fun stillSavingAsksInADialogThatStays() {
        assertEquals("Still saving. Leave anyway?", STILL_SAVING_TITLE)
        val saving = source("Saving.kt")
        assertTrue(saving.contains("Confirm(STILL_SAVING_TITLE, STILL_SAVING_TEXT, \"Leave\""))
        assertTrue(saving.contains("no = \"Stay\""))
        // No message anywhere that goes away by itself.
        uiFiles().forEach { f -> assertFalse(f.name, f.readText().contains("Toast.")) }
        assertEquals("Undo, for 15 minutes: mark the 3 alerts just marked read as unread again", undoLabel(3))
    }

    /* ---------- Seen and heard (AN4, AN6, AN7, AN8, AN14, AN17, AN18, AN20) ---------- */

    @Test fun confirmationsAndErrorsAreBroughtIntoView() {
        val common = source("Common.kt")
        val notice = common.substring(common.indexOf("fun NoticeText("), common.indexOf("fun Announce("))
        assertTrue(notice.contains("bring.bringIntoView()") && notice.contains(".bringIntoViewRequester(bring)"))
        // Focus does not move, so it is still read once.
        assertFalse(notice.contains("requestFocus"))
        val error = common.substring(common.indexOf("fun ErrorText("), common.indexOf("fun NoticeText("))
        // The owner's rule: the error summary takes focus for everyone (a keyboard user is moved to it too).
        assertTrue(error.contains("bring.bringIntoView()") && error.contains("focus.requestFocus(); ScreenFocus.claim()"))
        assertFalse(error.contains("rememberScreenReaderOn"))
    }

    @Test fun titleAndErrorSummaryTakeFocusOnlyForAScreenReader() {
        val root = source("RootScreen.kt")
        assertFalse(root.contains(".focusable()"))
        assertEquals(3, Regex("\\.focusRing\\(\\)\\.focusable\\(reader\\)").findAll(root).count())
        // The screen title takes focus for a screen reader only; the error summary for everyone.
        assertTrue(source("Common.kt").contains("it.focusRequester(focus).focusRing().focusable() else it"))
        assertTrue(source("Aaa.kt").contains("addTouchExplorationStateChangeListener"))
    }

    @Test fun voiceAssistantCanBeStoppedAndTurnedOff() {
        assertTrue(shouldSpeakAloud(wanted = true, screenReader = false))
        assertFalse(shouldSpeakAloud(wanted = true, screenReader = true))
        assertFalse(shouldSpeakAloud(wanted = false, screenReader = false))
        val voice = source("VoiceScreen.kt")
        // 4.45.0 (parity): one Stop for listening, working and speaking, there whenever the assistant is not idle.
        assertTrue(voice.contains("if (c.phase != VoicePhase.Idle) SecondaryButton(VoiceRules.STOP_LABEL) { c.stopTapped() }"))
        assertTrue(voice.contains("Tick(SPEAK_ALOUD_LABEL, speakAloud, onChange = onSpeakAloud)"))
        // Asked at each reply, not once when the screen opened.
        assertTrue(voice.contains("VoiceRules.replyRoute(speakAloud, screenReaderOn(app), viaReader)"))
        assertTrue(voice.contains("PrimaryButton(\"Send\", busy = busy, busyText = VOICE_WORKING, announceBusy = true"))
        // The audit's parity note is not a reason to record on Android: that is the owner's decision.
        assertFalse(voice.contains("MediaRecorder") || voice.contains("AudioRecord"))
    }

    @Test fun waitsAreSaidOnceAndInOnePlace() {
        assertTrue(BUSY_ANNOUNCE_AFTER_MS in 1000L..3000L)
        assertEquals(2000L, SLOW_LOAD_MS)
        assertTrue(source("Loader.kt").contains("Announce(if (slowLoads > 0) \"Finished loading \$what.\" else null, key = slowLoads)"))
        // One place speaks to TalkBack (Aaa.kt, the status line), and the deprecated call is gone from the whole app.
        File("src/main/java").walkTopDown().filter { it.isFile && it.name.endsWith(".kt") }.forEach { f ->
            assertFalse(f.name, f.readText().contains("announceForAccessibility("))
        }
        assertTrue(source("Aaa.kt").contains("fun announce(view: View?, message: String?, wait: Boolean = SpokenRules.isWait(message)) = Spoken.say(message, view, wait)"))
    }

    @Test fun labelsAreNotCutAndDatesAreNotAbbreviated() {
        val common = source("Common.kt")
        assertTrue(common.contains("onTextLayout = { if (it.hasVisualOverflow) cut = true }"))
        assertTrue(common.contains("if (cut || (largeFont && shownLabel.length > 20)) Text("))
        assertEquals("EEEE, MMMM d, h:mm a", WHEN_FORMAT)
        assertEquals("Tuesday, October 20, 2:30 PM", whenText("2026-10-20 14:30:00"))
        assertEquals(640, PAGE_MAX_WIDTH_DP)
        val theme = source("Theme.kt")
        assertTrue(theme.contains("bodyMedium = t.bodyMedium.copy(lineHeight = 21.sp)"))   // 14sp text
        assertTrue(theme.contains("bodySmall = t.bodySmall.copy(lineHeight = 18.sp)"))     // 12sp text
        assertTrue(theme.contains("labelMedium = t.labelMedium.copy(lineHeight = 18.sp)")) // 12sp text
        // Tab labels are never broken inside a word.
        assertTrue(source("RootScreen.kt").contains("softWrap = false, maxLines = 1"))
    }

    @Test fun fieldsStayReadableWhileTheAiDrafts() {
        assertTrue(source("Common.kt").contains("readOnly = readOnly"))
        listOf("ProcurementScreens.kt", "V437Screens.kt", "V438Screens.kt").forEach { name ->
            source(name).lines().filter { it.contains("Field(") || it.trimStart().startsWith("required = true, error = fieldError") }.forEach { line ->
                assertFalse("$name: $line", Regex("enabled = !\\(?(drafting|aiBusy|busy)").containsMatchIn(line))
            }
        }
        assertEquals(4, Regex("readOnly = (drafting|aiBusy)").findAll(source("V437Screens.kt")).count())
    }

    /* ---------- Names and questions (AN10, AN12, AN13) ---------- */

    @Test fun titlesAndButtonsNameTheirItem() {
        assertEquals("Conversation with Jordan Example", conversationTitle("Jordan Example"))
        assertEquals("Add a record to Repairs", atAddLabel("Repairs"))
        assertEquals("Add a record", atAddLabel(null))
        assertEquals("Edit “Braille display repair”", atEditLabel("Braille display repair"))
        assertEquals("Add a device tried", atAddChildLabel("trial_option"))
        assertEquals("Add an outcome", atAddChildLabel("outcome"))
        assertEquals("Assign it to a client", atAddChildLabel("learning"))
        assertEquals("Add a seat", atAddChildLabel("seat"))
        assertEquals("Edit: Braille display repair", atEditTitle(true, "Braille display repair", "Repairs"))
        assertEquals("Add to Repairs", atEditTitle(false, null, "Repairs"))
        assertEquals("Add an AT service", atEditTitle(false, null, null))
        val at = source("AtServicesScreen.kt")
        assertFalse(at.contains("\"Add one\"") || at.contains("SecondaryButton(\"Edit\")"))
        assertTrue(source("V438Screens.kt").contains("SecondaryButton(\"Dismiss this authorization\""))
        assertTrue(source("RootScreen.kt").contains("ScreenTitles.byEntry[entryKey]"))
        listOf("ClientsScreen.kt", "TasksScreen.kt", "TrackScreen.kt", "ProgramsScreens.kt", "ReferralScreen.kt", "EquipmentScreen.kt", "ProcurementScreens.kt", "AtServicesScreen.kt")
            .forEach { assertTrue(it, source(it).contains("ScreenTitle(")) }
    }

    @Test fun choosingAClientOnlyChoosesAndSendsThatCannotBeUnsentAsk() {
        assertEquals("Open the conversation with Jordan Example", openConversationLabel("Jordan Example"))
        val tasks = source("TasksScreen.kt")
        assertTrue(tasks.contains("{ id -> startWith = id }"))
        assertTrue(tasks.contains("SecondaryButton(openConversationLabel(who)) { nav.navigate(\"thread/\$startWith\") }"))
        assertEquals("Send this as a text message to Jordan Example too?", textTooTitle("Jordan Example"))
        assertTrue(tasks.contains("if (byText && channel == \"client\" && r.textBlocked == null && !textConfirmed) { askText = true; return@send }"))
        assertEquals("Close the referral for Jordan Example?", closeReferralTitle("Jordan Example"))
        assertTrue(closeReferralText("Duplicate").startsWith("Reason: Duplicate. "))
        assertTrue(source("ReferralScreen.kt").contains("ask = Triple(closeReferralTitle(ref.optString(\"client_name\")), closeReferralText(closeReason))"))
        val more = source("MoreScreen.kt")
        assertTrue(more.contains("PrimaryButton(\"Turn off the authenticator app\", busy = busy) { confirmTotpOff = true }"))
        assertTrue(more.contains("Confirm(TOTP_OFF_TITLE, TOTP_OFF_TEXT, \"Turn it off\""))
    }
}
