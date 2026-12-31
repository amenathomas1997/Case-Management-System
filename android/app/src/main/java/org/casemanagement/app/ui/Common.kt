package org.casemanagement.app.ui

import androidx.compose.foundation.ExperimentalFoundationApi
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.layout.wrapContentWidth
import androidx.compose.foundation.relocation.BringIntoViewRequester
import androidx.compose.foundation.relocation.bringIntoViewRequester
import androidx.compose.foundation.focusable
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.text.style.TextOverflow
import kotlinx.coroutines.delay
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.selection.selectable
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Button
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.RadioButton
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalView
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.error
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.text
import androidx.compose.ui.text.AnnotatedString
import androidx.compose.ui.text.SpanStyle
import androidx.compose.ui.text.intl.LocaleList
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.unit.dp
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale

/*
 * Shared pieces, written for TalkBack as the iPhone app is for VoiceOver: headings are headings,
 * a hint is part of its field's label (no extra line to swipe past), each list row is one stop
 * that reads as one sentence, and errors and confirmations are read out once as they appear.
 */

@Composable
fun Heading(text: String, modifier: Modifier = Modifier, large: Boolean = false) {
    Text(
        text,
        style = if (large) MaterialTheme.typography.headlineSmall else MaterialTheme.typography.titleMedium,
        fontWeight = FontWeight.SemiBold,
        modifier = modifier.padding(top = 12.dp, bottom = 4.dp).semantics { heading() },
    )
}

/**
 * [text] marked as written in [lang] (a language code such as "es"), so TalkBack reads it with that
 * language's voice (WCAG 3.1.2); plain text when [lang] is empty.
 */
fun inLanguage(text: String, lang: String?): AnnotatedString =
    if (lang.isNullOrBlank()) AnnotatedString(text)
    else AnnotatedString(text, listOf(AnnotatedString.Range(SpanStyle(localeList = LocaleList(lang)), 0, text.length)))

/**
 * 4.45.0 (3.1.2): the text typed in a field, marked as written in [lang]: what is typed is not
 * changed, only described, so the field's text reaches a screen reader with its language.
 */
data class InLanguage(val lang: String) : androidx.compose.ui.text.input.VisualTransformation {
    override fun filter(text: AnnotatedString): androidx.compose.ui.text.input.TransformedText =
        androidx.compose.ui.text.input.TransformedText(inLanguage(text.text, lang), androidx.compose.ui.text.input.OffsetMapping.Identity)
}

/**
 * An error. 4.30.0: it takes focus when it appears (owner rule 3), for everyone (TalkBack, a keyboard,
 * Switch Access), and it scrolls into view, read once from there (no live region as well, which would read it twice).
 * [focusKey] changes when the same message should take focus again (Save pressed a second time).
 * [takeFocus] = false for a status line that must not move the person (a sync notice): read once
 * as a polite live region instead. [lang]: see [inLanguage].
 */
@OptIn(ExperimentalFoundationApi::class)
@Composable
fun ErrorText(message: String?, lang: String? = null, takeFocus: Boolean = true, focusKey: Any? = null) {
    if (message.isNullOrBlank()) return
    val focus = remember { FocusRequester() }
    val pressKey = focusKey ?: LocalSavePresses.current
    // 4.45.0 (owner rule 3): the summary takes focus for everyone, a keyboard or Switch Access user
    // included (focus lands on it, with the focus ring), and it is scrolled into view.
    val bring = remember { BringIntoViewRequester() }
    if (takeFocus) LaunchedEffect(message, pressKey) {
        // A moment for the pressed button's own feedback, then the summary.
        delay(150)
        try {
            bring.bringIntoView()
            focus.requestFocus(); ScreenFocus.claim()
        } catch (e: IllegalStateException) { /* not placed yet */ }
    }
    val spoken = Modifier.padding(12.dp)
        .let { if (takeFocus) it.focusRequester(focus).focusRing().focusable() else it }
    Surface(color = MaterialTheme.colorScheme.error.copy(alpha = 0.08f), modifier = Modifier.fillMaxWidth().padding(vertical = 6.dp).bringIntoViewRequester(bring)) {
        if (lang.isNullOrBlank()) Text(
            message,
            color = MaterialTheme.colorScheme.error,
            modifier = spoken.semantics { if (!takeFocus) liveRegion = LiveRegionMode.Polite; contentDescription = "Error: $message" },
        ) else Text(
            inLanguage(message, lang),
            color = MaterialTheme.colorScheme.error,
            // Read as text (a description would lose the language); "Error" is the same word in Spanish.
            modifier = spoken.clearAndSetSemantics { if (!takeFocus) liveRegion = LiveRegionMode.Polite; text = inLanguage("Error: $message", lang) },
        )
    }
}

/**
 * A confirmation, read out once when it appears. [lang]: see [inLanguage].
 * 4.45.0: a confirmation that appears or changes after the screen opened (something was just
 * pressed, often far below it) is scrolled into view, so it is seen as well as heard. Focus does
 * not move, so TalkBack still reads it once. One already there when the screen opened stays put.
 */
@OptIn(ExperimentalFoundationApi::class)
@Composable
fun NoticeText(message: String?, lang: String? = null) {
    val bring = remember { BringIntoViewRequester() }
    val atOpen = remember { message }
    val changed = remember { booleanArrayOf(false) }
    LaunchedEffect(message) {
        if (message != atOpen) changed[0] = true
        if (changed[0] && !message.isNullOrBlank()) {
            delay(100)
            try { bring.bringIntoView() } catch (e: IllegalStateException) { /* not placed yet */ }
        }
    }
    if (message.isNullOrBlank()) return
    Surface(color = MaterialTheme.colorScheme.primaryContainer, modifier = Modifier.fillMaxWidth().padding(vertical = 6.dp).bringIntoViewRequester(bring)) {
        Text(inLanguage(message, lang), color = MaterialTheme.colorScheme.onPrimaryContainer, modifier = Modifier.padding(12.dp).semantics { liveRegion = LiveRegionMode.Polite })
    }
}

/**
 * Says something through the window's status line, without moving the person (a screen that moved on, a list that loaded).
 * 4.45.0 (W2-4): a message stays on the line until the next one or until the person moves on. [wait]: a wait
 * ("Drafting…"): it gives way to the next message at once. [whileTrue]: the words are true only while this
 * says them (a wait; the count of a search): they leave the line when it stops saying them or its screen goes.
 */
@Composable
fun Announce(message: String?, key: Any? = message, wait: Boolean = SpokenRules.isWait(message), whileTrue: Boolean = wait) {
    val view = LocalView.current
    androidx.compose.runtime.DisposableEffect(key) {
        announce(view, message, wait)
        onDispose { if (whileTrue) Spoken.over(message) }
    }
}

@Composable
fun Loading(what: String) {
    Row(Modifier.fillMaxWidth().padding(24.dp).semantics(mergeDescendants = true) {}, horizontalArrangement = Arrangement.Center, verticalAlignment = Alignment.CenterVertically) {
        CircularProgressIndicator(Modifier.padding(end = 12.dp))
        Text("Loading $what…")
    }
}

const val PAGE_MAX_WIDTH_DP = 640

/** A scrolling page with the usual margins. */
@Composable
fun Page(content: @Composable ColumnScope.() -> Unit) {
    // 4.45.0 (1.4.8): on a tablet or an unfolded phone the page is kept to a readable width, in the middle.
    Column(Modifier.fillMaxWidth().wrapContentWidth(Alignment.CenterHorizontally).widthIn(max = PAGE_MAX_WIDTH_DP.dp).fillMaxWidth()
        .verticalScroll(rememberScrollState()).padding(horizontal = 16.dp, vertical = 8.dp), content = content)
}

/**
 * One row of a list: one stop for TalkBack, read as [spoken] (or its lines joined), and a
 * double tap opens it.
 */
@Composable
fun ListRow(lines: List<String>, spoken: String? = null, action: String? = null, state: String? = null, modifier: Modifier = Modifier, onClick: (() -> Unit)? = null) {
    // Read as sentences: a line that already ends a sentence ("Sent a file.") gets no second full stop.
    val shown = lines.filter { it.isNotBlank() }
    val text = spoken ?: shown.mapIndexed { i, l -> if (i < shown.size - 1 && l.trimEnd().lastOrNull() !in listOf('.', '!', '?', ':')) "$l." else l }.joinToString(" ")
    Column(
        // 4.49.0: [modifier] lets a screen hand a row the focus (the first of the rows a long table has just built).
        modifier.fillMaxWidth().heightIn(min = 48.dp)
            // 4.45.0: the ring's sides are in the page's margin, not on the first letters (Aaa.kt, focusRingRow).
            .let { if (onClick != null) it.focusRingRow() else it }
            // TalkBack says "double tap to <action>" itself; the label never repeats it.
            .let { if (onClick != null) it.clickable(role = Role.Button, onClickLabel = action, onClick = onClick) else it }
            .semantics(mergeDescendants = true) { contentDescription = text; if (state != null) stateDescription = state }
            .padding(vertical = 10.dp),
    ) {
        lines.filter { it.isNotBlank() }.forEachIndexed { i, l ->
            Text(l, style = if (i == 0) MaterialTheme.typography.bodyLarge else MaterialTheme.typography.bodyMedium,
                fontWeight = if (i == 0) FontWeight.SemiBold else FontWeight.Normal,
                color = if (i == 0) MaterialTheme.colorScheme.onSurface else MaterialTheme.colorScheme.onSurfaceVariant)
        }
    }
    HorizontalDivider()
}

/**
 * A text field whose label carries its hint, so the hint is read with it and adds no stop.
 * 4.30.0: [required] says "(required)" in the label, seen and heard (owner rule 4). The floated
 * label shows on one line (a long one no longer overlaps the typed text at large font sizes); the
 * hint shows in full under the field, and is still read as part of the label (owner rule 1). The
 * error under the field is read once, through error() (not a second time as supporting text).
 * [autofill]: what the phone's autofill service may fill in (email, password, code).
 */
@Composable
fun Field(
    label: String, value: String, onChange: (String) -> Unit, modifier: Modifier = Modifier,
    hint: String? = null, error: String? = null, singleLine: Boolean = true, minLines: Int = 1,
    keyboard: KeyboardType = KeyboardType.Text, password: Boolean = false,
    /** The language the label and the hint are written in, when it is not the app's (the signing screen's Spanish wording). */
    lang: String? = null,
    required: Boolean = false, autofill: Fill? = null, enabled: Boolean = true,
    /**
     * 4.45.0 (3.1.2): the language of the text typed in the field, when it is not the app's (Spanish wording in
     * Administration, a Spanish quiz or letter): the text is marked with it, so a screen reader reads it with that
     * language's voice. The label and the hint stay in the app's language. As the website's lang on the input.
     */
    valueLang: String? = null,
    /** 4.43.0: the whole spoken label when it is not "label (required; hint)" (the typed date and time boxes). */
    spoken: String? = null, autoCorrect: Boolean = true,
    /** 4.45.0: the text cannot be changed for now (the AI is drafting) but keeps its full contrast and its focus, unlike [enabled] = false. */
    readOnly: Boolean = false,
    /** 4.43.0: Done on the keyboard for the date and time boxes, so their keyboardActions.onDone runs. */
    imeAction: androidx.compose.ui.text.input.ImeAction = androidx.compose.ui.text.input.ImeAction.Default,
    keyboardActions: androidx.compose.foundation.text.KeyboardActions = androidx.compose.foundation.text.KeyboardActions.Default,
) {
    val spokenLabel = spoken ?: fieldLabelText(label, hint, required)
    val shownLabel = if (required) "$label (required)" else label
    val shownHint = hint?.takeIf { it.isNotBlank() }
    // At a large font size a long label is shown in full above the field, wrapping as it needs
    // (seen only: the field's own label says it), as the floated label is kept to one line.
    val largeFont = androidx.compose.ui.platform.LocalDensity.current.fontScale >= 1.3f
    // 4.45.0: and at any size, a label the field has no room for (measured, not guessed) is shown in
    // full above it, so "(required)" is never cut off with "…". Once shown it stays, so nothing jumps.
    var cut by remember(shownLabel) { mutableStateOf(false) }
    // 4.45.0: typing here marks the form as changed, so Back or a stray tap asks before discarding it.
    val edits = LocalFormEdits.current
    if (cut || (largeFont && shownLabel.length > 20)) Text(
        inLanguage(shownLabel, lang), style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant,
        modifier = Modifier.fillMaxWidth().padding(top = 8.dp).clearAndSetSemantics { },
    )
    OutlinedTextField(
        value = value, onValueChange = { edits?.dirty = true; onChange(it) }, enabled = enabled, readOnly = readOnly,
        label = {
            Text(inLanguage(shownLabel, lang), maxLines = 1, overflow = TextOverflow.Ellipsis,
                onTextLayout = { if (it.hasVisualOverflow) cut = true },
                modifier = Modifier.clearAndSetSemantics { text = inLanguage(spokenLabel, lang) })
        },
        singleLine = singleLine, minLines = minLines,
        isError = error != null,
        supportingText = if (error == null && shownHint == null) null else {
            {
                // Seen only: the hint is in the label, and the error is said by error() below.
                Column(Modifier.clearAndSetSemantics { }) {
                    if (shownHint != null) Text(inLanguage(shownHint, lang))
                    if (error != null) Text(inLanguage(error, lang), color = MaterialTheme.colorScheme.error)
                }
            }
        },
        keyboardOptions = KeyboardOptions(keyboardType = if (password) KeyboardType.Password else keyboard, autoCorrectEnabled = if (autoCorrect) null else false, imeAction = imeAction),
        keyboardActions = keyboardActions,
        visualTransformation = if (password) androidx.compose.ui.text.input.PasswordVisualTransformation()
            else if (!valueLang.isNullOrBlank()) InLanguage(valueLang)
            else androidx.compose.ui.text.input.VisualTransformation.None,
        modifier = modifier.fillMaxWidth().padding(vertical = 4.dp)
            .let { m -> if (autofill != null) m.autofillAs(autofill, onChange) else m }
            .let { m -> if (error != null) m.semantics { error(error) } else m },
    )
}

/**
 * A choice from a list: a button that says the label and the current choice, opening a list of
 * plainly named options (no announcement on each move, as the website's quiet combo boxes).
 * 4.30.0: a long list (more than [FILTER_FROM]) has a Filter field at the top that filters quietly
 * (nothing is announced while typing), and the list opens at the current choice, which has focus.
 * [required] says "(required)" with the label.
 */
@Composable
fun Choice(label: String, value: String, options: List<Pair<String, String>>, error: String? = null, required: Boolean = false,
           /** 4.45.0: a hint, read with the choice (after what is chosen: no stop of its own) and shown under it. */
           hint: String? = null, onChange: (String) -> Unit) {
    var open by remember { mutableStateOf(false) }
    val edits = LocalFormEdits.current
    val shownLabel = if (required) "$label (required)" else label
    val shown = options.firstOrNull { it.first == value }?.second ?: value.ifEmpty { "None" }
    val shownHint = hint?.takeIf { it.isNotBlank() }
    OutlinedButton(onClick = { open = true }, modifier = Modifier.fillMaxWidth().padding(vertical = 4.dp).focusRing(round = true)
        // 4.28.0: an error belongs to the choice itself (read with it), not to a line of its own.
        .semantics { contentDescription = choiceSpoken(shownLabel, shown, shownHint); if (error != null) error(error) }) {
        Text("$shownLabel: $shown", modifier = Modifier.fillMaxWidth())
    }
    // Seen only: the hint is said with the choice above.
    if (shownHint != null) Text(shownHint, color = MaterialTheme.colorScheme.onSurfaceVariant, style = MaterialTheme.typography.bodySmall,
        modifier = Modifier.padding(start = 16.dp, bottom = 4.dp).clearAndSetSemantics { })
    if (error != null) Text(error, color = MaterialTheme.colorScheme.error, style = MaterialTheme.typography.bodySmall,
        modifier = Modifier.padding(start = 16.dp, bottom = 4.dp).clearAndSetSemantics { })
    if (open) {
        var query by remember { mutableStateOf("") }
        val long = options.size > FILTER_FROM
        val list = if (long) filterOptions(options, query, keep = value) else options
        val start = remember { indexOfChoice(options, value) }
        val listState = rememberLazyListState(initialFirstVisibleItemIndex = start)
        val current = remember { FocusRequester() }
        LaunchedEffect(Unit) {
            delay(200)
            try { current.requestFocus() } catch (e: IllegalStateException) { /* the chosen row is not shown */ }
        }
        AlertDialog(
            onDismissRequest = { open = false },
            title = { Text(label, modifier = Modifier.semantics { heading() }) },
            text = {
                Column {
                    if (long) OutlinedTextField(value = query, onValueChange = { query = it }, singleLine = true,
                        label = { Text("Filter the list") }, modifier = Modifier.fillMaxWidth().padding(bottom = 4.dp))
                    if (list.isEmpty()) Text("Nothing matches. Change the filter.", modifier = Modifier.padding(vertical = 8.dp))
                    LazyColumn(state = listState, modifier = Modifier.heightIn(max = 420.dp).selectableGroup()) {
                        items(list) { (v, l) ->
                            Row(Modifier.fillMaxWidth().heightIn(min = 48.dp)
                                .let { if (v == value) it.focusRequester(current) else it }
                                .focusRingRow()
                                .selectable(selected = v == value, role = Role.RadioButton, onClick = { if (v != value) edits?.dirty = true; onChange(v); open = false }),
                                verticalAlignment = Alignment.CenterVertically) {
                                RadioButton(selected = v == value, onClick = null)
                                Text(l, modifier = Modifier.padding(start = 8.dp))
                            }
                        }
                    }
                }
            },
            confirmButton = { TextButton(onClick = { open = false }) { Text("Cancel") } },
        )
    }
}

/** What a [Choice] says: its label and what is chosen, then its hint ("Language of the quiz (required): English. The language the questions are written in."). */
fun choiceSpoken(shownLabel: String, shown: String, hint: String?): String =
    "$shownLabel: $shown" + if (hint.isNullOrBlank()) "" else (if (shown.trimEnd().lastOrNull() in listOf('.', '!', '?')) " " else ". ") + hint

/**
 * The main button of a form. 4.30.0: a form that is not complete keeps its button enabled (a
 * disabled button says nothing about why, and Switch Access and Voice Access cannot reach it):
 * [missing] says what is still needed, and a press shows it under the button and moves focus there.
 * [enabled] = false is kept for a button that truly cannot act. While [busy], [busyText] shows and
 * is said once.
 */
const val BUSY_ANNOUNCE_AFTER_MS = 1500L

@Composable
fun PrimaryButton(text: String, busy: Boolean = false, enabled: Boolean = true, lang: String? = null, busyText: String = "Please wait…",
                  missing: String? = null, announceBusy: Boolean = false, onClick: () -> Unit) {
    val view = LocalView.current
    // 4.43.0: a date or time box on the form holding text it could not read stops the press too
    // (named first, then what is still needed), so nothing is saved with the box's old value.
    val entries = LocalTypedEntries.current
    val blocked = entries.blocking(missing)
    val gate = rememberGate(blocked)
    Button(onClick = { if (gate.check(blocked)) onClick() else entries.showAll() }, enabled = enabled && !busy, modifier = Modifier.fillMaxWidth().padding(vertical = 6.dp).heightIn(min = 48.dp).focusRing(round = true)) {
        Text(inLanguage(if (busy) busyText else text, lang))
    }
    if (announceBusy) Announce(if (busy) busyText else null, key = busy)
    // 4.45.0 (4.1.3): every other form says its wait too, but only when the wait is a long one, so a
    // save that answers at once stays quiet and its result is the one thing heard.
    else LaunchedEffect(busy) {
        if (!busy) return@LaunchedEffect
        delay(BUSY_ANNOUNCE_AFTER_MS)
        announce(view, busyText, wait = true)
        // 4.45.0 (W2-4): the wait is on the status line for as long as the wait lasts, and leaves it when the wait is over.
        try { kotlinx.coroutines.awaitCancellation() } finally { Spoken.over(busyText) }
    }
    if (missing != null || gate.shown != null) ErrorText(gate.shown, lang = lang, focusKey = gate.presses)
}

@Composable
fun SecondaryButton(text: String, modifier: Modifier = Modifier, lang: String? = null, enabled: Boolean = true, onClick: () -> Unit) {
    OutlinedButton(onClick = onClick, enabled = enabled, modifier = modifier.padding(vertical = 4.dp).heightIn(min = 48.dp).focusRing(round = true), contentPadding = PaddingValues(horizontal = 16.dp)) { Text(inLanguage(text, lang)) }
}

/** Asks before something that cannot be undone. [no] names the button that keeps things as they are. */
@Composable
fun Confirm(title: String, text: String, yes: String, onYes: () -> Unit, onDismiss: () -> Unit, no: String = "Cancel") {
    AlertDialog(
        onDismissRequest = onDismiss,
        title = { Text(title, modifier = Modifier.semantics { heading() }) }, text = if (text.isEmpty()) null else { { Text(text) } },
        confirmButton = { TextButton(onClick = { onDismiss(); onYes() }) { Text(yes) } },
        dismissButton = { TextButton(onClick = onDismiss) { Text(no) } },
    )
}

/* ---------- Dates and times ----------
 * 4.49.0: the server's "2026-10-16 14:30:00" is the site's clock time ([serverZoneId]). It is shown in this phone's
 * own time zone, and a time typed here is this phone's and is sent as the site's, as the iPhone and Mac apps do
 * (APIDate.parseDateTimeCentral, dayCentral and timeCentral), so one session reads the same on every device held
 * in one place. With the phone in the site's zone nothing changes. A date alone ("2026-10-16") is a calendar day
 * and is never moved.
 */

private fun stampFormat(pattern: String, zone: java.util.TimeZone) = SimpleDateFormat(pattern, Locale.US).apply { timeZone = zone }

/** A server date-time (the site's clock) as a moment; a date alone as that day on this phone. */
fun parseServer(s: String?, phoneZone: java.util.TimeZone = java.util.TimeZone.getDefault(), siteZone: String = serverZoneId): Date? = s?.let {
    try { stampFormat("yyyy-MM-dd HH:mm:ss", java.util.TimeZone.getTimeZone(siteZone)).parse(it) } catch (e: Exception) {
        try { stampFormat("yyyy-MM-dd", phoneZone).parse(it) } catch (e: Exception) { null }
    }
}

/** 4.45.0 (3.1.4): the day and month in full ("Monday, October 20, 2:30 PM"), never "Mon, Oct 20", seen and heard. */
const val WHEN_FORMAT = "EEEE, MMMM d, h:mm a"

fun whenText(s: String?, phoneZone: java.util.TimeZone = java.util.TimeZone.getDefault(), siteZone: String = serverZoneId): String =
    parseServer(s, phoneZone, siteZone)?.let { stampFormat(WHEN_FORMAT, phoneZone).format(it) } ?: (s ?: "")
fun timeText(s: String?, phoneZone: java.util.TimeZone = java.util.TimeZone.getDefault(), siteZone: String = serverZoneId): String =
    parseServer(s, phoneZone, siteZone)?.let { stampFormat("h:mm a", phoneZone).format(it) } ?: ""
fun dayText(s: String?, phoneZone: java.util.TimeZone = java.util.TimeZone.getDefault(), siteZone: String = serverZoneId): String =
    parseServer(s, phoneZone, siteZone)?.let { stampFormat("EEEE, MMMM d, yyyy", phoneZone).format(it) } ?: (s ?: "")

/**
 * 4.49.0: a server date-time as this phone's date and 24-hour time ("2026-10-16" and "14:30"), for a form's date
 * and time boxes and for grouping by day; null when it is not a date-time.
 */
fun phoneDateTime(s: String?, phoneZone: java.util.TimeZone = java.util.TimeZone.getDefault(), siteZone: String = serverZoneId): Pair<String, String>? {
    val at = try { stampFormat("yyyy-MM-dd HH:mm:ss", java.util.TimeZone.getTimeZone(siteZone)).parse(s ?: return null) } catch (e: Exception) { null } ?: return null
    return stampFormat("yyyy-MM-dd", phoneZone).format(at) to stampFormat("HH:mm", phoneZone).format(at)
}

/** The phone's calendar day a server date-time falls on ("2026-10-16"); a value that is not a date-time gives its own first ten characters. */
fun phoneDay(s: String?, phoneZone: java.util.TimeZone = java.util.TimeZone.getDefault(), siteZone: String = serverZoneId): String =
    phoneDateTime(s, phoneZone, siteZone)?.first ?: (s ?: "").take(10)

/**
 * 4.49.0: a date ("2026-10-16") and a 24-hour time ("14:30") typed on this phone, as the site's date and time (what
 * the server stores and reads); null when they are not a real date and time. In the site's own zone they go as typed.
 * A time the phone's clock skips on the day the clocks go forward is read as the hour after, as the phone shows it.
 */
fun siteDateTime(date: String, time24: String, phoneZone: java.util.TimeZone = java.util.TimeZone.getDefault(), siteZone: String = serverZoneId): Pair<String, String>? {
    val d = date.trim(); val t = time24.trim()
    if (!Regex("^\\d{4}-\\d{2}-\\d{2}$").matches(d) || !Regex("^([01]\\d|2[0-3]):[0-5]\\d$").matches(t)) return null
    try { java.time.LocalDate.parse(d) } catch (e: Exception) { return null }
    val site = java.util.TimeZone.getTimeZone(siteZone)
    if (phoneZone.hasSameRules(site)) return d to t
    val at = try { stampFormat("yyyy-MM-dd HH:mm", phoneZone).parse("$d $t") } catch (e: Exception) { null } ?: return null
    return stampFormat("yyyy-MM-dd", site).format(at) to stampFormat("HH:mm", site).format(at)
}

/** 4.49.0: a plan's date lines ("2026-11-03" or "2026-11-03 14:30"): a line with a time is this phone's, sent as the site's ([siteDateTime]); a date alone goes as typed. */
fun siteDateLines(lines: List<String>, phoneZone: java.util.TimeZone = java.util.TimeZone.getDefault(), siteZone: String = serverZoneId): List<String> = lines.map { line ->
    val time = line.substringAfter(' ', "")
    if (time.isEmpty()) line else siteDateTime(line.substringBefore(' '), time, phoneZone, siteZone)?.let { "${it.first} ${it.second}" } ?: line
}

/** 4.49.0: today on this phone ("2026-10-16"): what a box for a session's date starts with, the time beside it being this phone's. */
fun phoneToday(phoneZone: java.util.TimeZone = java.util.TimeZone.getDefault(), now: Long = System.currentTimeMillis()): String = stampFormat("yyyy-MM-dd", phoneZone).format(Date(now))

/** The server's time zone (Api.refreshMe sets it from me.timezone), so "today" is the server's today. */
var serverZoneId: String = "America/Chicago"

fun today(): String = SimpleDateFormat("yyyy-MM-dd", Locale.US).apply { timeZone = java.util.TimeZone.getTimeZone(serverZoneId) }.format(Date())

/** A number typed in a form, or null (NaN and infinity are not numbers here). */
fun number(s: String): Double? = plainNumber(s)?.toDoubleOrNull()?.takeIf { it.isFinite() }

/** 4.49.0: the typed number without its thousands separators, or null when a comma in it is anything else ([org.casemanagement.app.TypedNumber]). */
fun plainNumber(raw: String): String? = org.casemanagement.app.TypedNumber.plain(raw)
/** 4.49.0: "[field]: Use a period for decimals, for example 12.50." for a comma that is not a thousands separator, or null. */
fun commaProblem(raw: String, field: String): String? = org.casemanagement.app.TypedNumber.commaProblem(raw, field)

/** Opens a link in another app; false when no app on the phone can open it. */
fun openLink(context: android.content.Context, intent: android.content.Intent): Boolean = try {
    context.startActivity(intent); true
} catch (e: android.content.ActivityNotFoundException) { false }

/** Hours as people say them: 1.5 → "1.5", 2.0 → "2". */
fun hoursText(h: Double): String = if (h == Math.floor(h)) h.toLong().toString() else "%.2f".format(Locale.US, h).trimEnd('0').trimEnd('.')

/** Said when a screen shows the copy kept on the phone because there is no connection. */
@Composable
fun OfflineCopyNotice(savedAt: Long?) {
    if (savedAt == null) return
    val at = momentWords(savedAt)
    NoticeText("No connection. This is the copy saved on this phone at $at, so it may be out of date.")
}
