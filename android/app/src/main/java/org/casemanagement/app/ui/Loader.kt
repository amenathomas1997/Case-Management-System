package org.casemanagement.app.ui

import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.foundation.layout.padding
import androidx.compose.ui.unit.dp
import org.casemanagement.app.ApiException

/** What a screen read from the server: the data, or why it could not be read. */
class Loaded<T> {
    var data by mutableStateOf<T?>(null)
    var error by mutableStateOf<String?>(null)
    var loading by mutableStateOf(true)
    private var generation by mutableIntStateOf(0)
    /** Read again (after a change, or on Try again). */
    fun reload() { generation++ }
    internal val key get() = generation
}

/** Reads once, and again whenever [keys] change or reload() is called. */
@Composable
fun <T> rememberLoaded(vararg keys: Any?, fetch: suspend () -> T): Loaded<T> {
    val state = remember(*keys) { Loaded<T>() }
    LaunchedEffect(state.key, *keys) {
        state.loading = true
        try {
            state.data = fetch(); state.error = null
        } catch (e: ApiException) {
            state.error = e.message
        } finally {
            state.loading = false
        }
    }
    return state
}

const val SLOW_LOAD_MS = 2000L

/** When a wait is said, apart from Compose so the unit tests run it. */
object LoadWords {
    /**
     * 4.45.0: "Finished loading …" is said only after a first read ([firstLoad]: nothing was shown
     * yet) that took long enough for its wait to have been said ([waitSaid]) and ended with
     * something to show ([ok]). A read again after an action (close a quiz, Try again that works at
     * once) says only that action's own result: one result, said once.
     */
    fun saysFinished(firstLoad: Boolean, waitSaid: Boolean, ok: Boolean): Boolean = firstLoad && waitSaid && ok

    fun wait(what: String): String = "Loading $what…"
    fun finished(what: String): String = "Finished loading $what."
}

/** The usual frame around loaded data: loading, the error with Try again, or the content. */
@Composable
fun <T> Show(state: Loaded<T>, what: String, content: @Composable (T) -> Unit) {
    val data = state.data
    // 4.45.0 (4.1.3): a load that took a while says when it is done, so a TalkBack user who heard the
    // title and then nothing knows the screen is ready. A quick load stays quiet.
    // 4.45.0 (AN7): only a first read counts (nothing was shown yet), its wait is said once it has gone on
    // for two seconds ("Loading clients…"), and only a wait that was said is followed by "Finished loading".
    val first = remember { booleanArrayOf(false) }
    val waitSaid = remember { booleanArrayOf(false) }
    var slowLoads by remember { mutableIntStateOf(0) }
    val view = androidx.compose.ui.platform.LocalView.current
    LaunchedEffect(state.loading) {
        if (state.loading) {
            first[0] = state.data == null
            waitSaid[0] = false
            if (first[0]) { kotlinx.coroutines.delay(SLOW_LOAD_MS); waitSaid[0] = true; announce(view, LoadWords.wait(what)) }
        } else {
            // 4.45.0 (W2-4): the wait leaves the status line when the load is over (its result, or its error, is what is there now).
            if (waitSaid[0]) Spoken.over(LoadWords.wait(what))
            if (LoadWords.saysFinished(first[0], waitSaid[0], state.data != null && state.error == null)) slowLoads++
            first[0] = false; waitSaid[0] = false
        }
    }
    Announce(if (slowLoads > 0) "Finished loading $what." else null, key = slowLoads)
    when {
        data != null -> {
            // A reload that failed: say so, above what was read before.
            state.error?.let { if (!state.loading) ErrorText("Could not refresh: $it What is shown may be out of date.", takeFocus = false) }
            content(data)
        }
        state.loading -> Loading(what)
        // A plain column: Show is often inside a scrolling Page, and a scroller in a scroller fails.
        else -> androidx.compose.foundation.layout.Column(androidx.compose.ui.Modifier.padding(horizontal = 16.dp, vertical = 8.dp)) {
            ErrorText(state.error ?: "Could not load $what.", takeFocus = false)
            SecondaryButton("Try again") { state.reload() }
        }
    }
}
