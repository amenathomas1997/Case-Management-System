package org.casemanagement.app.ui

import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.dp
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import androidx.lifecycle.viewmodel.compose.viewModel
import androidx.navigation.NavHostController
import kotlinx.coroutines.Job
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import org.casemanagement.app.AdminProof
import org.casemanagement.app.AdminRules
import org.casemanagement.app.AdminUpdate
import org.casemanagement.app.Api
import org.casemanagement.app.ConfirmedStep
import org.casemanagement.app.ApiException
import org.casemanagement.app.BuildConfig
import org.casemanagement.app.UpdateReport
import org.casemanagement.app.UpdateRules
import org.casemanagement.app.parseAdminProof
import org.casemanagement.app.parseAdminUpdate
import org.json.JSONObject

/*
 * 4.45.0: Software update in the app: what is installed, what is available and what it changes,
 * check, download, install and put the previous files back, from the server's own facts
 * (admin_update_status, admin_update).
 *
 * An install runs to its end on the server whatever happens to the phone. So an install or restore
 * is sent ONCE and never again by the app: if no answer comes, the screen asks the server how it
 * is going every five seconds, for up to ten minutes; and if the app is closed meanwhile, the next
 * time this screen opens it reads the status and says what happened (Api.adminUpdateStarted: the
 * step, the version and the time, the only thing about administration kept on the phone).
 */

class AdminUpdateModel : ViewModel() {
    var started = false
    var update by mutableStateOf<AdminUpdate?>(null)
    var loading by mutableStateOf(false)
    var loadError by mutableStateOf<String?>(null)
    var notice by mutableStateOf<String?>(null)
    var error by mutableStateOf<String?>(null)
    var presses by mutableIntStateOf(0)
    /** The step being sent now: check, download, install or restore. */
    var busy by mutableStateOf<String?>(null)
    /** No answer came (or the app was closed): the server is being asked how it is going. */
    var watching by mutableStateOf(false)
    var watchingStep by mutableStateOf("install")
    /** "There is a backup of the database from today", ticked by the person each time. */
    var haveBackup by mutableStateOf(false)
    var confirmInstall by mutableStateOf(false)
    var confirmRestore by mutableStateOf(false)
    var locked = false
    var dropped = false
    val proofUi = AdminProofState()
    private var proof: AdminProof? = null
    private var proofAt = 0L
    private var poll: Job? = null

    val working: Boolean get() = busy == "install" || busy == "restore" || watching

    private fun noteProof(p: AdminProof?) { if (p != null) { proof = p; proofAt = android.os.SystemClock.elapsedRealtime() } }
    private fun fail(message: String?) { error = message ?: "The server did not accept it. Nothing was changed."; presses++ }
    private fun show(u: AdminUpdate?) { if (u != null && !locked) update = u }

    /** Reads the status; and when this phone started something it has not read the end of, says how it ended (or keeps watching). */
    fun load(api: Api) {
        if (loading) return
        loading = true; loadError = null
        api.scope.launch {
            try {
                val r = api.admin("admin_update_status")
                noteProof(parseAdminProof(r.optJSONObject("proof")))
                val u = parseAdminUpdate(r.optJSONObject("update")) ?: throw ApiException("The server sent no update status. Update the server, or use the website.")
                show(u)
                if (busy == null && !watching) {
                    val begun = api.adminUpdateStarted
                    if (begun != null) when (val rep = UpdateRules.report(begun, u)) {
                        is UpdateReport.Running -> watch(api, begun.step)
                        is UpdateReport.Ended -> ended(api, rep, reload = false)
                    } else if (u.running) watch(api, "install")
                }
            } catch (e: ApiException) {
                loadError = e.message
                if (e.status == 403) launch { api.refreshMe() }
            } finally { loading = false }
        }
    }

    private fun ended(api: Api, rep: UpdateReport.Ended, reload: Boolean) {
        api.clearAdminUpdateStarted()
        if (rep.ok) { error = null; notice = rep.message + " " + UpdateRules.APPS_NOTE } else { notice = null; fail(rep.message) }
        haveBackup = false
        // The server's version is read again (the note about the apps compares it with this app's).
        api.scope.launch { api.refreshMe() }
        if (reload) load(api)
    }

    /** Asks the server how it is going, every five seconds for up to ten minutes. Never sends the step again. */
    fun watch(api: Api, step: String) {
        if (poll?.isActive == true) return
        watching = true; watchingStep = step
        val since = android.os.SystemClock.elapsedRealtime()
        poll = viewModelScope.launch {
            while (true) {
                delay(UpdateRules.POLL_EVERY_MS)
                if (!UpdateRules.keepPolling(since, android.os.SystemClock.elapsedRealtime())) { watching = false; notice = null; fail(UpdateRules.STILL_UNKNOWN); break }
                val u = try { parseAdminUpdate(api.admin("admin_update_status").optJSONObject("update")) } catch (e: ApiException) {
                    // While files are replaced the server may not answer, or answer "maintenance": asked again.
                    if (e.status == 401 || e.status == 403) { watching = false; fail(e.message); break }
                    null
                } ?: continue
                show(u)
                val begun = api.adminUpdateStarted
                val rep = if (begun != null) UpdateRules.report(begun, u)
                    else if (u.running) UpdateReport.Running
                    else UpdateReport.Ended(u.job?.state == "done" || u.job?.state == "restored", u.job?.message?.ifEmpty { null } ?: "It has ended. The server is version ${u.installed}.", u.canRestore)
                if (rep is UpdateReport.Ended) { watching = false; ended(api, rep, reload = false); break }
            }
        }
    }

    /** Check for updates, or download and check the newest package: safe to press again. */
    fun simple(api: Api, step: String) {
        if (busy != null || watching) return
        busy = step; error = null; notice = null
        api.scope.launch {
            try {
                val r = api.admin("admin_update", body = JSONObject().put("step", step), waitMs = AdminRules.DOWNLOAD_WAIT_MS)
                noteProof(parseAdminProof(r.optJSONObject("proof")))
                show(parseAdminUpdate(r.optJSONObject("update")))
                notice = r.optString("message").ifEmpty { "Done." }
            } catch (e: ApiException) {
                show(parseAdminUpdate(e.reply?.optJSONObject("update")))
                fail(if (e.network) (e.message ?: Api.NO_CONNECTION) + " It was not sent again." else e.message)
            } finally { busy = null }
        }
    }

    /**
     * Install the downloaded package, or put the previous files back: after the confirmation, and the proof of identity.
     * 4.45.0: [version] is the version the administrator confirmed (the one named in the question, whose notes
     * were shown), taken at the moment of the yes together with the backup tick. It travels with the step through
     * the proof of identity, so it is what is sent even when the app locked meanwhile (which drops the screen's
     * copy of the status) or the server has another package by then; the server refuses a version it no longer holds.
     */
    fun start(api: Api, step: String, version: String = "") {
        if (busy != null || watching) return
        error = null; notice = null
        val confirmed = UpdateRules.confirmedStep(step, version, haveBackup)
        if (!AdminRules.provedNow(proof, proofAt, android.os.SystemClock.elapsedRealtime())) askProof(api, confirmed, null) else run(api, confirmed, retried = false)
    }

    private fun askProof(api: Api, confirmed: ConfirmedStep, serverMessage: String?) {
        proofUi.ask(api, AdminRules.proofWhy(serverMessage, proof), proof,
            proved = { np -> noteProof(np); run(api, confirmed, retried = true) },
            cancelled = { notice = "Nothing was changed." },
            refused = { message -> fail(message) })
    }

    private fun run(api: Api, confirmed: ConfirmedStep, retried: Boolean) {
        val step = confirmed.step
        val version = confirmed.version
        val body = UpdateRules.stepBody(confirmed)
        busy = step
        // Noted before it is sent: if the app is closed now, the next visit reads how it ended.
        api.noteAdminUpdateStarted(step, if (step == "install") version else "")
        api.scope.launch {
            try {
                val r = api.admin("admin_update", body = body, waitMs = AdminRules.LONG_WAIT_MS)
                noteProof(parseAdminProof(r.optJSONObject("proof")))
                show(parseAdminUpdate(r.optJSONObject("update")))
                busy = null
                ended(api, UpdateReport.Ended(true, r.optString("message").ifEmpty { "Done." }, false), reload = false)
            } catch (e: ApiException) {
                busy = null
                val reply = e.reply
                when {
                    // No answer, or an answer that is not the server's own (a gateway that gave up waiting): it may
                    // well be running. Not sent again: the server is asked how it is going.
                    e.network || (e.status >= 500 && reply?.has("ok") != true) -> { notice = UpdateRules.LOST_CONNECTION; watch(api, step) }
                    e.status == 403 && reply?.optBoolean("proof_required") == true -> {
                        api.clearAdminUpdateStarted()
                        noteProof(parseAdminProof(reply.optJSONObject("proof")))
                        if (retried) fail((e.message ?: "") + " It was not sent again. Press the button again to confirm it is you once more.") else askProof(api, confirmed, e.message)
                    }
                    // Another install is already running: this one did nothing. Its progress is followed.
                    e.message.orEmpty().contains("Another update is being installed") || (e.status == 409 && reply?.optJSONObject("update")?.optBoolean("installing") == true) -> {
                        api.clearAdminUpdateStarted()
                        notice = e.message
                        watch(api, "install")
                    }
                    else -> {
                        // Refused, or it failed and the server said so: nothing more runs.
                        api.clearAdminUpdateStarted()
                        show(parseAdminUpdate(reply?.optJSONObject("update")))
                        fail(e.message)
                        if (e.status == 403) launch { api.refreshMe() } else load(api)
                    }
                }
            }
        }
    }

    fun lock() { locked = true; proof = null; if (update != null) { update = null; dropped = true } }

    override fun onCleared() { poll?.cancel() }
}

@Composable
fun AdminUpdateScreen(api: Api, nav: NavHostController) {
    val m: AdminUpdateModel = viewModel()
    LaunchedEffect(Unit) { if (!m.started) { m.started = true; m.load(api) } }
    val locked = LocalAppLocked.current
    LaunchedEffect(locked) {
        if (locked) m.lock()
        else { m.locked = false; if (m.dropped) { m.dropped = false; m.load(api) } }
    }
    HoldBackWhileSaving(m.busy == "install" || m.busy == "restore")
    val idle = m.busy == null && !m.watching && !m.loading
    Page {
        NoticeText(m.notice)
        ErrorText(m.error, focusKey = m.presses)
        if (m.working) {
            val words = if ((m.busy ?: m.watchingStep) == "restore") UpdateRules.RESTORING else UpdateRules.INSTALLING
            Row(Modifier.fillMaxWidth().padding(vertical = 12.dp).semantics(mergeDescendants = true) {}, verticalAlignment = Alignment.CenterVertically) {
                CircularProgressIndicator(Modifier.padding(end = 12.dp))
                Text(words)
            }
            Announce(words, key = m.busy ?: m.watchingStep)
        }
        // 4.45.0 (4.1.3): checking and downloading are said once as they start too (a download can take a minute);
        // how each ended is the notice or the error above, said once.
        Announce(UpdateRules.simpleWait(m.busy), key = m.busy)
        val u = m.update
        when {
            u != null -> UpdateFacts(api, nav, m, u, idle)
            m.loading || m.loadError == null -> Loading("software update")
            else -> {
                ErrorText(m.loadError, takeFocus = false)
                SecondaryButton("Try again") { m.load(api) }
            }
        }
    }
    val u = m.update
    val pkg = u?.pkg
    if (m.confirmInstall && u != null && pkg != null) Confirm(UpdateRules.installTitle(pkg.version), UpdateRules.installText(pkg, u.installed), UpdateRules.installYes(pkg.version),
        { m.start(api, "install", pkg.version) }, { m.confirmInstall = false })
    val cut = u?.interrupted
    if (m.confirmRestore && cut != null) Confirm(UpdateRules.restoreTitle(cut), UpdateRules.restoreText(cut), UpdateRules.RESTORE_YES,
        { m.start(api, "restore") }, { m.confirmRestore = false })
    AdminProofDialog(api, m.proofUi)
}

@Composable
private fun UpdateFacts(api: Api, nav: NavHostController, m: AdminUpdateModel, u: AdminUpdate, idle: Boolean) {
    ListRow(listOf("Installed version: ${u.installed}", u.lastChecked?.let { "Last checked for a new version $it" } ?: "Not checked for a new version yet"))
    if (m.working) return

    Heading("New version")
    val available = u.available
    if (available != null) {
        Text("Version $available is available.")
        if (u.availableNotes.isNotBlank()) {
            Heading("What version $available changes")
            MarkdownBlocks(u.availableNotes)
        }
    } else Text("No newer version is known.")
    if (u.source == "off") Text("Checking for new versions is turned off in Settings, Updates.")
    // 4.45.0: the button pressed stays enabled while it works (a disabled one drops keyboard focus); a press meanwhile does nothing.
    SecondaryButton(if (m.busy == "check") UpdateRules.CHECKING else "Check for a new version", enabled = idle || m.busy == "check") { m.simple(api, "check") }
    if (!u.oneButton) {
        Text("One-button updates are off, so a new version cannot be downloaded or installed from here. To turn them on, set “Where to check for new versions” to github in Settings, Updates.")
        SecondaryButton("Open Settings") { nav.navigate(AdminNav.route("settings")) }
    } else if (available != null && u.pkg?.version != available) {
        SecondaryButton(if (m.busy == "download") UpdateRules.DOWNLOADING else "Download and check version $available", enabled = idle || m.busy == "download") { m.simple(api, "download") }
    }

    u.pkg?.let { p ->
        Heading("Version ${p.version} is downloaded")
        if (p.summary.isNotBlank()) Text(p.summary)
        if (p.notes.isNotBlank() && p.notes.trim() != u.availableNotes.trim()) {
            Heading("What version ${p.version} changes")
            MarkdownBlocks(p.notes)
        }
        if (p.kept.isNotEmpty()) Text("Kept as they are: " + p.kept.joinToString(", ") + ".")
        if (!p.canInstall || p.problems.isNotEmpty()) {
            ErrorText("Version ${p.version} cannot be installed. " + p.problems.joinToString(" "), takeFocus = false)
        } else if (u.oneButton) {
            Heading("Install version ${p.version}")
            // A backup that is not from today is said plainly before the tick.
            if (u.backupFresh) Text(u.backupMessage) else ErrorText(u.backupMessage.ifEmpty { "No database backup from today was found on the server." }, takeFocus = false)
            Tick(UpdateRules.BACKUP_TICK + " (required)", m.haveBackup) { m.haveBackup = it }
            PrimaryButton(UpdateRules.installYes(p.version), enabled = idle, missing = if (m.haveBackup) null else UpdateRules.BACKUP_MISSING) { m.confirmInstall = true }
        }
    }

    if (u.upgradeNeeded) {
        Heading("Database upgrade")
        Text(u.upgradeMessage ?: "The database needs the changes of the installed version.")
        SecondaryButton("Open Database upgrade") { nav.navigate(AdminNav.route("upgrade")) }
    }

    u.interrupted?.let { cut ->
        Heading("An install was cut off part way")
        Text(UpdateRules.restoreText(cut))
        SecondaryButton(UpdateRules.RESTORE_YES, enabled = idle) { m.confirmRestore = true }
    }

    u.job?.let { j ->
        Heading("The last install or restore started from an app")
        ListRow(listOfNotNull(j.message.ifEmpty { "State: ${j.state}" }, if (j.to.isNotEmpty()) "From version ${j.from} to version ${j.to}" else null))
    }

    Heading("The apps")
    Text(UpdateRules.appsNote(BuildConfig.VERSION_NAME, u.installed))
    SecondaryButton("Read the status again", enabled = idle) { m.load(api) }
}
