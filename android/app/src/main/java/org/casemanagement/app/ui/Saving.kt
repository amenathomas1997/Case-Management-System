package org.casemanagement.app.ui

import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.async
import kotlinx.coroutines.launch
import org.casemanagement.app.Api
import org.casemanagement.app.ApiException
import org.casemanagement.app.isoTime
import org.casemanagement.app.sendOnce
import org.casemanagement.app.stillProcessing
import org.json.JSONObject

/**
 * A confirmation shown (and read out) on the screen the person returns to after saving: set
 * [pending] before leaving the form; it shows on the next screen and goes once they move on.
 */
object Flash {
    var pending: String? = null
    var message by mutableStateOf<String?>(null)
    var shownOn: String? = null
    /** 4.45.0: the message came by itself ([say]): it is read as a polite notice where the person is, and never takes focus. */
    var live by mutableStateOf(false)
    internal var saidAt = 0L
    /**
     * 4.45.0: what came by itself while the app was locked or not in front, held here (in memory only)
     * until the person is back; never shown or said under the lock. [waiting] is how many.
     */
    private val held = ArrayList<String>()
    var waiting by androidx.compose.runtime.mutableIntStateOf(0)
        private set

    /**
     * 4.45.0: says [text] once on the screen that is open now (a save that finished after its form was
     * left, a recording that stopped while another screen was open). Shown until the person moves on.
     * [here] = false while the app is locked or not in front, and (4.45.0, W2-3) while the phone is handed
     * over for signing in person: the message then waits, and is said once when the staff member is back
     * ([returned]): after unlocking, or on returning to the app. Until then it is neither shown nor said,
     * so a client's name in it is never on a locked screen or on the screen a different person is holding.
     */
    fun say(text: String?, now: Long = android.os.SystemClock.uptimeMillis(), here: Boolean = org.casemanagement.app.AppFront.staffHere) {
        if (text.isNullOrBlank()) return
        if (!here) {
            synchronized(held) {
                if (text !in held) held.add(text)
                while (held.size > MAX_HELD) held.removeAt(0)
                waiting = held.size
            }
            return
        }
        show(text, now)
    }

    /**
     * 4.45.0 (W2-3): [text] is said first, with whatever else waits, when the staff member is back
     * ([returned]): how signing in person ended, which is for staff and is said once they have unlocked the phone.
     */
    fun hold(text: String?) {
        if (text.isNullOrBlank()) return
        synchronized(held) {
            held.remove(text); held.add(0, text)
            while (held.size > MAX_HELD) held.removeAt(1)
            waiting = held.size
        }
    }

    private fun show(text: String, now: Long) {
        message = text; shownOn = null; live = true; saidAt = now
        // Read once by the open window's status line; the message itself stays on the screen until the person moves on
        // (while both show the same words, only the status line is a stop for a screen reader: RootScreen).
        Spoken.say(text)
    }

    /**
     * The person is back at the app's screens (unlocked, in front, signed in): what waited is said now,
     * once, as one message. True when there was something to say.
     */
    fun returned(now: Long = android.os.SystemClock.uptimeMillis()): Boolean {
        val all = synchronized(held) { held.toList().also { held.clear(); waiting = 0 } }
        if (all.isEmpty()) return false
        show(all.joinToString(" "), now)
        return true
    }

    /** The account left (sign-out, another account, a wipe): what waited for it is never said to anyone else. */
    fun forget() {
        synchronized(held) { held.clear(); waiting = 0 }
        pending = null
    }

    /** Whether a message said by itself stays when a screen opens at [now]: one said in the last moment was said for this screen. */
    fun keptOnOpen(now: Long): Boolean = live && message != null && now - saidAt in 0 until SAID_JUST_NOW_MS

    const val SAID_JUST_NOW_MS = 1500L
    /** At most this many outcomes wait for the person's return (the newest are kept). */
    const val MAX_HELD = 5
    /** A moment after the unlock or the return, so the screen reader has finished saying where the person is. */
    const val RETURN_SETTLE_MS = 600L
}

/**
 * 4.45.0: the retry key each form's own key last went out as, with the fingerprint of what it went
 * with, so the one rule ([org.casemanagement.app.retryKeyFor]) holds for every form saved through
 * [saveOrQueue]: the same content sent again keeps its key; changed content gets a new key. Kept in
 * memory while the app runs (a form with a draft also keeps it with the draft: FormDraft.idemFor).
 */
val FormRetryKeys = org.casemanagement.app.RetryBook()

/**
 * [Api.call] for a create or send that must never happen twice (4.28.0): sends idem_key, the
 * same one only while the request is unchanged (see [sendOnce]). [key] is the form's kept key
 * (rememberSaveable) and [setKey] stores it; [what] names it for the lost-reply message.
 */
suspend fun Api.callOnce(action: String, body: JSONObject, key: String, setKey: (String) -> Unit, what: String): JSONObject =
    sendOnce(key, setKey, action + body.toString(), what) { idem -> call(action, body = body.put("idem_key", idem)) }

/** What saveOrQueue did, in words, and the server's reply when it was sent now. */
class Saved(val message: String, val reply: JSONObject?)

/** Runs a save: busy while it runs, and its refusal shown as the form's error. */
fun CoroutineScope.launchSave(setBusy: (Boolean) -> Unit, setError: (String?) -> Unit, block: suspend () -> Unit): kotlinx.coroutines.Job {
    // Busy at once, before the coroutine starts: a second tap in the same moment is turned away
    // by the caller's busy check rather than sending twice (4.26.0).
    setBusy(true); setError(null)
    return launch {
        try { block() } catch (e: ApiException) { setError(e.message) } finally { setBusy(false) }
    }
}

/**
 * The rule for every form that keeps a draft (4.45.0): the write and what must follow it once it
 * is known to be saved or kept for later ([settled]: the draft removed, the recording marked as
 * having its note) finish TOGETHER, in [scope], which outlives the screen (it is [Api.scope], the
 * application's). So leaving the form while it saves (Back and "Leave", a tab, a reminder that
 * opens another screen) neither stops the save nor leaves its draft behind to be saved a second
 * time. The form waits for the result as before; when the form is gone, [left] is told how it
 * ended (the value, or why it failed), so the outcome is said where the person is now.
 * [settled] does not run when the write failed: the draft stays, with its retry key (Drafts.kt).
 */
suspend fun <T> finishTogether(scope: CoroutineScope, write: suspend () -> T, settled: suspend (T) -> Unit, left: (T?, Throwable?) -> Unit = { _, _ -> }): T {
    val work = scope.async {
        val r = write()
        // Saved: whatever tidying fails, the entry is saved and is reported as saved.
        try { settled(r) } catch (e: CancellationException) { throw e } catch (e: Exception) { }
        r
    }
    return try {
        work.await()
    } catch (e: CancellationException) {
        // The work itself was stopped (the account's scope ended): nothing more to say.
        if (work.isCancelled) throw e
        // The screen was left while saving: the work goes on, and its outcome is said where the person is now.
        work.invokeOnCompletion { failure ->
            if (failure is CancellationException) return@invokeOnCompletion
            @OptIn(ExperimentalCoroutinesApi::class)
            if (failure != null) left(null, failure) else left(work.getCompleted(), null)
        }
        throw e
    }
}

/** What is said about “[label]” when its form was left before the save ended: saved ([said]), or not ([failure]). */
fun leftOutcomeText(label: String, said: String?, failure: Throwable?): String? = when {
    // No answer at all: it may have been saved. The message says how to finish (the draft and its retry key are kept).
    failure is ApiException && failure.network -> "“$label”: " + (failure.message ?: "it is not known whether it was saved.")
    failure != null -> "“$label” was not saved: " + (failure.message ?: "it was refused.")
    said.isNullOrBlank() -> null
    else -> "“$label”: $said"
}

/**
 * A write the server must answer now (it is not kept for later), by the rule of [finishTogether]:
 * it and [settled] (the draft removed) finish together in the account's scope. [label] names it
 * when the form was left before it ended ("New practice quiz: Safe cane travel"); [said] is the
 * confirmation to say then. An outcome is said only to the account that sent it, in the same session.
 */
suspend fun <T> Api.writeAndSettle(label: String, said: (T) -> String? = { null }, settled: suspend (T) -> Unit, write: suspend () -> T): T {
    val owner = userId
    val session = token
    return finishTogether(scope, write, settled) { result, failure ->
        if (userId != owner || token != session || token.isEmpty()) return@finishTogether
        @Suppress("UNCHECKED_CAST")
        val text = leftOutcomeText(label, if (failure == null) said(result as T) else null, failure) ?: return@finishTogether
        if (failure != null) syncNotice = text else Flash.say(text)
    }
}

/**
 * Saves now, or with no signal keeps it on the phone to send later (the same entry, with the same
 * idem_key, so it can never be saved twice). Says which happened.
 *
 * 4.29.0: the send-or-keep runs in [Api.scope], which outlives the screen, so leaving the form while
 * it saves (Back, or a tap outside a dialog) never loses the entry: it is sent or kept either way,
 * and what happened is said on the screen the person went to. A queued case note carries the time
 * it was written (recorded_at), and "still being processed" keeps it to send again.
 *
 * 4.45.0: [settled] runs with it in that scope once the entry is saved or kept for later (see
 * [finishTogether]): the form's draft is removed there, never in the screen's own coroutine, so a
 * form left while saving leaves no draft to save a second time. And an entry saved after its form
 * was left is now said too, not only one kept for later.
 */
suspend fun saveOrQueue(api: Api, action: String, body: JSONObject, label: String, saved: String = "Saved.", settled: suspend (Saved) -> Unit = {}, offlineExtras: (JSONObject) -> Unit = {}): Saved {
    val owner = api.userId
    // The session it was sent with, and the wipe count (4.29.0): an outcome is said only to the same
    // account in the same session, and nothing is kept after a wipe.
    val session = api.token
    val wipes = api.wipes
    val writtenAt = isoTime(System.currentTimeMillis())
    // 4.45.0: every form's retry key by one rule: this very entry sent again goes with the key it went with (the
    // server saves it once); an entry changed since an earlier try goes with a new key, never the earlier one (the
    // server would answer "already saved" and the change would be lost).
    val own = body.optString("idem_key")
    if (own.isNotEmpty()) body.put("idem_key", FormRetryKeys.keyFor(own, action + JSONObject(body.toString()).also { it.remove("idem_key") }.toString()))
    return finishTogether(api.scope, { sendOrKeep(api, action, body, label, saved, owner, session, wipes, writtenAt, offlineExtras) }, settled) { r, failure ->
        // Only to the account that wrote it, still in the same session (never one account's labels to another).
        if (api.userId != owner || api.token != session || api.token.isEmpty()) return@finishTogether
        val text = leftOutcomeText(label, r?.message, failure) ?: return@finishTogether
        // Not saved, or kept to send later: a status line that stays. Saved: said once, where the person is now.
        if (failure != null || r?.reply == null) api.syncNotice = text else Flash.say(text)
    }
}

private suspend fun sendOrKeep(api: Api, action: String, body: JSONObject, label: String, saved: String, owner: Int, session: String, wipes: Int,
                               writtenAt: String, offlineExtras: (JSONObject) -> Unit): Saved {
    fun keepForLater() {
        offlineExtras(body)
        // A case note sent later keeps the time it was written here (the server shows both when they differ).
        if (action == "add_note" && !body.has("recorded_at")) body.put("recorded_at", writtenAt)
    }
    return try {
        val r = api.call(action, body = body)
        Saved(if (r.optBoolean("deduplicated")) "This was already saved from an earlier try, so it was not added twice." else r.optString("message").ifEmpty { saved }, r)
    } catch (e: ApiException) {
        // 4.29.0: the session changed while this was sent (signed out, another account, the session ended):
        // whether it was saved is not known, so it is kept for the account that wrote it, with its retry key,
        // and sent when that account is signed in again. Never after a wipe.
        if (api.token != session) {
            if (api.wipes != wipes || owner <= 0) throw e
            keepForLater()
            api.enqueue(action, body, label, owner, forOwnerWhoLeft = true)
            return Saved("The account changed while this was being sent, so it is kept on this phone and sent when that account signs in again. It is never saved twice.", null)
        }
        // Already checked in (another phone, or an earlier try whose reply was lost): it is recorded.
        if (e.status == 409 && action == "check_in_session") return Saved(e.message ?: "Already checked in.", JSONObject())
        val processing = stillProcessing(e)
        if (!e.network && !processing) throw e
        keepForLater()
        api.enqueue(action, body, label, owner, forOwnerWhoLeft = api.userId != owner)
        if (processing) return Saved("The server is still saving an earlier try of this. It is kept on this phone and sent again with the same key, so it is never saved twice.", null)
        // A redirect (4.28.0) is not "no signal": its own words say what to check.
        if (e.status in 300..399) return Saved((e.message ?: "") + " This entry is kept on this phone.", null)
        Saved("No signal. This is kept on this phone and saved when you are back online.", null)
    }
}

const val STILL_SAVING_TITLE = "Still saving. Leave anyway?"
const val STILL_SAVING_TEXT = "The save will finish even if you leave this screen."

/**
 * While a save is under way (4.29.0), Back says the save will finish even if they leave (the save
 * itself finishes either way; see [saveOrQueue]). 4.45.0 (2.2.3): it asks in a dialog that stays
 * until it is answered (Leave or Stay), in place of a message that went away after a few seconds;
 * it closes by itself when the save finishes. A form's own "discard what you typed?" question
 * ([FormScreen]) is not asked while saving: what was typed is being saved, not discarded.
 */
@androidx.compose.runtime.Composable
fun HoldBackWhileSaving(busy: Boolean) {
    var ask by androidx.compose.runtime.remember { mutableStateOf(false) }
    var leaving by androidx.compose.runtime.remember { mutableStateOf(false) }
    val edits = LocalFormEdits.current
    androidx.compose.runtime.LaunchedEffect(busy) { if (!busy) { ask = false; leaving = false } }
    androidx.compose.runtime.DisposableEffect(busy) {
        edits?.saving = busy
        onDispose { edits?.saving = false }
    }
    val back = androidx.activity.compose.LocalOnBackPressedDispatcherOwner.current?.onBackPressedDispatcher
    androidx.activity.compose.BackHandler(enabled = busy && !leaving) { ask = true }
    if (ask && busy) Confirm(STILL_SAVING_TITLE, STILL_SAVING_TEXT, "Leave", { leaving = true }, { ask = false }, no = "Stay")
    androidx.compose.runtime.LaunchedEffect(leaving) {
        if (leaving) { back?.onBackPressed(); leaving = false }
    }
}
