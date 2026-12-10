package org.casemanagement.app.ui

import androidx.compose.runtime.Composable
import androidx.compose.runtime.compositionLocalOf
import androidx.compose.runtime.getValue
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.alpha
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics

/**
 * 4.34.0: true while the app lock is up. Every dialog under it stays open (what was typed in it
 * is kept) but shows nothing and is not reachable by TalkBack, so no client data shows with the lock.
 */
val LocalAppLocked = compositionLocalOf { false }

/** Hides a dialog's content while the app is locked (see [LocalAppLocked]). */
@Composable
fun Modifier.hiddenWhileLocked(): Modifier = if (LocalAppLocked.current) this.alpha(0f).clearAndSetSemantics { } else this

/**
 * The app's dialogs: Material's AlertDialog, hidden while the app lock is up. Every screen uses
 * this one (by name, in this package), so none can show client data above the lock.
 */
@Composable
fun AlertDialog(
    onDismissRequest: () -> Unit,
    confirmButton: @Composable () -> Unit,
    modifier: Modifier = Modifier,
    dismissButton: (@Composable () -> Unit)? = null,
    title: (@Composable () -> Unit)? = null,
    text: (@Composable () -> Unit)? = null,
    /** 4.45.0: names what would be discarded ("the new task"), for the question asked when something was typed. */
    discardWhat: String? = null,
    /** 4.45.0: a save is under way, so a tap outside or Back does nothing (it is neither closed nor asked about). */
    busy: Boolean = false,
) {
    val locked = LocalAppLocked.current
    // 4.45.0 (3.3.6): once something is typed or chosen in a dialog, a tap outside it or Back no
    // longer throws it away: it asks first. A dialog nothing was typed in closes as before.
    val edits = rememberFormEdits()
    var askDiscard by androidx.compose.runtime.saveable.rememberSaveable { androidx.compose.runtime.mutableStateOf(false) }
    // 4.43.0: the dialog's date and time boxes report to the dialog's own Save, not the screen's.
    val entries = androidx.compose.runtime.remember { TypedEntries() }
    // 4.45.0 (AN20): each dialog has its own status line, where what is said while it is open is read once (Aaa.kt).
    val line = androidx.compose.runtime.remember { Any() }
    androidx.compose.runtime.CompositionLocalProvider(LocalTypedEntries provides entries, LocalFormEdits provides edits) {
        androidx.compose.material3.AlertDialog(
            // Nothing behind the lock can be closed by a tap or Back either.
            onDismissRequest = { if (!locked && !busy) { if (edits.dirty) askDiscard = true else onDismissRequest() } },
            // What a screen reader hears of the status line is the last item of the dialog, after its buttons (in the
            // corner of the last one, where it takes no room): never a stop between a field and Save. With nothing to say it is no stop at all.
            confirmButton = {
                androidx.compose.foundation.layout.Box {
                    confirmButton()
                    SpokenVoice(line, Modifier.align(androidx.compose.ui.Alignment.BottomEnd))
                }
            },
            modifier = modifier.hiddenWhileLocked(),
            dismissButton = dismissButton, title = title,
            // What is seen of it is between the text and the buttons, in room that is there from the start
            // (one line, at any text size), so a message does not move the fields or the buttons.
            text = {
                androidx.compose.foundation.layout.Column {
                    androidx.compose.foundation.layout.Box(Modifier.weight(1f, fill = false)) { text?.invoke() }
                    SpokenLine(me = line, reservedLines = DIALOG_STATUS_LINES)
                }
            },
        )
    }
    if (askDiscard) {
        // 4.45.0 (W2-8): a bare question has no status line: what is said while it is open waits for the answer and is said once then.
        SpokenQuestion()
        androidx.compose.material3.AlertDialog(
            onDismissRequest = { if (!locked) askDiscard = false },
            modifier = Modifier.hiddenWhileLocked(),
            title = { androidx.compose.material3.Text(discardTitle(discardWhat), modifier = Modifier.semantics { heading() }) },
            text = { androidx.compose.material3.Text(DISCARD_TEXT) },
            confirmButton = { TextButton(onClick = { askDiscard = false; onDismissRequest() }) { androidx.compose.material3.Text(DISCARD_YES) } },
            dismissButton = { TextButton(onClick = { askDiscard = false }) { androidx.compose.material3.Text(DISCARD_NO) } },
        )
    }
}

/** 4.45.0 (W2-2): the room kept for the status line in every dialog, in lines of text. */
const val DIALOG_STATUS_LINES = 1
