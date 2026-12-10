package org.casemanagement.app.ui

import androidx.compose.foundation.ExperimentalFoundationApi
import androidx.compose.foundation.focusable
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.relocation.BringIntoViewRequester
import androidx.compose.foundation.relocation.bringIntoViewRequester
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.SideEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateMapOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalView
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.unit.dp
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewmodel.compose.viewModel
import androidx.navigation.NavHostController
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import org.casemanagement.app.AdminAction
import org.casemanagement.app.AdminField
import org.casemanagement.app.AdminFile
import org.casemanagement.app.AdminForm
import org.casemanagement.app.AdminItem
import org.casemanagement.app.AdminLink
import org.casemanagement.app.AdminPage
import org.casemanagement.app.AdminProof
import org.casemanagement.app.AdminRules
import org.casemanagement.app.Api
import org.casemanagement.app.ApiException
import org.casemanagement.app.BuildConfig
import org.casemanagement.app.MicrosoftSignIn
import org.casemanagement.app.PendingSave
import org.casemanagement.app.SaveOutcome
import org.casemanagement.app.parseAdminPage
import org.casemanagement.app.parseAdminProof
import org.casemanagement.app.parseAdminSections
import org.json.JSONObject
import java.time.LocalDate

/*
 * 4.45.0: Administration in the app. One list of sections (as the server sends it) and ONE screen
 * that draws any section from the server's blocks and sends any of its forms back, so every
 * administration page of the website works here, and one added later works with no new app.
 *
 * Kept nowhere: a section's answer and what is typed in it live in memory for the screen only (a
 * ViewModel, so a turned phone loses nothing; no draft, no offline copy, no saved state, no
 * clipboard, no log). The server's answer is dropped when the app locks and read again after it
 * unlocks; what was typed stays in memory meanwhile. A secret field starts empty, is sent only when
 * something is typed in it, and is emptied when its save returns. The proof's password is typed
 * each time and is gone when its request is sent.
 */

/** Where a link to a section leads, handed to the next screen in memory (never in the route, which the system may keep). */
object AdminNav {
    /**
     * 4.45.0: the numbers start from a different place each time the app starts ([base]). A screen
     * restored after Android ended the app still carries its old number in its route; a link opened
     * now can no longer be given that same number, so going Back to the restored screen reads its
     * section plainly (an unknown number is "no query") and never with another link's query.
     */
    private var next = base(System.currentTimeMillis())

    /** Where this run's numbers start: from the clock's seconds, in steps of 100 (more links than one run opens in a second), within a whole number. */
    fun base(nowMs: Long): Int = ((nowMs / 1000) % 20_000_000L).toInt() * 100
    private val waiting = LinkedHashMap<Int, Pair<Map<String, String>, String?>>()

    @Synchronized fun put(query: Map<String, String>, anchor: String?): Int {
        if (query.isEmpty() && anchor == null) return 0
        next++
        waiting[next] = query to anchor
        while (waiting.size > 40) waiting.remove(waiting.keys.first())
        return next
    }

    @Synchronized fun get(key: Int): Pair<Map<String, String>, String?> = waiting[key] ?: (emptyMap<String, String>() to null)

    /** The route of a section's screen; Software update has a screen of its own. */
    fun route(section: String, query: Map<String, String> = emptyMap(), anchor: String? = null): String =
        if (section == "update") "adminUpdate" else "adminSection/" + android.net.Uri.encode(section) + "?k=" + put(query, anchor)
}

const val ADMIN_FORM_WHAT = "what you typed in this administration section"
const val ADMIN_WAIT = "Please wait…"
const val ADMIN_LOADING = "Loading this section…"
const val SECRETS_CLEARED = "Secret fields were emptied: type them again before saving."

/* ---------- The proof of identity ---------- */

/** The "Confirm it is you" dialog's state: memory only. The password and the codes are never in it. */
class AdminProofState {
    var open by mutableStateOf(false)
        private set
    var why by mutableStateOf("")
        private set
    /** "password", then "code". */
    var step by mutableStateOf("password")
        private set
    var codeKind by mutableStateOf("authenticator")
        private set
    var microsoft by mutableStateOf(false)
        private set
    var notice by mutableStateOf<String?>(null)
        private set
    var error by mutableStateOf<String?>(null)
        private set
    var errors by mutableStateOf<Map<String, String>>(emptyMap())
        private set
    var presses by mutableIntStateOf(0)
        private set
    var busy by mutableStateOf(false)
        private set
    /** Each time it opens: its typed text starts empty. */
    var opened by mutableIntStateOf(0)
        private set
    /** "Thank you. You can make administration changes for the next 10 minutes.": said once. */
    var thanks by mutableStateOf<String?>(null)

    /** The app locked while the dialog was open: on unlock the server is asked where the proof stands. */
    var wasLocked = false
    /** "Email a new code" was chosen: the next password step asks for a new email. */
    private var resend = false
    private var onProved: ((AdminProof?) -> Unit)? = null
    private var onCancel: (() -> Unit)? = null
    private var onRefused: ((String) -> Unit)? = null

    /** Asks for the proof, saying [why]. [proved] sends what was waiting; [refused]: the server ended the session or turned it away. */
    fun ask(api: Api, why: String, proof: AdminProof?, proved: (AdminProof?) -> Unit, cancelled: () -> Unit, refused: (String) -> Unit) {
        this.why = why
        notice = null; error = null; errors = emptyMap(); busy = false; resend = false; wasLocked = false
        step = "password"
        if (proof != null) place(proof)
        onProved = proved; onCancel = cancelled; onRefused = refused
        opened++
        open = true
        // Nothing is known of the session (the app was locked since): the server is asked once whether a code is awaited.
        if (proof == null) comeBack(api)
    }

    /** The server's status decides where the dialog stands: at the code while one is awaited, else at the password. */
    private fun place(p: AdminProof) {
        codeKind = p.codeKind
        // Offered only when the server says this account can confirm with Microsoft.
        microsoft = p.microsoft
        val to = AdminRules.proofStep(p)
        if (to == "code") notice = AdminRules.codeWaitingNotice(p) else if (step == "code") notice = null
        step = to
    }

    /**
     * Coming back to the code: after the trip to the mail or authenticator app (and the app's own
     * unlock) the server is asked, once, whether the password step still waits for its code. If so
     * the code field is shown and the password is not typed again; if not, it starts at the password.
     * The app kept nothing for this: no password, no code, no id.
     */
    fun comeBack(api: Api) {
        if (!open || busy) return
        busy = true; error = null; errors = emptyMap()
        api.scope.launch {
            try {
                parseAdminProof(api.admin("admin_proof_status").optJSONObject("proof"))?.let { place(it) }
            } catch (e: ApiException) {
                // Not known: the password step is always possible.
                if (e.status == 401 || e.status == 403) { refused(e.message ?: "The server did not accept it. Nothing was changed."); launch { api.refreshMe() } }
                else { step = "password"; notice = null }
            } finally { busy = false }
        }
    }

    fun cancel() {
        if (busy) return
        open = false
        val c = onCancel
        clear()
        c?.invoke()
    }

    private fun clear() { onProved = null; onCancel = null; onRefused = null }

    /** Back to the password step (a new emailed code needs it; so does a code with no tries left). [newEmail]: a new code is to be emailed. */
    fun startAgain(say: String?, newEmail: Boolean = false) { step = "password"; notice = say; error = null; errors = emptyMap(); resend = newEmail }

    /** A problem found before anything is sent. */
    fun local(field: String?, message: String) {
        errors = if (field == null) emptyMap() else mapOf(field to message)
        error = message; presses++
    }

    private fun proved(r: JSONObject) {
        thanks = r.optString("message").ifEmpty { "Thank you. You can now make administration changes." }
        open = false
        val p = onProved
        clear()
        p?.invoke(parseAdminProof(r.optJSONObject("proof")))
    }

    private fun refused(message: String) {
        open = false
        val r = onRefused
        clear()
        r?.invoke(message)
    }

    private fun failed(e: ApiException, api: Api, microsoftTry: Boolean) {
        val fields = e.reply?.optJSONObject("errors")
        when {
            e.network -> { errors = emptyMap(); error = (e.message ?: Api.NO_CONNECTION) + " Nothing was changed."; presses++ }
            // The server signed the account out (too many wrong passwords): the app goes to Sign in.
            (e.status == 403 && !microsoftTry) || e.status == 401 -> { refused(e.message ?: "The server did not accept it. Nothing was changed."); api.scope.launch { api.refreshMe() } }
            // Locked for a while (too many wrong codes or passwords, or too many tries): said on the screen, and the dialog closes.
            e.status == 429 -> refused(e.message ?: "Too many tries. Wait, then try again. Nothing was changed.")
            else -> {
                errors = if (fields == null) emptyMap() else fields.keys().asSequence().associateWith { fields.optString(it) }
                error = e.message; presses++
                val noTries = e.reply?.has("tries_left") == true && e.reply.optInt("tries_left") <= 0
                // The password step was undone (no tries left) or ran out: back to it.
                if (step == "code" && (errors.containsKey("password") || noTries)) { step = "password"; notice = null }
            }
        }
    }

    /** The password step. [password] is used for this one request and kept nowhere. */
    fun sendPassword(api: Api, password: String) {
        if (busy) return
        busy = true; error = null; errors = emptyMap()
        api.scope.launch {
            try {
                val r = api.admin("admin_proof", body = AdminRules.passwordBody(password, resend))
                resend = false
                if (r.optBoolean("proved")) proved(r)
                else { codeKind = r.optString("code_kind").ifEmpty { codeKind }; notice = r.optString("message").ifEmpty { null }; step = "code" }
            } catch (e: ApiException) { failed(e, api, microsoftTry = false) } finally { busy = false }
        }
    }

    fun sendCode(api: Api, code: String) {
        if (busy) return
        busy = true; error = null; errors = emptyMap()
        api.scope.launch {
            try {
                val r = api.admin("admin_proof", body = JSONObject().put("code", code))
                if (r.optBoolean("proved")) proved(r) else { error = r.optString("message").ifEmpty { "Enter the 6-digit code." }; presses++ }
            } catch (e: ApiException) { failed(e, api, microsoftTry = false) } finally { busy = false }
        }
    }

    /** The answer to "Confirm with Microsoft": the one-time code and its verifier, used once. */
    fun sendMicrosoft(api: Api, code: String, verifier: String) {
        if (busy || !open) return
        busy = true; error = null; errors = emptyMap()
        api.scope.launch {
            try {
                val r = api.admin("admin_proof", body = JSONObject().put("microsoft_code", code).put("code_verifier", verifier))
                if (r.optBoolean("proved")) proved(r) else { error = r.optString("message").ifEmpty { "Microsoft did not confirm it. Nothing was changed." }; presses++ }
            } catch (e: ApiException) { failed(e, api, microsoftTry = true) } finally { busy = false }
        }
    }
}

/**
 * "Confirm it is you": why, the password (typed each time: a plain remember, so it is in no saved
 * state, and emptied as it is sent), then the 6-digit code; or the account's Microsoft sign-in.
 */
@Composable
fun AdminProofDialog(api: Api, s: AdminProofState) {
    val view = LocalView.current
    val thanks = s.thanks
    LaunchedEffect(thanks) { if (thanks != null) { announce(view, thanks); s.thanks = null } }
    if (!s.open) return
    val context = LocalContext.current
    key(s.opened) {
        var password by remember { mutableStateOf("") }
        var code by remember { mutableStateOf("") }
        val locked = LocalAppLocked.current
        // Locked: what was typed here is emptied. Unlocked again (back from the mail or authenticator app):
        // the server says whether the code is still awaited, and the dialog stands at the code or at the password.
        LaunchedEffect(locked) {
            if (locked) { password = ""; code = ""; s.wasLocked = true }
            else if (s.wasLocked) { s.wasLocked = false; s.comeBack(api) }
        }
        val codeFocus = remember { FocusRequester() }
        LaunchedEffect(s.step) {
            password = ""; code = ""
            if (s.step == "code") { delay(200); try { codeFocus.requestFocus() } catch (e: IllegalStateException) { /* not placed yet */ } }
        }
        // The answer to "Confirm with Microsoft" arrives from the activity (MicrosoftSignIn.received), once.
        // 4.45.0: an answer that arrives while the app is locked waits for the unlock: nothing of administration is
        // sent from behind the lock, and the proof it earns starts after the lock dropped the last one.
        val answer = MicrosoftSignIn.proofAnswer
        LaunchedEffect(answer, locked) {
            if (answer != null && !locked) { MicrosoftSignIn.proofAnswer = null; s.sendMicrosoft(api, answer.first, answer.second) }
        }
        val cancelled = MicrosoftSignIn.proofCancelled
        LaunchedEffect(cancelled) { if (cancelled) MicrosoftSignIn.proofCancelled = false }
        fun startMicrosoft() {
            val verifier = MicrosoftSignIn.newVerifier()
            val state = MicrosoftSignIn.newState()
            val url = MicrosoftSignIn.startUrl(api.base, BuildConfig.SSO_SCHEME, MicrosoftSignIn.challenge(verifier), state)
            MicrosoftSignIn.proofAnswer = null; MicrosoftSignIn.proofCancelled = false
            MicrosoftSignIn.pending = MicrosoftSignIn.Pending(verifier, state, "", proof = true)
            MicrosoftSignIn.leftApp = false
            if (url == null || !openSignInBrowser(context, url)) {
                MicrosoftSignIn.clear()
                s.local(null, "No browser on this phone can open the website.")
            }
        }
        fun submit() {
            if (s.step == "password") {
                if (password.isEmpty()) { s.local("password", "Enter your account password."); return }
                val typed = password
                password = ""
                s.sendPassword(api, typed)
            } else {
                if (!codeReady(code)) { s.local("code", "Enter the 6-digit code first."); return }
                val typed = code.filter { it.isDigit() }
                code = ""
                s.sendCode(api, typed)
            }
        }
        AlertDialog(
            onDismissRequest = { s.cancel() }, discardWhat = "this confirmation", busy = s.busy,
            title = { Text(AdminRules.PROOF_TITLE, modifier = Modifier.semantics { heading() }) },
            text = {
                Column(Modifier.verticalScroll(rememberScrollState())) {
                    Text(s.why)
                    NoticeText(s.notice)
                    if (s.step == "password") {
                        Field("Your account password", password, { password = it }, password = true, required = true, autofill = Fill.Password,
                            autoCorrect = false, error = s.errors["password"])
                        ErrorText(s.error, focusKey = s.presses)
                        if (s.microsoft) SecondaryButton("Confirm with Microsoft instead", enabled = !s.busy) { startMicrosoft() }
                    } else {
                        Field("6-digit code", code, { code = codeInput(it) }, hint = if (s.codeKind == "email") "from the email just sent to you" else "from your authenticator app",
                            keyboard = KeyboardType.NumberPassword, required = true, autofill = Fill.Code, autoCorrect = false, error = s.errors["code"],
                            modifier = Modifier.focusRequester(codeFocus))
                        ErrorText(s.error, focusKey = s.presses)
                        if (s.codeKind == "email") SecondaryButton("Email a new code", enabled = !s.busy) { s.startAgain("To have a new code emailed, enter your password again. Codes sent earlier no longer work.", newEmail = true) }
                        SecondaryButton("Start again with the password", enabled = !s.busy) { s.startAgain(null) }
                    }
                }
            },
            confirmButton = { TextButton(enabled = !s.busy, onClick = { submit() }) { Text(if (s.busy) "Checking…" else if (s.step == "password") "Continue" else "Confirm") } },
            dismissButton = { TextButton(enabled = !s.busy, onClick = { s.cancel() }) { Text("Cancel") } },
        )
    }
}

/* ---------- The list of sections ---------- */

@Composable
fun AdminHomeScreen(api: Api, nav: NavHostController) {
    val context = LocalContext.current
    val state = rememberLoaded(api.userId) { parseAdminSections(api.admin("admin_sections")) }
    // The list is dropped while the app is locked and read again after (never shown from an old copy).
    val locked = LocalAppLocked.current
    LaunchedEffect(locked) { if (locked) state.data = null else if (state.data == null && !state.loading) state.reload() }
    var error by remember { mutableStateOf<String?>(null) }
    if (!AdminRules.entryShown(api.permsLoaded, api.perms)) {
        Page { Text("Your account does not have the Administration permission. Ask an administrator if you need it.") }
        return
    }
    Show(state, "administration") { home ->
        Page {
            ErrorText(error)
            Text("Everything an administrator changes on the website can be changed here. A step that changes who can sign in, or what the system runs, first asks you to confirm it is you.")
            home.groups.forEach { (group, sections) ->
                if (group.isNotBlank()) Heading(group)
                sections.forEach { s ->
                    val started = if (s.id == "update" && api.adminUpdateStarted != null) "An install was started from this phone: open this to hear what happened" else null
                    ListRow(listOfNotNull(s.title, s.summary.takeIf { it.isNotBlank() }, started), action = "open it", onClick = { nav.navigate(AdminNav.route(s.id)) })
                }
            }
            if (home.websiteOnly.isNotEmpty()) {
                Heading("Done on the website")
                home.websiteOnly.forEach { w ->
                    val url = w.url
                    if (url == null) ListRow(listOf(w.title, w.reason))
                    else ListRow(listOf(w.title, w.reason), action = OPEN_SITE_ACTION, onClick = { error = openAdminUrl(api, context, url) })
                }
            }
        }
    }
}

/** Opens a link an administration page gave; the error to show when it cannot, or null. */
fun openAdminUrl(api: Api, context: android.content.Context, url: String): String? = when (AdminRules.linkKind(url, api.base)) {
    "web" -> if (openInAppBrowser(context, url.trim())) null else "No browser on this phone can open the website."
    "other" -> if (openLink(context, android.content.Intent(android.content.Intent.ACTION_VIEW, android.net.Uri.parse(url.trim())))) null else "No app on this phone can open that link."
    else -> "That link cannot be opened from the app. Open the page on the website."
}

/* ---------- One section ---------- */

/** One section's screen, in memory only (see the note at the top of this file). */
class AdminSectionModel : ViewModel() {
    var started = false
    var section by mutableStateOf("")
    var query by mutableStateOf<Map<String, String>>(emptyMap())
    var page by mutableStateOf<AdminPage?>(null)
    var loading by mutableStateOf(false)
    var loadError by mutableStateOf<String?>(null)
    /** Each time a page is shown anew: the heading a save pointed to takes focus then. */
    var loads by mutableIntStateOf(0)
    var slowLoads by mutableIntStateOf(0)
    var focusAnchor by mutableStateOf<String?>(null)
    /** What the person typed or chose, by field id. Memory only. */
    val entered = mutableStateMapOf<String, Any>()
    var errors by mutableStateOf<Map<String, String>>(emptyMap())
    var error by mutableStateOf<String?>(null)
    /** The form the error summary belongs to (null: the page's own, shown at the top). */
    var errorForm by mutableStateOf<String?>(null)
    var errorPresses by mutableIntStateOf(0)
    var notice by mutableStateOf<String?>(null)
    /**
     * 4.45.0: a save's confirmation is to be read with the heading [load] will move to, once the
     * section is read again. Until then it is not shown at the top (it was read there, and then
     * again with the heading).
     */
    var pendingAnchor by mutableStateOf<String?>(null)
    var arrival by mutableStateOf<String?>(null)
    /** The button being sent: its form's id and its label. */
    var busy by mutableStateOf<String?>(null)
    var confirm by mutableStateOf<Pair<AdminForm, AdminAction>?>(null)
    /** A step done on the website: its name, why, and the page to open. */
    var website by mutableStateOf<Triple<String, String, String?>?>(null)
    /** No answer came to a save: reading the section again is offered. */
    var offerReload by mutableStateOf(false)
    var askReload by mutableStateOf(false)
    /** The permission was taken away: said on the screen Administration was opened from. */
    var leave by mutableStateOf<String?>(null)
    /** The answer was dropped because the app locked: read again on unlock. */
    var dropped = false
    val proofUi = AdminProofState()
    private var proof: AdminProof? = null
    private var proofAt = 0L
    private var pending: PendingSave? = null

    private fun noteProof(p: AdminProof?) { if (p != null) { proof = p; proofAt = android.os.SystemClock.elapsedRealtime() } }

    fun busyKey(form: AdminForm, action: AdminAction): String = form.id + "/" + action.label

    /** Reads the section. [keepNotice]: a save's confirmation stays; [anchor]: the heading to move to. */
    fun load(api: Api, keepNotice: Boolean = false, anchor: String? = null) {
        if (loading) return
        loading = true; loadError = null
        pendingAnchor = anchor
        val s = section
        val q = query
        // 4.45.0: "Finished loading" follows only a first read (nothing was shown), never a read again after a save.
        val first = page == null
        val began = android.os.SystemClock.uptimeMillis()
        api.scope.launch {
            try {
                val body = JSONObject().put("section", s)
                if (q.isNotEmpty()) body.put("query", JSONObject().also { o -> q.forEach { (k, v) -> o.put(k, v) } })
                val p = parseAdminPage(api.admin("admin_section", body = body), s, q)
                page = p
                noteProof(p.proof)
                focusAnchor = anchor?.takeIf { it in p.anchors }
                if (!keepNotice) notice = p.messages.filter { it.type != "error" }.joinToString(" ") { it.text }.ifEmpty { null }
                arrival = p.messages.filter { it.type == "error" }.joinToString(" ") { it.text }.ifEmpty { null }
                loads++
                if (LoadWords.saysFinished(first, android.os.SystemClock.uptimeMillis() - began >= SLOW_LOAD_MS, ok = true)) slowLoads++
            } catch (e: ApiException) {
                loadError = e.message
                // The permission may have been taken away: `me` is read again, so the entry goes if it was.
                if (e.status == 403) launch { api.refreshMe() }
            } finally { loading = false; pendingAnchor = null }
        }
    }

    /** The app locked: the server's answer is dropped (read again on unlock). What was typed stays in memory. */
    fun lock() {
        // The proof of identity ends with the lock (Api.dropAdminProof): it is asked again.
        proof = null
        if (page == null || busy != null) return
        page = null; dropped = true
    }

    private fun fail(form: AdminForm?, message: String, fields: Map<String, String> = emptyMap()) {
        error = message; errorForm = form?.id; errors = fields; errorPresses++
    }

    /** Empties the secret and file fields of [form]; true when something typed was emptied. */
    private fun clearSecrets(form: AdminForm): Boolean {
        val ids = form.fields.filter { it.isSecret || it.isFile }.map { it.id }.filter { entered.containsKey(it) }
        ids.forEach { entered.remove(it) }
        return ids.isNotEmpty()
    }

    /** A button was pressed. [blocked]: a date or time box of its form holds text it could not read. */
    fun press(api: Api, form: AdminForm, action: AdminAction, blocked: String?) {
        if (busy != null || loading || action.disabled) return
        error = null; errorForm = null; errors = emptyMap(); offerReload = false
        if (action.websiteOnly || form.websiteOnly) {
            website = Triple(action.label, action.reason ?: AdminRules.WEBSITE_STEP, action.url ?: form.url)
            return
        }
        if (blocked != null) { fail(form, blocked); return }
        if (form.isFilter) {
            // A filter: the section is read again with the form's values as its query.
            if (form.section.isNotEmpty()) section = form.section
            query = AdminRules.filterQuery(form, action, entered.toMap())
            notice = null
            load(api)
            return
        }
        // A destructive step always asks first, in the server's words when it sent them.
        if (action.confirm != null || action.danger) { confirm = form to action; return }
        begin(api, form, action)
    }

    /** Builds the request from what is typed now, and sends it (after the proof of identity when the step needs one). */
    fun begin(api: Api, form: AdminForm, action: AdminAction) {
        if (busy != null) return
        val p = PendingSave(form, action, AdminRules.saveBody(form, action, entered.toMap()))
        if (AdminRules.askProofFirst(action, proof, proofAt, android.os.SystemClock.elapsedRealtime())) askProof(api, p, null)
        else send(api, p, p.body)
    }

    private fun askProof(api: Api, p: PendingSave, serverMessage: String?) {
        pending = p
        proofUi.ask(api, AdminRules.proofWhy(serverMessage, proof), proof,
            proved = { np ->
                noteProof(np)
                val waiting = pending
                val body = waiting?.takeForRetry()
                // Sent once more, exactly as it was built when the button was pressed: nothing is typed again.
                if (waiting != null && body != null) send(api, waiting, body) else pending = null
            },
            cancelled = { pending = null; notice = AdminRules.PROOF_CANCELLED },
            refused = { message -> pending = null; fail(null, message) })
    }

    private fun send(api: Api, p: PendingSave, body: JSONObject) {
        val form = p.form
        busy = p.action?.let { busyKey(form, it) } ?: form.id
        api.scope.launch {
            val out = try {
                AdminRules.outcome(api.admin("admin_save", body = body, waitMs = AdminRules.saveWaitMs(form.section)), 200, false, "", section, query)
            } catch (e: ApiException) {
                AdminRules.outcome(e.reply, e.status, e.network, e.message ?: "The server did not accept it. Nothing was saved.", section, query)
            }
            busy = null
            when (out) {
                is SaveOutcome.Saved -> {
                    pending = null
                    noteProof(out.proof)
                    // The saved form shows the server's values again; a secret typed in it is gone with the rest.
                    AdminRules.withoutForm(form, entered.toMap()).let { kept -> entered.keys.toList().filter { it !in kept }.forEach { entered.remove(it) } }
                    error = null; errorForm = null; errors = emptyMap()
                    notice = out.message
                    val shown = out.page
                    val next = out.next
                    if (shown != null) {
                        // The page answered by drawing itself (what a database upgrade did, a connection test's results).
                        page = shown; focusAnchor = null; arrival = null; loads++
                    } else {
                        if (next != null) { section = next.section; query = next.query }
                        load(api, keepNotice = true, anchor = next?.anchor)
                    }
                }
                is SaveOutcome.Refused -> {
                    pending = null
                    noteProof(out.proof)
                    val cleared = clearSecrets(form)
                    fail(form, out.summary + if (cleared) " $SECRETS_CLEARED" else "", AdminRules.fieldErrors(form, out.errors))
                }
                is SaveOutcome.NeedsProof -> {
                    noteProof(out.proof)
                    if (p.retried) { pending = null; fail(form, out.message + " It was not sent again. Press the button again to confirm it is you once more.") }
                    else askProof(api, p, out.message)
                }
                is SaveOutcome.Website -> { pending = null; website = Triple(p.action?.label ?: "This step", out.message, out.url) }
                is SaveOutcome.Leave -> { pending = null; leave = out.message; launch { api.refreshMe() } }
                is SaveOutcome.Unknown -> {
                    pending = null
                    val cleared = clearSecrets(form)
                    // Nothing typed that reading again would replace (a tick and a button): read it now, as the server has it.
                    val typed = entered.keys.any { id -> entered[id] is String || entered[id] is List<*> }
                    if (!typed) {
                        entered.clear()
                        fail(null, "No answer came from the server, so it is not known whether this was done. It was not sent again. The section below was read again: check it before trying again.")
                        load(api, keepNotice = true)
                    } else {
                        offerReload = true
                        fail(form, out.message + if (cleared) " $SECRETS_CLEARED" else "")
                    }
                }
            }
        }
    }

    /** Reads the section again as the server has it now: what was typed in it is replaced. */
    fun readAgain(api: Api) {
        entered.clear(); errors = emptyMap(); error = null; errorForm = null; offerReload = false; notice = null
        load(api)
    }
}

/** What the renderer needs to act: the screen's state, and how to open a link. */
private class AdminCtx(val api: Api, val m: AdminSectionModel, val open: (AdminLink) -> Unit)

@Composable
fun AdminSectionScreen(api: Api, nav: NavHostController, section: String, navKey: Int) {
    val m: AdminSectionModel = viewModel()
    val context = LocalContext.current
    val view = LocalView.current
    val edits = LocalFormEdits.current
    LaunchedEffect(Unit) {
        if (!m.started) {
            m.started = true
            val (query, anchor) = AdminNav.get(navKey)
            m.section = section; m.query = query
            m.load(api, anchor = anchor)
        }
    }
    // Dropped while locked, read again on unlock: an administration screen is never shown from an old copy.
    val locked = LocalAppLocked.current
    LaunchedEffect(locked) {
        if (locked) m.lock()
        else if (m.dropped) { m.dropped = false; m.load(api, keepNotice = true) }
    }
    ScreenTitle(m.page?.title?.takeIf { it.isNotBlank() })
    // Back asks before discarding what is typed (the route is in FormScreen), and says a save is still going.
    SideEffect { if (m.busy == null) edits?.dirty = m.entered.isNotEmpty() }
    HoldBackWhileSaving(m.busy != null)
    // 4.45.0 (W2-4): a wait is on the status line for as long as it lasts, and leaves it when it is over.
    LaunchedEffect(m.busy) {
        if (m.busy == null) return@LaunchedEffect
        delay(BUSY_ANNOUNCE_AFTER_MS); announce(view, ADMIN_WAIT, wait = true)
        try { kotlinx.coroutines.awaitCancellation() } finally { Spoken.over(ADMIN_WAIT) }
    }
    // 4.45.0: a first read that takes a while is said as it goes on, and then that it finished: once each.
    val waiting = m.loading && m.page == null
    LaunchedEffect(waiting) {
        if (!waiting) return@LaunchedEffect
        delay(SLOW_LOAD_MS); announce(view, ADMIN_LOADING, wait = true)
        try { kotlinx.coroutines.awaitCancellation() } finally { Spoken.over(ADMIN_LOADING) }
    }
    Announce(if (m.slowLoads > 0) "Finished loading." else null, key = m.slowLoads)
    val leave = m.leave
    LaunchedEffect(leave) {
        if (leave != null) { m.leave = null; edits?.dirty = false; Flash.pending = leave; if (!nav.popBackStack("more", false)) nav.popBackStack() }
    }
    val ctx = remember(m) {
        AdminCtx(api, m) { link ->
            val to = link.section
            val url = link.url
            if (to != null) nav.navigate(AdminNav.route(to, link.query, link.anchor))
            else if (url != null) openAdminUrl(api, context, url)?.let { m.error = it; m.errorForm = null; m.errorPresses++ }
        }
    }
    Page {
        val p = m.page
        // A confirmation is shown, and read, with the heading the save pointed to; otherwise here at the top.
        if (m.focusAnchor == null && m.pendingAnchor == null) NoticeText(m.notice)
        ErrorText(m.arrival, takeFocus = false)
        if (m.errorForm == null) ErrorText(m.error, focusKey = m.errorPresses)
        if (m.offerReload) SecondaryButton("Read this section again from the server") { if (m.entered.isEmpty()) m.readAgain(api) else m.askReload = true }
        when {
            p != null -> AdminItems(p.blocks, ctx, null)
            m.loading || (m.loadError == null) -> Loading("this section")
            else -> {
                ErrorText(m.loadError, takeFocus = false)
                SecondaryButton("Try again") { m.load(api) }
            }
        }
    }
    m.confirm?.let { (form, action) ->
        // 4.45.0: the question names what the button acts on (its row, or the heading above it) when the button itself does not.
        Confirm(AdminRules.confirmTitle(action, m.page?.let { AdminRules.formAbout(it.blocks, form.id) }), action.confirm ?: "Check that this is what you mean to do: it may not be possible to undo it.", action.label,
            { m.begin(api, form, action) }, { m.confirm = null })
    }
    m.website?.let { (title, text, url) ->
        if (url == null) Confirm(title, text, "OK", { }, { m.website = null }, no = "Close")
        else Confirm(title, text, AdminRules.OPEN_WEBSITE, { openAdminUrl(api, context, url)?.let { m.error = it; m.errorForm = null; m.errorPresses++ } }, { m.website = null })
    }
    if (m.askReload) Confirm("Read the section again?", "What you typed in this section is replaced by what the server has now.", "Read it again",
        { m.readAgain(api) }, { m.askReload = false }, no = "Keep what I typed")
    AdminProofDialog(api, m.proofUi)
}

/** The blocks of a page, or the items of [form], top to bottom. */
@Composable
private fun AdminItems(items: List<AdminItem>, c: AdminCtx, form: AdminForm?) {
    items.forEach { item ->
        when (item) {
            is AdminItem.Heading -> AdminHeading(item, c)
            is AdminItem.Text -> Text(item.text, modifier = Modifier.padding(vertical = 4.dp))
            is AdminItem.Link -> ListRow(listOf(item.link.label), action = if (item.link.section != null) "open it" else OPEN_SITE_ACTION, onClick = { c.open(item.link) })
            is AdminItem.Table -> AdminTable(item, c)
            is AdminItem.Form -> AdminFormView(item.form, c)
            is AdminItem.Input -> if (form != null) AdminFieldView(item.field, c.m)
        }
    }
}

/**
 * A section or group title: a heading. The one a save pointed to takes focus once the page is
 * shown again, and is read with the save's confirmation (shown just above it), so the result is
 * heard once, where the person now is.
 */
@OptIn(ExperimentalFoundationApi::class)
@Composable
private fun AdminHeading(h: AdminItem.Heading, c: AdminCtx) {
    val m = c.m
    val target = h.anchor != null && h.anchor == m.focusAnchor
    val notice = m.notice
    val focus = remember { FocusRequester() }
    val bring = remember { BringIntoViewRequester() }
    if (target) {
        // 4.45.0 (W2-5): seen here; for a screen reader the heading below carries the same words in its description, so this
        // copy is not a stop of its own (one result, one stop, one set of words).
        if (notice != null) Surface(color = MaterialTheme.colorScheme.primaryContainer, modifier = Modifier.fillMaxWidth().padding(vertical = 6.dp).clearAndSetSemantics { }) {
            Text(notice, color = MaterialTheme.colorScheme.onPrimaryContainer, modifier = Modifier.padding(12.dp))
        }
        LaunchedEffect(m.loads) {
            delay(400)
            try { bring.bringIntoView(); focus.requestFocus(); ScreenFocus.claim() } catch (e: IllegalStateException) { /* not placed yet */ }
        }
    }
    Text(
        h.text,
        style = if (h.level <= 2) MaterialTheme.typography.titleMedium else MaterialTheme.typography.titleSmall,
        fontWeight = FontWeight.SemiBold,
        modifier = Modifier.padding(top = 12.dp, bottom = 4.dp).bringIntoViewRequester(bring)
            .let { if (target) it.focusRequester(focus).focusRing().focusable() else it }
            .semantics { heading(); if (target && notice != null) contentDescription = "$notice ${h.text}" },
    )
}

/** A table as a list: each row's text is one stop, and its links and buttons are the next stops (each already names the row). */
@Composable
private fun AdminTable(t: AdminItem.Table, c: AdminCtx) {
    if (t.caption.isNotBlank()) Heading("${t.caption} (${t.rows.size})")
    if (t.rows.isEmpty()) Text("Nothing is listed here.")
    t.rows.forEach { row ->
        if (row.lines.isNotEmpty()) ListRow(row.lines)
        row.links.forEach { l -> SecondaryButton(l.label) { c.open(l) } }
        row.forms.forEach { f -> AdminFormView(f, c) }
    }
}

/** One form: its error summary (the one that takes focus), its fields and notes in order, then its buttons. */
@Composable
private fun AdminFormView(form: AdminForm, c: AdminCtx) {
    val m = c.m
    // Its date and time boxes stop only its own buttons.
    TypedScope {
        val entries = LocalTypedEntries.current
        if (m.errorForm == form.id) ErrorText(m.error, focusKey = m.errorPresses)
        AdminItems(form.items, c, form)
        form.actions.forEach { a ->
            val website = a.websiteOnly || form.websiteOnly
            val sending = m.busy == m.busyKey(form, a)
            AdminButton(if (sending) ADMIN_WAIT else if (website) AdminRules.websiteLabel(a.label) else a.label, a.style,
                enabled = !a.disabled && m.busy == null && !m.loading) {
                val blocked = if (website) null else entries.blocking()
                if (blocked != null) entries.showAll()
                m.press(c.api, form, a, blocked)
            }
        }
    }
}

/** A form's button: filled for the main step, outlined otherwise, in the error colour for a destructive one. */
@Composable
private fun AdminButton(label: String, style: String, enabled: Boolean, onClick: () -> Unit) {
    val modifier = Modifier.fillMaxWidth().padding(vertical = 4.dp).heightIn(min = 48.dp).focusRing(round = true)
    when (style) {
        "primary" -> Button(onClick = onClick, enabled = enabled, modifier = modifier) { Text(label) }
        "danger" -> OutlinedButton(onClick = onClick, enabled = enabled, modifier = modifier,
            colors = ButtonDefaults.outlinedButtonColors(contentColor = MaterialTheme.colorScheme.error)) { Text(label) }
        else -> OutlinedButton(onClick = onClick, enabled = enabled, modifier = modifier) { Text(label) }
    }
}

private fun isoDate(s: String?): LocalDate? = try { s?.takeIf { it.isNotBlank() }?.let { LocalDate.parse(it.take(10)) } } catch (e: Exception) { null }

/**
 * One field, by its type. Its label is the server's; its help is part of the label (no stop of its
 * own); its error is the server's for this field id, read with the field.
 */
@Composable
private fun AdminFieldView(f: AdminField, m: AdminSectionModel) {
    val error = m.errors[f.id] ?: f.error
    val hint = AdminRules.hint(f)
    val entered = m.entered
    fun set(v: Any) { entered[f.id] = v }
    if (f.readOnly) {
        // Shown, not changed.
        val shown = when {
            f.isSecret -> AdminRules.secretNote(f.stored) ?: "Not shown"
            f.type == "toggle" -> if (f.checked) "Yes" else "No"
            f.type == "choice" && f.multiple -> f.options.filter { it.value in f.values }.joinToString(", ") { it.shown }.ifEmpty { "None" }
            f.type == "choice" -> f.options.firstOrNull { it.value == f.value }?.shown ?: f.value.ifEmpty { "None" }
            f.type == "date" -> dayText(f.value).ifEmpty { "None" }
            else -> f.value.ifEmpty { "None" }
        }
        ListRow(listOfNotNull("${f.label}: $shown", hint, "This cannot be changed here."))
        return
    }
    when (f.type) {
        "toggle" -> Tick(fieldLabelText(f.label, hint, f.required), AdminRules.ticked(f, entered), error = error) { set(it) }
        "choice" -> if (f.multiple) {
            val picked = AdminRules.picked(f, entered)
            Text(fieldLabelText(f.label, hint, f.required) + (error?.let { ". Error: $it" } ?: ""),
                color = if (error != null) MaterialTheme.colorScheme.error else MaterialTheme.colorScheme.onSurface, modifier = Modifier.padding(top = 8.dp))
            // 4.45.0 (1.3.1, 3.3.1): each box says the field it belongs to ("Reminder days: Monday") and carries the
            // field's error, so a box reached on its own (from the error summary) still says which field and what is wrong.
            f.options.forEach { o ->
                val option = listOfNotNull(o.shown, o.help).joinToString(", ")
                if (!o.disabled || o.value in picked) Tick(option, o.value in picked, error = error, spoken = AdminRules.tickSpoken(f.label, option, f.required), showError = false) { on ->
                    set(if (on) (picked + o.value).distinct() else picked - o.value)
                }
            }
        } else {
            val value = AdminRules.text(f, entered)
            Choice(listOfNotNull(f.label, hint?.let { "($it)" }).joinToString(" "), value,
                f.options.filter { !it.disabled || it.value == value }.map { it.value to it.shown.ifEmpty { "None" } }, error = error, required = f.required) { set(it) }
        }
        "date" -> DateField(f.label, AdminRules.text(f, entered), { set(it) }, required = f.required, extra = hint,
            range = DateRange(isoDate(f.min), isoDate(f.max)), error = error)
        "time" -> TimeField(f.label, AdminRules.text(f, entered), { set(it) }, required = f.required, extra = hint, error = error)
        "datetime" -> {
            // One value to the server ("2026-12-08T14:30"), typed as a date box and a time box.
            val value = AdminRules.text(f, entered)
            val day = value.substringBefore('T', value).take(10)
            // 4.45.0: a time typed before the date is held here until the date is there (it emptied again, with nothing said).
            // Held in memory only (an administration answer is never put in saved state): a time typed before the date waits here.
            var heldTime by remember(f.id) { mutableStateOf("") }
            val time = value.substringAfter('T', "").take(5).ifEmpty { heldTime }
            DateField(f.label + ", date", day, { d -> if (d.isEmpty()) heldTime = time; set(AdminRules.dateTime(d, time)) }, required = f.required, extra = hint, error = error)
            TimeField(f.label + ", time", time, { t -> heldTime = t; set(AdminRules.dateTime(day, t)) }, required = f.required)
        }
        "file" -> AdminFileField(f, m, error, hint)
        "secret" -> Field(f.label, entered[f.id] as? String ?: "", { set(it) }, hint = hint, error = error, password = true, required = f.required, autoCorrect = false)
        "multiline" -> Field(f.label, AdminRules.text(f, entered), { set(it) }, hint = hint, error = error, singleLine = false, minLines = 3, valueLang = f.lang, required = f.required)
        else -> {
            val keyboard = when {
                f.type == "number" -> if ((f.min ?: "").startsWith("-")) KeyboardType.Text else if ((f.step ?: "1").contains('.') || f.step == "any") KeyboardType.Decimal else KeyboardType.Number
                f.type == "colour" -> KeyboardType.Ascii
                f.format == "email" -> KeyboardType.Email
                f.format == "tel" -> KeyboardType.Phone
                f.format == "url" -> KeyboardType.Uri
                f.format == "digits" -> KeyboardType.Number
                f.format == "decimal" -> KeyboardType.Decimal
                else -> KeyboardType.Text
            }
            Field(f.label, AdminRules.text(f, entered), { v -> set(f.maxLength?.let { v.take(it) } ?: v) }, hint = hint, error = error, keyboard = keyboard,
                valueLang = f.lang, required = f.required, autoCorrect = keyboard == KeyboardType.Text)
        }
    }
}

/** A file field: one button that says what is chosen. The file is read into memory and sent once with its form. */
@Composable
private fun AdminFileField(f: AdminField, m: AdminSectionModel, error: String?, hint: String?) {
    val context = LocalContext.current
    val edits = LocalFormEdits.current
    var problem by remember { mutableStateOf<String?>(null) }
    var reading by remember { mutableStateOf(false) }
    val scope = rememberCoroutineScope()
    val chosen = m.entered[f.id] as? AdminFile
    val picker = androidx.activity.compose.rememberLauncherForActivityResult(androidx.activity.result.contract.ActivityResultContracts.GetContent()) { uri ->
        if (uri == null) return@rememberLauncherForActivityResult
        // 4.45.0: read off the main thread (up to 5 MB), so the screen and TalkBack do not stall meanwhile.
        reading = true
        scope.launch {
            try {
                val read = kotlinx.coroutines.withContext(kotlinx.coroutines.Dispatchers.IO) {
                    val bytes = context.contentResolver.openInputStream(uri)?.use { input ->
                        val out = java.io.ByteArrayOutputStream()
                        val buf = ByteArray(64 * 1024)
                        while (true) {
                            val n = input.read(buf); if (n < 0) break
                            out.write(buf, 0, n)
                            if (out.size() > AdminRules.MAX_FILE_BYTES) return@use null
                        }
                        out.toByteArray()
                    } ?: return@withContext null
                    val name = context.contentResolver.query(uri, arrayOf(android.provider.OpenableColumns.DISPLAY_NAME), null, null, null)?.use { c ->
                        if (c.moveToFirst()) c.getString(0) else null
                    } ?: "upload"
                    AdminFile(name, bytes)
                }
                if (read == null) problem = AdminRules.FILE_TOO_BIG
                else { m.entered[f.id] = read; edits?.dirty = true; problem = null }
            } catch (e: kotlinx.coroutines.CancellationException) { throw e
            } catch (e: Exception) {
                problem = "That file could not be read. Choose it again."
            } finally { reading = false }
        }
    }
    val state = if (reading) "reading the file" else chosen?.let { "${it.name} chosen" } ?: "none chosen"
    val shownError = problem ?: error
    SecondaryButton(fieldLabelText("Choose a file for: ${f.label}", hint, f.required) + ": $state" + (shownError?.let { ". Error: $it" } ?: ""), modifier = Modifier.fillMaxWidth()) {
        picker.launch(f.accept.firstOrNull { it.contains('/') }?.takeIf { f.accept.size == 1 } ?: if (f.accept.isNotEmpty() && f.accept.all { it.startsWith("image/") }) "image/*" else "*/*")
    }
    if (chosen != null) SecondaryButton("Remove the file chosen for: ${f.label}") { m.entered.remove(f.id) }
}
