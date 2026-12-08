package org.casemanagement.app.ui

import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.SideEffect
import androidx.compose.runtime.compositionLocalOf
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateMapOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.onFocusChanged
import androidx.compose.ui.platform.LocalView
import androidx.compose.ui.text.input.KeyboardType

/*
 * 4.43.0: the typed date and time boxes (one box per date, one per time), for TalkBack. The format
 * is part of the label; the box shows MM/DD/YYYY or "2:30 PM" and hands the form YYYY-MM-DD or
 * 24-hour "14:30" (what the server is sent, as before). The rules are in TypedDates.kt.
 *
 * Saving safety: every box reports text it could not read to the [TypedEntries] around it (the
 * screen's, or its dialog's: FormDialog and the app's AlertDialog each have their own), and the
 * form's Save consults it: PrimaryButton and FormDialog do so themselves, a dialog with its own
 * Save button calls [TypedEntries.summary]. While any box holds such text, Save is refused with
 * one error that takes focus and names the field.
 */

/** The date and time boxes of one form (a screen, or a dialog) that hold text they could not read. */
class TypedEntries {
    private val problems = mutableStateMapOf<Long, String>()
    private var next = 0L

    /** Bumped when a Save is refused: every box with a problem then shows it. */
    var shown by mutableIntStateOf(0)
        private set

    fun newKey(): Long = next++

    fun report(key: Long, problem: String?) {
        if (problem == null) problems.remove(key) else if (problems[key] != problem) problems[key] = problem
    }

    /** One sentence naming every box holding text it could not read (in the order they appear), or null. */
    fun summary(): String? = errorSummary(problems.toSortedMap().values)

    /** A refused Save: the boxes show their errors under them. */
    fun showAll() { shown++ }

    /** What a Save button refuses with: the boxes' problems first, then what is still [missing]; null to save. */
    fun blocking(missing: String? = null): String? = errorSummary(listOf(summary(), missing))
}

/**
 * What a box reports to its form: the [check] error for [text], unless the text is the value the
 * form already holds ([format] of [value]: a loaded record is the form's own rule's to judge).
 */
fun typedBoxProblem(text: String, value: String, format: (String) -> String, check: (String) -> Pair<String?, String?>): String? =
    if (text.trim() == format(value).trim()) null else check(text).second

/** [typedBoxProblem] for a date box. */
fun dateBoxProblem(name: String, text: String, value: String, range: DateRange = DateRange.any(), todayIso: String = today()): String? =
    typedBoxProblem(text, value, { showDate(it) }) { t -> checkTypedDate(name, t, range, todayIso).let { it.iso to it.error } }

/** [typedBoxProblem] for a time box. */
fun timeBoxProblem(name: String, text: String, value: String): String? =
    typedBoxProblem(text, value, { showTime(it) }) { t -> checkTypedTime(name, t).let { it.hhmm to it.error } }

/** The screens' boxes (one screen is up at a time); FormDialog and AlertDialog provide their own. */
private val screenEntries = TypedEntries()

val LocalTypedEntries = compositionLocalOf { screenEntries }

/**
 * A part of a screen with its own Save (one amendment reply among several, say): its date and time
 * boxes block only the buttons inside it, and none of its boxes block a button outside it.
 */
@Composable
fun TypedScope(content: @Composable () -> Unit) {
    val entries = remember { TypedEntries() }
    androidx.compose.runtime.CompositionLocalProvider(LocalTypedEntries provides entries) { content() }
}

/**
 * The box both fields use: [text] is what is typed; [check] gives the value to hand the form (or
 * null) and the error; [format] how a value is written in the box (and back when it is left).
 */
@Composable
private fun TypedBox(
    name: String, spoken: String, hint: String, value: String, onChange: (String) -> Unit, required: Boolean, error: String?, enabled: Boolean,
    format: (String) -> String, check: (String) -> Pair<String?, String?>,
) {
    val entries = LocalTypedEntries.current
    val key = remember(entries) { entries.newKey() }
    val view = LocalView.current
    var text by rememberSaveable { mutableStateOf(format(value)) }
    // The value the box last knew; a different one came from outside (a reset, a loaded record).
    var known by rememberSaveable { mutableStateOf(value) }
    var left by rememberSaveable { mutableStateOf<String?>(null) }
    var focused by remember { mutableStateOf(false) }
    LaunchedEffect(value) { if (value != known) { known = value; text = format(value); left = null } }

    // A value the form already had (a loaded record) is the form's own rule's to judge; the box
    // reports only text that is not the value the form holds.
    val problem = typedBoxProblem(text, value, format, check)
    SideEffect { entries.report(key, problem) }
    DisposableEffect(entries, key) { onDispose { entries.report(key, null) } }
    // Shown (and part of the box's description) once the box is left with it, or Save was refused.
    var shownAt by remember { mutableIntStateOf(entries.shown) }
    val mine = left ?: problem?.takeIf { entries.shown != shownAt }

    fun finish() {
        val (v, e) = check(text)
        if (v == null && text.trim() == format(value).trim()) return
        if (v != null) {
            text = format(v); left = null; shownAt = entries.shown
        } else if (e != null && e != left) {
            left = e
            // Said once, as it appears.
            @Suppress("DEPRECATION") view.announceForAccessibility(e)
        }
    }

    Field(
        name, text,
        { t ->
            text = t
            val (v, e) = check(t)
            // Only a complete, readable, in-range value reaches the form; partial text never does.
            if (v != null && v != value) { known = v; onChange(v) }
            if (e == null || t.trim() == format(value).trim()) { left = null; shownAt = entries.shown }
        },
        modifier = Modifier.onFocusChanged { f ->
            if (focused && !f.hasFocus) finish()
            focused = f.hasFocus
        },
        hint = hint, error = mine ?: error, required = required, enabled = enabled,
        keyboard = KeyboardType.Text, autoCorrect = false, spoken = spoken, imeAction = androidx.compose.ui.text.input.ImeAction.Done,
        keyboardActions = KeyboardActions(onDone = { finish(); defaultKeyboardAction(androidx.compose.ui.text.input.ImeAction.Done) }),
    )
}

/**
 * A typed date: "Assessment date (required, month/day/year)", shown as 12/08/2026. [value] and
 * [onChange] are YYYY-MM-DD ("" when empty). [extra] adds words to the label ([EMPTY_FOR_NONE]
 * for a date that may be left empty); [range] is the dates it takes. [error]: the form's own.
 */
@Composable
fun DateField(
    name: String, value: String, onChange: (String) -> Unit, required: Boolean = false, extra: String? = null,
    range: DateRange = DateRange.any(), error: String? = null, enabled: Boolean = true,
) {
    val todayIs = today()
    TypedBox(
        name, dateLabel(name, required, extra), listOfNotNull("month/day/year", extra).joinToString(", "), value, onChange, required, error, enabled,
        format = { showDate(it) },
        check = { t -> checkTypedDate(name, t, range, todayIs).let { it.iso to it.error } },
    )
}

/**
 * A typed time: "Start time (required, for example 2:30 PM)", shown as 2:30 PM. [value] and
 * [onChange] are 24-hour "14:30" ("" when empty).
 */
@Composable
fun TimeField(
    name: String, value: String, onChange: (String) -> Unit, required: Boolean = false, extra: String? = null,
    error: String? = null, enabled: Boolean = true,
) {
    TypedBox(
        name, timeLabel(name, required, extra), listOfNotNull("for example 2:30 PM", extra).joinToString(", "), value, onChange, required, error, enabled,
        format = { showTime(it) },
        check = { t -> checkTypedTime(name, t).let { it.hhmm to it.error } },
    )
}
