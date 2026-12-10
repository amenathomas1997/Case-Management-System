package org.casemanagement.app

/**
 * How much of the server's lists the phone keeps for when there is no signal (4.27.0): the client
 * records most recently opened (at most [MAX_CLIENTS]), and nothing older than [MAX_AGE_MS]. The
 * keys are "cache.<account>.<what>", a client record being "cache.<account>.client.<id>".
 */
object CachePolicy {
    const val MAX_CLIENTS = 30
    const val MAX_AGE_MS = 14L * 24 * 60 * 60 * 1000
    private const val DAY_MS = 24L * 60 * 60 * 1000
    private val clientKey = Regex("""^cache\.\d+\.client\.\d+$""")

    fun isClientRecord(key: String) = clientKey.matches(key)

    /**
     * 4.45.0: whether a kept copy saved at [savedAt] may still be shown at [now]. The owner's one rule
     * for every device: at most [MAX_CLIENTS] client records, and nothing older than 14 days. (Copies
     * past it are removed at start-up; this refuses one in between.)
     */
    fun usable(savedAt: Long, now: Long, maxAgeMs: Long = MAX_AGE_MS): Boolean = savedAt > 0 && now - savedAt <= maxAgeMs && savedAt <= now + DAY_MS

    /**
     * The kept copies to remove, given when each was saved ([saved]: key to time in milliseconds;
     * 0 when it cannot be read). [checkAge] is false after an ordinary save, when only the number
     * of client records is held to the limit.
     */
    fun toDrop(saved: Map<String, Long>, now: Long, checkAge: Boolean = true, maxClients: Int = MAX_CLIENTS, maxAgeMs: Long = MAX_AGE_MS): Set<String> {
        val drop = mutableSetOf<String>()
        if (checkAge) {
            // Unreadable, too old, or dated more than a day ahead (a phone clock that was wrong).
            for ((k, at) in saved) if (at <= 0 || now - at > maxAgeMs || at > now + DAY_MS) drop.add(k)
        }
        saved.entries.filter { isClientRecord(it.key) && it.key !in drop }
            .sortedByDescending { it.value }
            .drop(maxClients)
            .forEach { drop.add(it.key) }
        return drop
    }
}

/**
 * 4.45.0: who may have anything written under "cache.<account>." (kept lists, a form's unsaved
 * draft, a retry key), with no Android in it so the unit tests run it. The rule: only the account
 * that is signed in now. After sign-out, another account's sign-in, a lost-phone wipe or an ended
 * session, a reply that arrives late writes nothing back to this phone (what an ended session
 * already kept stays, and is there again when the same account signs back in).
 */
object KeptWrites {
    private val ownerOfKey = Regex("""^cache\.(\d+)\..+""")

    /** The account that may have data kept now: the one signed in; 0 for nobody (signed out, wiped, the session ended). */
    fun account(userId: Int, signedIn: Boolean): Int = if (signedIn && userId > 0) userId else 0

    /** The account a kept key belongs to ("cache.<account>.<what>"); 0 when it is not such a key. */
    fun ownerOf(key: String): Int = ownerOfKey.find(key)?.groupValues?.get(1)?.toIntOrNull() ?: 0

    /** Whether [key] may be written for [owner] while [account] is the one signed in. */
    fun allowed(key: String, owner: Int, account: Int): Boolean = owner > 0 && owner == account && ownerOf(key) == owner

    /** Whether a kept draft ([stored], see ui/Drafts.kt) holds typed text, not only a retry key. */
    fun draftHasText(stored: String): Boolean = try {
        val f = org.json.JSONObject(stored).optJSONObject("fields")
        f != null && f.keys().asSequence().any { f.optString(it).isNotBlank() }
    } catch (e: Exception) { false }
}

/*
 * 4.45.0: more lists kept for reading with no signal, as the iPhone app keeps them: the notes still
 * to write (so Write it now works with no signal), the tracks hours can be logged on (so hours can be
 * kept offline), and the client list of each caseload chosen. They are kept under the same limits
 * and removed with the account, as every kept list is.
 */

/**
 * The name a plain read is kept under, or null for one that is not kept: notes_to_write and tracks
 * (asked with nothing else), and the client list asked for one caseload only (no search, no other
 * filter: those need the server).
 */
fun keptReadKey(action: String, query: Map<String, String>): String? = when {
    action == "notes_to_write" && query.isEmpty() -> "notes_to_write"
    action == "tracks" && query.isEmpty() -> "tracks"
    action == "clients" && query.containsKey("who") && query.keys.all { it == "who" || it == "with_filters" } -> "clients"
    else -> null
}

/** Whether a kept copy of [action] is said above the screens (the notes to write are shown under the Schedule's own notice). */
fun keptReadSaysSo(action: String): Boolean = action != "notes_to_write"

/** The client list's kept copy: one for each caseload asked for ("who"), so with no signal the caseload chosen still shows, never another one's list. */
fun caseloadCacheKey(action: String, query: Map<String, String>, cacheKey: String): String {
    if (action != "clients" || cacheKey != "clients" || !query.containsKey("who")) return cacheKey
    val who = query["who"].orEmpty().filter { it.isLetterOrDigit() || it == '-' || it == '_' }.take(40)
    return "clients.who." + who.ifEmpty { "all" }
}
