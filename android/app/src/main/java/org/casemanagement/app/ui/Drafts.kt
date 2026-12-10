package org.casemanagement.app.ui

import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.delay
import kotlinx.coroutines.withContext
import org.casemanagement.app.Api
import org.casemanagement.app.KeptWrites
import org.json.JSONObject

/*
 * 4.45.0: text typed in a form and not yet saved is kept on this phone as it is typed, as the
 * iPhone app's DraftStore does, so a forced sign-in, a closed app or a phone that restarted does
 * not lose it. It comes back the next time the same form is opened, with a notice that says so.
 *
 * Where it is kept: in the app's encrypted store (SecureStore: a key in the phone's hardware
 * keystore), in the file of kept lists, under "cache.<account>.draft.<form>". That one place gives
 * a draft every rule the kept lists already follow, with no second copy of those rules:
 *  - it is never in a backup or a device transfer (res/xml/backup_rules.xml);
 *  - it goes at sign-out, when another account signs in, when the app signs in to another
 *    organisation's server, and when a phone is reported lost (Api.signOut, finishSignIn,
 *    commitServer and wipeThisPhone all remove "cache.");
 *  - an ended session keeps it (signing in again restores it), as on the iPhone;
 *  - one untouched for 14 days is removed at start-up (CachePolicy.MAX_AGE_MS) and is never
 *    restored after that even if it is still there;
 *  - nothing is kept on a phone with no screen lock.
 *
 * A draft is removed by the save itself, in the scope that outlives the screen (Saving.kt,
 * finishTogether), so a form left while it saves leaves no draft to save a second time. And the
 * retry key of a save whose outcome is not known yet is kept WITH the draft ("retry"), so the same
 * text saved again from the restored draft (after the form was left, or the app was closed
 * mid-save) goes with the same key and the server never saves it twice; changed text gets a new key
 * (one rule for every form: sameContent, in ClientExtras.kt).
 *
 * After the first audit's second round (4.45.0):
 *  - nothing is written for an account that is no longer the one signed in ([DraftKeeper.account],
 *    KeptWrites): a save that answers after sign-out, another account's sign-in, a wipe or an ended
 *    session writes no draft and no retry key back. The store refuses it too (SecureStore.putKept);
 *  - a retry key is kept even when the form holds nothing of the person's own to keep (a consent
 *    renewal to the guardian already on record), and when the typed text is discarded (Cancel,
 *    Discard): alone, with no text. It goes only when the server has answered, with the account, or
 *    after 14 days. So the same request sent again later is still sent once.
 */

/**
 * Where drafts are kept: the app's encrypted store (Api.drafts), or a plain map in the unit tests.
 * [account] is the account that may have anything kept now (the one signed in; 0 for nobody).
 */
interface DraftKeeper {
    val account: Int
    /** The phone has a screen lock (nothing is kept on one without). */
    val canKeep: Boolean
    fun read(key: String): String
    /** Writes [value] for [owner]; false when it was refused. */
    fun write(owner: Int, key: String, value: String): Boolean
    fun remove(key: String)
}

object DraftStore {
    /** A draft untouched for this long is dropped rather than restored (the iPhone app's DraftStore.maxAge). */
    const val MAX_AGE_MS = 14L * 24 * 60 * 60 * 1000
    private const val DAY_MS = 24L * 60 * 60 * 1000

    /** The store key of [key] for [owner]; null when nobody is signed in or the form has no key. */
    fun storeKey(owner: Int, key: String): String? {
        if (owner <= 0 || key.isEmpty()) return null
        val safe = key.map { if (it.isLetterOrDigit() || it == '-' || it == '_') it else '_' }.joinToString("")
        return "cache.$owner.draft.$safe"
    }

    /**
     * What is kept for [fields], or null when there is nothing to keep: nothing typed in any of them
     * and no retry key. [retry]: the retry key of a save of this content whose outcome is not known
     * ("<key>|<fingerprint>"); with nothing typed it is kept alone (no fields).
     */
    fun encode(fields: Map<String, String>, now: Long, retry: String = ""): String? {
        val typed = fields.values.any { it.isNotBlank() }
        if (!typed && retry.isEmpty()) return null
        val f = JSONObject()
        if (typed) fields.forEach { (k, v) -> f.put(k, v) }
        val o = JSONObject().put("savedAt", now).put("fields", f)
        if (retry.isNotEmpty()) o.put("retry", retry)
        return o.toString()
    }

    private fun fresh(at: Long, now: Long): Boolean = at > 0 && now - at <= MAX_AGE_MS && at <= now + DAY_MS

    /** The retry key kept in [stored] (with a draft, or alone); "" when there is none, it cannot be read, or it is older than 14 days. */
    fun retryOf(stored: String, now: Long): String {
        if (stored.isEmpty()) return ""
        return try { JSONObject(stored).let { if (fresh(it.optLong("savedAt"), now)) it.optString("retry") else "" } } catch (e: Exception) { "" }
    }

    /** The fields kept in [stored], or null when there are none, it cannot be read, or it is older than 14 days. */
    fun decode(stored: String, now: Long): Map<String, String>? {
        if (stored.isEmpty()) return null
        return try {
            val o = JSONObject(stored)
            if (!fresh(o.optLong("savedAt"), now)) return null
            val f = o.optJSONObject("fields") ?: return null
            f.keys().asSequence().associateWith { f.optString(it) }.takeIf { m -> m.values.any { it.isNotBlank() } }
        } catch (e: Exception) { null }
    }

    /**
     * Keeps [fields] (and [retry]); with nothing typed and no retry key, what was kept is removed
     * instead. Nothing is written unless [owner] is the account signed in now. True when it was
     * written or removed; false when it was refused or failed.
     */
    fun save(keeper: DraftKeeper, key: String, fields: Map<String, String>, owner: Int = keeper.account, retry: String = "", now: Long = System.currentTimeMillis()): Boolean {
        val k = storeKey(owner, key) ?: return false
        if (!KeptWrites.allowed(k, owner, keeper.account)) return false
        return try {
            val text = if (keeper.canKeep) encode(fields, now, retry) else null
            if (text == null) { if (keeper.read(k).isNotEmpty()) keeper.remove(k); true } else keeper.write(owner, k, text)
        } catch (e: Exception) { false /* a full phone: the form itself still holds the text */ }
    }

    /**
     * Changes only the retry key kept under [key]: text already kept there stays as it is (a form that
     * is not keeping its fields now must not wipe a draft kept earlier), and with no text the key is
     * kept alone, or the entry removed when [retry] is "". Refused as [save] is.
     */
    fun setRetry(keeper: DraftKeeper, key: String, owner: Int, retry: String, now: Long = System.currentTimeMillis()): Boolean {
        val k = storeKey(owner, key) ?: return false
        if (!KeptWrites.allowed(k, owner, keeper.account)) return false
        val kept = try { decode(keeper.read(k), now) } catch (e: Exception) { null }
        return save(keeper, key, kept ?: emptyMap(), owner, retry, now)
    }

    fun load(keeper: DraftKeeper, key: String, owner: Int = keeper.account, now: Long = System.currentTimeMillis()): Map<String, String>? {
        val k = storeKey(owner, key) ?: return null
        return try {
            val stored = keeper.read(k)
            if (stored.isEmpty()) return null
            // One that holds only a retry key restores nothing, and stays.
            decode(stored, now) ?: run { if (retryOf(stored, now).isEmpty()) keeper.remove(k); null }
        } catch (e: Exception) { null }
    }

    fun loadRetry(keeper: DraftKeeper, key: String, owner: Int = keeper.account, now: Long = System.currentTimeMillis()): String {
        val k = storeKey(owner, key) ?: return ""
        return try { retryOf(keeper.read(k), now) } catch (e: Exception) { "" }
    }

    fun clear(keeper: DraftKeeper, key: String, owner: Int = keeper.account) {
        val k = storeKey(owner, key) ?: return
        try { if (keeper.read(k).isNotEmpty()) keeper.remove(k) } catch (e: Exception) { }
    }

    fun save(api: Api, key: String, fields: Map<String, String>, owner: Int = api.userId, retry: String = ""): Boolean = save(api.drafts, key, fields, owner, retry)
    fun load(api: Api, key: String, owner: Int = api.userId): Map<String, String>? = load(api.drafts, key, owner)
    fun loadRetry(api: Api, key: String, owner: Int = api.userId): String = loadRetry(api.drafts, key, owner)
    fun clear(api: Api, key: String, owner: Int = api.userId) = clear(api.drafts, key, owner)
}

/* ---------- A draft of an edit, and a record changed elsewhere meanwhile (4.45.0) ---------- */

/** With a draft of an edit, each field of the record as it was when the draft was typed is kept under this prefix. */
const val DRAFT_BASE_PREFIX = "was_"

const val CHANGED_ELSEWHERE = " This record was also changed somewhere else since you typed that. Check each box before saving: saving puts what is here over that change."

/**
 * What a kept draft of an edit puts back, against the record as it is now.
 * [fields]: what the form shows; [base]: what to keep with the draft from here on as "the record
 * as it was"; [conflict]: something the person changed was also changed elsewhere.
 */
data class DraftMerge(val fields: Map<String, String>, val base: Map<String, String>, val conflict: Boolean)

/**
 * Puts a kept [draft] of an edit back over the record as [loadedNow] (by field) without silently
 * undoing a change made elsewhere since the draft was typed:
 * - a field the person did not change (the draft holds what the record was then) shows the record
 *   as it is now, so a newer change made on the website is not put back to the old text;
 * - a field the person changed shows what they typed (typed text is never dropped);
 * - when such a field was also changed elsewhere, that is a [DraftMerge.conflict]: the form says
 *   so, and goes on saying so each time it opens until it is saved or discarded.
 * A draft kept without "as it was" values (a new record, or an older version of the app) is put
 * back as it is.
 */
fun mergeDraft(draft: Map<String, String>, loadedNow: Map<String, String>): DraftMerge {
    val fields = LinkedHashMap<String, String>()
    val base = LinkedHashMap<String, String>()
    var conflict = false
    loadedNow.forEach { (k, now) ->
        val typed = draft[k]
        val was = draft[DRAFT_BASE_PREFIX + k]
        when {
            typed == null -> { fields[k] = now; base[DRAFT_BASE_PREFIX + k] = now }
            was == null -> { fields[k] = typed; base[DRAFT_BASE_PREFIX + k] = now }
            typed == was -> { fields[k] = now; base[DRAFT_BASE_PREFIX + k] = now }
            was != now && typed != now -> { fields[k] = typed; base[DRAFT_BASE_PREFIX + k] = was; conflict = true }
            else -> { fields[k] = typed; base[DRAFT_BASE_PREFIX + k] = now }
        }
    }
    return DraftMerge(fields, base, conflict)
}

/** How long after the last keystroke a draft is written (so typing never waits on the encrypted file). */
const val DRAFT_WRITE_AFTER_MS = 400L

/**
 * One form's draft. [initial] is what was kept from last time (empty when nothing was), read once
 * when the form opens: fields start from it. [restored] is true when something was put back, for
 * the notice. Call [Keep] with the fields as they are now, and [clear] once it is saved or discarded.
 */
class FormDraft internal constructor(private val keeper: DraftKeeper, val key: String, private val owner: Int, val initial: Map<String, String>, retry: String = "") {
    /** Something kept from last time was put back in the form (shown and read once by [DraftRestoredNotice]). */
    var restored by mutableStateOf(initial.isNotEmpty())
    @Volatile private var done = false
    private var last: Map<String, String>? = null
    /** The form's fields as they are now, while they are something to keep (set by [Keep]). */
    @Volatile private var seen: Map<String, String>? = null
    @Volatile private var retry: String = retry

    operator fun get(field: String): String = initial[field].orEmpty()

    /**
     * The form was saved (or kept to send later): the server has it, so the draft goes, its retry key
     * with it, and nothing more is kept from this form. Safe to call after the screen is gone (it is
     * called by the save itself, in the scope that outlives the screen).
     */
    fun clear() = synchronized(this) { done = true; last = null; retry = ""; DraftStore.clear(keeper, key, owner) }

    /**
     * The person threw away what they typed (Cancel, or Discard when leaving): the text goes, and
     * nothing more is kept from this form. The retry key of a send whose outcome is still not known
     * stays, alone: the very same request sent again later is then still sent once (4.45.0).
     */
    fun discard() = synchronized(this) { done = true; last = null; keepOnlyKey() }

    /** The form is in use again after a save (a form that stays open for the next entry). */
    fun reopen() { done = false }

    internal fun write(fields: Map<String, String>) = synchronized(this) {
        // Only for the account that typed it, while it is still the one signed in (DraftStore.save refuses any other).
        if (done) return@synchronized
        DraftStore.save(keeper, key, fields, owner, retry)
    }

    /**
     * The retry key ("<key>|<fingerprint>", see retryKey) of a save of this form whose outcome is not
     * known yet; "" when there is none. It is kept with the draft, so it outlives the screen.
     */
    val retryKey: String get() = retry

    /**
     * Keeps [k] with the draft as it is now ("" once the server has answered). With nothing of the
     * person's own to keep (a renewal sent with the details already on record) the key is kept alone.
     */
    fun keepRetryKey(k: String) = synchronized(this) {
        if (retry == k) return@synchronized
        retry = k
        if (done) return@synchronized
        val fields = last ?: seen
        if (fields != null) DraftStore.save(keeper, key, fields, owner, k) else DraftStore.setRetry(keeper, key, owner, k)
    }

    /**
     * The idem_key to send [content] with, for a form whose own key is [formKey] (retryKeyFor): the
     * first try goes with [formKey]; the same content sent again (after the form was left or the app
     * closed mid-save) goes with the key it went with, so the server saves it once; changed content
     * gets a new key, never [formKey] again. The key in use is kept with the draft before the request
     * goes, and handed to [remember] ("<key>|<fingerprint>") for the form to keep with its own state
     * (rememberSaveable) and give back as [remembered]: on a phone that keeps no drafts (no screen
     * lock) it then still outlives a turned phone.
     */
    fun idemFor(content: String, formKey: String, remembered: String = "", newKey: () -> String = { java.util.UUID.randomUUID().toString() }, remember: (String) -> Unit = {}): String {
        val k = org.casemanagement.app.retryKeyFor(retry.ifEmpty { remembered }, content, formKey, newKey)
        keepRetryKey(k)
        remember(k)
        return org.casemanagement.app.retryKeyId(k)
    }

    /**
     * Keeps [fields] as they are typed: written a moment after the last change, and at once when the
     * form goes away with a change not yet written. [changed] = false while the form holds nothing
     * of the person's own (an edit of a saved record whose fields equal what was loaded): then
     * nothing is kept, and a draft kept earlier from this form is removed.
     */
    @Composable
    fun Keep(fields: Map<String, String>, changed: Boolean = true) {
        // What the form opened with is not written back: only a change is.
        val atOpen = remember { fields }
        // 4.45.0: "a draft was written from this form" is kept across a turned phone (the draft object
        // is made again then), so putting the form back to what it was still removes the draft.
        var wrote by rememberSaveable(key) { mutableStateOf(false) }
        androidx.compose.runtime.SideEffect { seen = if (changed) fields else null }
        LaunchedEffect(fields, changed) {
            if (done) return@LaunchedEffect
            if (!changed) {
                last = null
                if (wrote || initial.isNotEmpty()) { wrote = false; withContext(Dispatchers.IO) { clearKept() } }
                return@LaunchedEffect
            }
            if (fields == atOpen && !wrote) return@LaunchedEffect
            last = fields
            delay(DRAFT_WRITE_AFTER_MS)
            withContext(Dispatchers.IO) { write(fields) }
            wrote = true
            if (last == fields) last = null
        }
        DisposableEffect(Unit) {
            onDispose { last?.let { write(it) }; last = null }
        }
    }

    /** The form holds nothing of the person's own any more: the kept text goes; a retry key stays, alone. The form stays in use. */
    private fun clearKept() = synchronized(this) { keepOnlyKey() }

    private fun keepOnlyKey() {
        if (retry.isEmpty()) DraftStore.clear(keeper, key, owner) else DraftStore.save(keeper, key, emptyMap(), owner, retry)
    }
}

/** A form's draft over [keeper], apart from Compose (what [rememberDraft] makes; the unit tests use it). */
fun formDraft(keeper: DraftKeeper, key: String, use: Boolean = true, restore: Boolean = true): FormDraft {
    val owner = keeper.account
    val kept = if (use && restore) DraftStore.load(keeper, key, owner).orEmpty() else emptyMap()
    return FormDraft(keeper, key, owner, kept, if (use) DraftStore.loadRetry(keeper, key, owner) else "")
}

/**
 * The draft of the form [key] ("note-12", "task-new") for the account signed in. [use] = false
 * for a form that restores nothing (an edit of a saved record, unless the caller wants it).
 */
@Composable
fun rememberDraft(api: Api, key: String, use: Boolean = true): FormDraft {
    // Asked once per form: after rotation the form's own saved state is the newer copy, so nothing is "restored" again.
    var asked by rememberSaveable(key) { mutableStateOf(false) }
    return remember(key, api.userId) {
        val kept = if (use && !asked) DraftStore.load(api, key).orEmpty() else emptyMap()
        asked = true
        // The retry key is read each time (after a turned phone too): it belongs to the kept draft, not to what was restored.
        FormDraft(api.drafts, key, api.userId, kept, if (use) DraftStore.loadRetry(api, key) else "")
    }
}

/** "Your unsaved note was restored." Shown and read once (a polite notice: focus does not move), and the form counts as changed. */
@Composable
fun DraftRestoredNotice(draft: FormDraft, message: String) {
    val edits = LocalFormEdits.current
    LaunchedEffect(draft.restored) { if (draft.restored) edits?.dirty = true }
    if (draft.restored) NoticeText(message)
}

/**
 * For a form screen that keeps a draft: Back with something typed asks, as [FormScreen] does (this
 * one answers first, being inside it), and Discard also removes the draft, so text the person
 * chose to throw away does not come back the next time the form opens. [what] names it as the
 * route's FormScreen does ("this case note").
 */
@Composable
fun DiscardDraftOnBack(draft: FormDraft, what: String, busy: Boolean = false) {
    val edits = LocalFormEdits.current ?: return
    var ask by rememberSaveable { mutableStateOf(false) }
    var leaving by remember { mutableStateOf(false) }
    val back = androidx.activity.compose.LocalOnBackPressedDispatcherOwner.current?.onBackPressedDispatcher
    androidx.activity.compose.BackHandler(enabled = edits.dirty && !edits.saving && !busy && !leaving) { ask = true }
    // 4.45.0: the typed text goes; the retry key of a send whose outcome is not known stays (FormDraft.discard).
    if (ask) Confirm(discardTitle(what), DISCARD_TEXT, DISCARD_YES, { draft.discard(); edits.dirty = false; leaving = true }, { ask = false }, no = DISCARD_NO)
    LaunchedEffect(leaving) {
        if (leaving) { back?.onBackPressed(); leaving = false }
    }
}
