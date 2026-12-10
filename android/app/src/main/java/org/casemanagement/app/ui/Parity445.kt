package org.casemanagement.app.ui

/*
 * 4.45.0: small pieces shared by the screens brought level with the iPhone app.
 */

/**
 * A case note to show when a client's record opens (documentation review opens the client at the
 * flagged note, as the iPhone app does). Set just before navigating to "client/<id>"; the record
 * takes it once, for that client only, and it is gone after ten seconds if no record took it.
 */
object NoteFocus {
    private var clientId = 0
    private var noteId = 0
    private var at = 0L

    fun open(client: Int, note: Int, now: Long = System.currentTimeMillis()) { clientId = client; noteId = note; at = now }

    /** The note to show on [client]'s record, or 0; asked once. */
    fun take(client: Int, now: Long = System.currentTimeMillis()): Int {
        val n = if (client == clientId && now - at < 10_000) noteId else 0
        if (client == clientId) { clientId = 0; noteId = 0 }
        return n
    }
}
