package org.casemanagement.app.ui

import android.content.ClipData
import android.content.ClipboardManager
import android.content.Context
import android.os.Build
import android.os.PersistableBundle
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.platform.LocalContext
import androidx.navigation.NavHostController
import kotlinx.coroutines.launch
import org.casemanagement.app.Api
import org.casemanagement.app.BuildConfig
import org.casemanagement.app.QueueRules
import org.casemanagement.app.ServerAddress
import org.casemanagement.app.str
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.foundation.verticalScroll
import androidx.compose.ui.semantics.semantics
import org.json.JSONObject

@Composable
fun MoreScreen(api: Api, nav: NavHostController) {
    val context = LocalContext.current
    var linkError by remember { mutableStateOf<String?>(null) }
    // Grouped under headings, so a screen reader can jump from group to group.
    Page {
        Heading("Everyday")
        if (api.can("clients")) ListRow(listOf("Search"), onClick = { nav.navigate("search") })
        ListRow(listOf("Action center", if (api.can("clients") && api.aiHas("briefing")) "Priorities and AI case briefings" else "Priorities"), onClick = { nav.navigate("actions") })
        ListRow(listOf("Alerts"), onClick = { nav.navigate("alerts") })
        if (api.can("referrals")) ListRow(listOf("Referrals"), onClick = { nav.navigate("referrals") })
        if (api.can("clients")) ListRow(listOf("Messages"), onClick = { nav.navigate("messages") })
        if (api.can("clients")) ListRow(listOf("Client portal requests"), onClick = { nav.navigate("portalRequests") })
        // 4.38.0 (T6): the website's Incoming authorizations.
        if (api.can("clients")) ListRow(listOf("Incoming authorizations", AUTH_MENU_SUBTITLE), onClick = { nav.navigate("authorizations") })
        if (api.aiHas("voice") && api.can("clients")) ListRow(listOf("Voice assistant"), onClick = { nav.navigate("voice/0/-") })
        if (api.aiEnabled) ListRow(listOf("AI tools"), onClick = { nav.navigate("aiTools") })
        val waiting = api.pendingSync + api.keptSignatures.size
        ListRow(listOf("Offline entries" + if (waiting > 0) " ($waiting waiting)" else ""), onClick = { nav.navigate("offline") })

        Heading("Services")
        // 4.45.0: as the iPhone app: AT services offers only the parts the account holds a permission for,
        // so the row shows when any of them is held (not only with the clients permission).
        if (atServicesShown { api.can(it) }) ListRow(listOf("AT services"), onClick = { nav.navigate("at") })
        if (api.can("equipment")) ListRow(listOf("Equipment"), onClick = { nav.navigate("equipment") })
        if (api.can("clients")) ListRow(listOf("Device follow-ups"), onClick = { nav.navigate("followups") })
        if (api.can("procurement")) ListRow(listOf("Device procurement"), onClick = { nav.navigate("procurement") })
        if (api.can("clients")) ListRow(listOf("Worksite accommodations"), onClick = { nav.navigate("accommodations") })
        if (api.can("schedule")) ListRow(listOf("Interpreter and transport bookings"), onClick = { nav.navigate("bookings") })
        if (api.can("programs")) ListRow(listOf("Pre-ETS programs"), onClick = { nav.navigate("programs") })
        ListRow(listOf("Knowledge base"), onClick = { nav.navigate("kb") })

        Heading("Reports and records")
        if (api.can("clients")) ListRow(listOf("Pipeline"), onClick = { nav.navigate("pipeline") })
        if (api.can("referrals")) ListRow(listOf("Waitlist"), onClick = { nav.navigate("waitlist") })
        if (api.can("clients")) ListRow(listOf("Compliance"), onClick = { nav.navigate("compliance") })
        if (api.can("clients")) ListRow(listOf("Documentation review"), onClick = { nav.navigate("docReview") })
        // 4.38.0 (T15): read-only, as the website's pages.
        if (api.can("clients")) ListRow(listOf("Data quality", DATA_QUALITY_SUBTITLE), onClick = { nav.navigate("dataQuality") })
        if (api.can("clients")) ListRow(listOf("Documentation audit"), onClick = { nav.navigate("docAudit") })
        if (api.can("clients")) ListRow(listOf("Incidents"), onClick = { nav.navigate("incidents") })
        if (api.can("billing")) ListRow(listOf("Invoices"), onClick = { nav.navigate("invoices") })
        if (api.can("billing")) ListRow(listOf("Grants and contracts"), onClick = { nav.navigate("contracts") })
        if (api.can("analytics")) ListRow(listOf("Staff utilization"), onClick = { nav.navigate("utilization") })
        // 4.49.0: the website's other pages, in the app (for everyone: the server lists what this person may open). The hint is part of the row's one label.
        if (pagesOffered(api)) ListRow(listOf(org.casemanagement.app.PageRules.MENU_TITLE, org.casemanagement.app.PageRules.MENU_HINT), onClick = { nav.navigate("pages") })

        Heading("Account and administration")
        if (org.casemanagement.app.AdminRules.entryShown(api.permsLoaded, api.perms)) ListRow(listOfNotNull("Administration", "Settings, users, offices, wording, connections and software update",
            api.adminUpdateStarted?.let { "An install was started from this phone: open Software update to hear what happened" }), onClick = { nav.navigate("admin") })
        if (api.can("admin")) ListRow(listOf("Counselor portal"), onClick = { nav.navigate("counselors") })
        ListRow(listOf("My agreements"), onClick = { nav.navigate("agreements") })
        ListRow(listOf("My training"), onClick = { nav.navigate("training") })
        ListRow(listOf("My credentials"), onClick = { nav.navigate("credentials") })
        ListRow(listOf("My availability"), onClick = { nav.navigate("availability") })
        ListRow(listOf("My account"), onClick = { nav.navigate("account") })

        Heading("Help and privacy")
        ListRow(listOf("Help and glossary", "What the terms mean, and the website's help"), onClick = { nav.navigate("help") })
        ListRow(listOf("User guide", "The staff guide on the website"), action = OPEN_SITE_ACTION, onClick = {
            linkError = if (openSitePage(api, context, "help.php#staff-guide")) null else "No browser on this phone can open the website."
        })
        ListRow(listOf("Privacy policy"), action = OPEN_SITE_ACTION, onClick = {
            linkError = if (openSitePage(api, context, "privacy.php")) null else "No browser on this phone can open the website."
        })
        ErrorText(linkError)
        Text("Everything else is on the website, ${ServerAddress.host(api.base)}.")
    }
}

/** Who is signed in, where, which build; sign out. */
@Composable
fun AccountScreen(api: Api, nav: NavHostController) {
    val state = rememberLoaded(api.userId) { api.call("account") }
    var confirm by remember { mutableStateOf(false) }
    val scope = rememberCoroutineScope()
    Page {
        Heading(api.userName, large = true)
        Show(state, "your account") { a ->
            // 4.38.0 (T16): the organisation first, as the website's letterhead names it.
            accountSummary(api.orgName, null).forEach { ListRow(listOf(it)) }
            ListRow(listOf("Email: " + a.optString("email")))
            ListRow(listOf("Server: " + ServerAddress.host(api.base)))
            ListRow(listOf("App version: " + BuildConfig.VERSION_NAME + " (" + BuildConfig.VERSION_CODE + ")"))
            api.serverVersion?.let { ListRow(listOf("Website version: $it")) }
            AccountSecurity(api, a) { state.reload() }
            // 4.34.0: the role, with the permission group, as on the website's My Account.
            ListRow(listOf("Role: " + roleWords(a.str("role"), a.str("group"))))
            ListRow(listOf("Authenticator app: " + if (a.optBoolean("totp_enabled")) "on" else "off"))
            // 4.36.0: the mobile number and alert emails, calendar and meetings, availability,
            // each phone signed in (sign one out or report it lost), and passkeys.
            AlertSettingsSection(api, a) { state.reload() }
            ConnectionsSection(api, a)
            ListRow(listOf("My availability"), onClick = { nav.navigate("availability") })
            PhonesSection(api, nav, a.optInt("app_sessions"))
            PasskeysSection(api, a) { state.reload() }
        }
        // 4.34.0: the app lock, as the iPhone's My Account says it.
        val context = LocalContext.current
        val canLock = remember { androidx.biometric.BiometricManager.from(context).canAuthenticate(org.casemanagement.app.appLockAuthenticators()) != androidx.biometric.BiometricManager.BIOMETRIC_ERROR_NONE_ENROLLED }
        // 4.45.0: reminders on this phone, as the iPhone app's My account.
        RemindersSection()
        // 4.45.0: the voice assistant's listening options, here as well as on its own screen, as on the iPhone.
        if (api.aiHas("voice") && api.can("clients")) VoiceOptionsSection()
        Heading("This phone")
        // 4.45.0: the session recordings kept on this phone (shown when recording is on, or any are still kept).
        // Counted off the main thread (each recording's details are opened with the phone's Keystore).
        val anyRecordings by androidx.compose.runtime.produceState(false, api.userId) {
            val owner = api.userId; val server = api.base
            value = kotlinx.coroutines.withContext(kotlinx.coroutines.Dispatchers.IO) { api.recordings.all(owner, server).isNotEmpty() }
        }
        if (api.recordingAllowed || anyRecordings) ListRow(listOf(RECORDINGS_TITLE), onClick = { nav.navigate("recordings") })
        ListRow(listOf("App lock: " + if (canLock) "On" else "Not available", appLockWords(canLock)))
        // 4.45.0 (2.2.6): how long a sign-in lasts, as the server says (me.session_limits).
        api.sessionLimits?.let { ListRow(listOf("Staying signed in", org.casemanagement.app.sessionLimitsWords(it, admin = org.casemanagement.app.AdminRules.entryShown(api.permsLoaded, api.perms)))) }
        if (api.pendingSync > 0) {
            Text("${api.pendingSync} offline ${if (api.pendingSync == 1) "entry is" else "entries are"} waiting to send. They stay on this phone after signing out and send when you sign in again.")
        }
        PrimaryButton("Sign out") { confirm = true }
    }
    // Documents prepared to sign go at sign-out; signatures already taken stay and send at the next sign-in (4.26.0).
    val ready = api.preparedSignatures.size
    if (confirm) Confirm("Sign out?", listOfNotNull(
        api.unsentSignaturesWarning,
        recordingsSignOutWarning(api),
        if (ready > 0) "$ready ${if (ready == 1) "document" else "documents"} ready to sign on this phone will be removed from it." else null,
        "You will need your password and a code to sign in again.").joinToString(" "), "Sign out", { api.signOut() }, { confirm = false })
}

/**
 * Entries kept on this phone without a signal: what each says, and why the server refused it if it
 * did. Each can be sent now, copied to enter on the website, or discarded.
 */
@Composable
fun OfflineScreen(api: Api, nav: NavHostController) {
    var version by remember { mutableIntStateOf(0) }
    var busy by remember { mutableStateOf(false) }
    // 4.45.0 (3.3.4, 3.3.6): Discard asks first, naming the entry: it was never sent and exists only on this phone.
    var confirmDiscard by remember { mutableStateOf<JSONObject?>(null) }
    var notice by remember { mutableStateOf<String?>(null) }
    val scope = rememberCoroutineScope()
    val context = LocalContext.current
    val items = remember(version, api.pendingSync, api.syncNotice) { api.ownQueued() }
    Page {
        Heading("Waiting to send (${items.size + api.keptSignatures.size})", large = true)
        NoticeText(notice)
        if (items.isEmpty() && api.keptSignatures.isEmpty()) Text("Nothing is waiting to send.")
        if (items.isNotEmpty()) PrimaryButton("Send now", busy = busy) {
            scope.launch {
                busy = true
                api.flushQueue()
                busy = false; version++
                notice = if (api.pendingSync == 0) "Everything was sent." else api.syncNotice ?: "Some entries are still waiting; there may be no signal."
            }
        }
        val signatures = api.keptSignatures
        if (signatures.isNotEmpty()) {
            Heading("Signatures waiting to send (${signatures.size})")
            signatures.forEach { k ->
                ListRow(listOfNotNull(k.optString("title"), "Signed by " + k.optString("typed_name"),
                    k.str("lastError")?.let { "Not accepted: $it" } ?: "Sent automatically when there is a connection"),
                    action = "open the client's documents to sign", onClick = { nav.navigate("signatures/${k.optInt("client_id")}") })
            }
            SecondaryButton("Send the signatures now") {
                if (busy) return@SecondaryButton
                busy = true
                scope.launch {
                    api.flushSignatures(retryRefused = true)
                    busy = false
                    notice = if (api.keptSignatures.isEmpty()) "Every signature was sent." else api.signingNotice ?: "Some signatures are still waiting; there may be no signal."
                }
            }
        }
        // 4.45.0: each entry is shown in full, here (not behind a dialog), as on the iPhone: what it is and
        // when it was kept, whether the server refused it, and everything it says. One stop reads it all;
        // Copy and Discard follow it, each naming the entry (Discard still asks first).
        if (items.isNotEmpty()) Text("Entries stay on this phone until the server accepts them. Only your own entries are listed.")
        items.forEach { item ->
            val label = item.optString("label")
            val saved = item.optLong("savedAt").takeIf { it > 0 }?.let { momentWords(it) }
            val err = item.optString("lastError").takeIf { item.has("lastError") }
            val text = QueueRules.readable(item.optString("action"), item.optString("body"), label)
            ListRow(offlineEntryLines(label, QueueRules.kind(item.optString("action")), saved, err, text))
            SecondaryButton(copyEntryLabel(label)) { copyProtected(context, text); notice = "Copied “$label”. Paste it on the website to enter it there." }
            SecondaryButton(discardEntryLabel(label)) { confirmDiscard = item }
        }
    }
    confirmDiscard?.let { item ->
        val label = item.optString("label")
        Confirm(discardEntryTitle(label), DISCARD_ENTRY_TEXT, "Discard", {
            scope.launch {
                try { api.discardQueued(item.optString("id")) } catch (e: org.casemanagement.app.ApiException) { notice = e.message; return@launch }
                version++; notice = "“$label” was discarded."
            }
        }, { confirmDiscard = null }, no = "Keep it")
    }
}

fun discardEntryTitle(label: String): String = "Discard “$label”?"
fun copyEntryLabel(label: String): String = "Copy the text of “$label”"
fun discardEntryLabel(label: String): String = "Discard “$label”"

/** 4.45.0: one offline entry as its row shows and reads it: its name, what it is and when it was kept, its state, and its text in full. */
fun offlineEntryLines(label: String, kind: String, saved: String?, error: String?, text: String): List<String> = listOfNotNull(
    label, kind + (saved?.let { ", kept on this phone $it" } ?: ""), error?.let { "Not accepted: $it" } ?: "Waiting to send", text.takeIf { it != label })

/** 4.45.0: AT services shows with any of the permissions its parts need, as the iPhone app. */
fun atServicesShown(can: (String) -> Boolean): Boolean = listOf("clients", "equipment", "schedule", "admin", "billing").any(can)

/** 4.45.0: the Service profitability report inside AT services, for who the More row and the iPhone app show it to. */
fun atProfitabilityShown(can: (String) -> Boolean): Boolean = can("admin") || can("billing")

/** 4.45.0: the calendar address as a link a calendar app subscribes to (the same address as webcal://), as the iPhone app's Subscribe in Calendar. */
fun webcalAddress(address: String): String? = address.trim().takeIf { it.startsWith("https://") }?.let { "webcal://" + it.removePrefix("https://") }
const val NO_CALENDAR_APP = "No calendar app on this phone opens calendar addresses. Copy the address and add it as a subscribed calendar instead."
const val DISCARD_ENTRY_TEXT = "It was never sent, so it exists only on this phone. Once discarded it cannot be brought back."

/** Copies text marked sensitive, so the keyboard's clipboard preview does not show it. */
private fun copyProtected(context: Context, text: String) {
    val clip = ClipData.newPlainText("Offline entry", text)
    if (Build.VERSION.SDK_INT >= 33) clip.description.extras = PersistableBundle().apply { putBoolean("android.content.extra.IS_SENSITIVE", true) }
    (context.getSystemService(Context.CLIPBOARD_SERVICE) as ClipboardManager).setPrimaryClip(clip)
}

/** 4.34.0: what the app lock does on this phone, in words. */
fun appLockWords(canLock: Boolean): String = if (canLock)
    "The app locks when it opens and after 2 minutes away from it. It unlocks with this phone's own fingerprint, face or screen lock, which you set in the phone's Settings."
    else "This phone has no screen lock, so the app cannot lock. Set a screen lock in the phone's Settings to protect client records."

/** 4.34.0: "Administrator" or "Staff", with the permission group when there is one. */
fun roleWords(role: String?, group: String?): String =
    (if (role == "admin") "Administrator" else "Staff") + (group?.takeIf { it.isNotBlank() && it != "null" }?.let { ", permission group $it" } ?: "")

/** 4.34.0: change_password's error keys as the form's fields. */
fun passwordErrorKeys(errors: JSONObject?): Map<String, String> {
    if (errors == null) return emptyMap()
    val names = mapOf("current_password" to "current", "new_password" to "new", "confirm_password" to "again", "ack_passkeys" to "ack")
    return errors.keys().asSequence().mapNotNull { k -> errors.optString(k).takeIf { it.isNotBlank() }?.let { (names[k] ?: k) to it } }.toMap()
}

/** 4.34.0: the calendar address button: replacing one that exists, or making the first. */
fun calendarButtonName(hasFeed: Boolean): String = if (hasFeed) "Make a new calendar address" else "Create my calendar address"

const val TOTP_OFF_TITLE = "Turn off the authenticator app?"
const val TOTP_OFF_TEXT = "Your sign-in codes will no longer come from it. To use it again you set it up again from the start, with a new key."

/** Password, sign-out everywhere, the calendar address and the authenticator app, as the iPhone app's Account screen. */
@Composable
private fun AccountSecurity(api: Api, a: JSONObject, reload: () -> Unit) {
    var open by remember { mutableStateOf("") }
    var current by remember { mutableStateOf("") }
    var new1 by remember { mutableStateOf("") }
    var new2 by remember { mutableStateOf("") }
    var ackPasskeys by remember { mutableStateOf(false) }
    var password by remember { mutableStateOf("") }
    var code by remember { mutableStateOf("") }
    var setup by remember { mutableStateOf<JSONObject?>(null) }
    var calAddress by remember { mutableStateOf<String?>(null) }
    var notice by remember { mutableStateOf<String?>(null) }
    var error by remember { mutableStateOf<String?>(null) }
    var busy by remember { mutableStateOf(false) }
    var confirmEverywhere by remember { mutableStateOf(false) }
    var confirmReplace by remember { mutableStateOf(false) }
    var confirmTotpOff by remember { mutableStateOf(false) }
    var pwErrors by remember { mutableStateOf<Map<String, String>>(emptyMap()) }
    val scope = rememberCoroutineScope()
    val context = LocalContext.current
    fun fieldError(e: org.casemanagement.app.ApiException) = e.reply?.optJSONObject("errors")?.let { o -> errorSummary(o.keys().asSequence().map { o.optString(it) }.toList()) } ?: e.message
    fun act(block: suspend () -> String) {
        error = null
        scope.launch {
            busy = true
            try { notice = block(); password = ""; code = ""; reload() } catch (e: org.casemanagement.app.ApiException) { error = fieldError(e) } finally { busy = false }
        }
    }
    // 4.49.0: what signing out does to this phone's recordings, for the password change and Sign out everywhere.
    val recordingsGo = recordingsSignOutWarning(api)
    Heading("Security")
    NoticeText(notice)
    ErrorText(error)
    Choice("Security setting to change", open, listOf("" to "Choose one", "password" to "My password", "totp" to "The authenticator app",
        "cal" to "My calendar address", "everywhere" to "Sign out of the app on every device").let { l -> if (a.optBoolean("can_schedule")) l else l.filter { it.first != "cal" } }) { open = it; error = null; notice = null }
    when (open) {
        "password" -> {
            // Changing the password signs this phone out: said first when signatures are waiting to send.
            // 4.49.0: and when session recordings are on this phone (signing out deletes them), in the same notice.
            listOfNotNull(api.unsentSignaturesWarning, recordingsGo?.let { "$PASSWORD_SIGNS_OUT $it" }).joinToString(" ").ifEmpty { null }?.let { NoticeText(it) }
            Field("Current password", current, { current = it }, password = true, required = true, autofill = Fill.Password, error = pwErrors["current"])
            Field("New password", new1, { new1 = it }, hint = "at least 10 characters", password = true, required = true, autofill = Fill.NewPassword, error = pwErrors["new"])
            Field("New password again", new2, { new2 = it }, password = true, required = true, autofill = Fill.NewPassword, error = pwErrors["again"])
            val passkeys = a.optJSONArray("passkeys")?.length() ?: 0
            if (passkeys > 0) Tick("I understand my $passkeys passkeys are removed", ackPasskeys, error = pwErrors["ack"]) { ackPasskeys = it }
            PrimaryButton("Change password", busy = busy) {
                // 4.30.0: every problem at once, each on its own field and all in the summary.
                pwErrors = listOfNotNull(
                    if (current.isEmpty()) "current" to "Enter your current password." else null,
                    if (new1.length < 10) "new" to "The new password needs at least 10 characters." else null,
                    if (new1 != new2) "again" to "The two new passwords are not the same." else null,
                    if (passkeys > 0 && !ackPasskeys) "ack" to "Tick that you understand your passkeys are removed." else null,
                ).toMap()
                when {
                    pwErrors.isNotEmpty() -> error = errorSummary(pwErrors.values)
                    else -> act {
                        val r = try {
                            api.call("change_password", body = JSONObject().put("current_password", current).put("new_password", new1).put("confirm_password", new2).put("ack_passkeys", ackPasskeys))
                        } catch (e: org.casemanagement.app.ApiException) {
                            // 4.34.0: each refusal on its own field.
                            pwErrors = passwordErrorKeys(e.reply?.optJSONObject("errors")); throw e
                        }
                        api.signOut()
                        api.sessionNotice = "You were signed out because your password was changed. " + r.optString("message")
                        ""
                    }
                }
            }
        }
        "totp" -> if (a.optBoolean("totp_enabled")) {
            Field("Your password", password, { password = it }, password = true, required = true, autofill = Fill.Password)
            // 4.45.0 (3.3.6): a security change asks first.
            PrimaryButton("Turn off the authenticator app", busy = busy) { confirmTotpOff = true }
            if (confirmTotpOff) Confirm(TOTP_OFF_TITLE, TOTP_OFF_TEXT, "Turn it off",
                { act { api.call("totp_disable", body = JSONObject().put("password", password)).optString("message").ifEmpty { "Authenticator app turned off." } } },
                { confirmTotpOff = false }, no = "Keep it on")
        } else {
            val s = setup
            if (s == null) PrimaryButton("Set up an authenticator app", busy = busy) {
                error = null
                scope.launch { try { setup = api.call("totp_begin", body = JSONObject()) } catch (e: org.casemanagement.app.ApiException) { error = e.message } }
            } else {
                val secret = s.optString("secret")
                // Spelled one character at a time, so TalkBack does not read the groups as words.
                Text("In your authenticator app, add an account with this key: ${secret.chunked(4).joinToString(" ")}. Account name: ${s.optString("account_name")}.",
                    modifier = androidx.compose.ui.Modifier.semantics { contentDescription = "In your authenticator app, add an account with this key, spelled: " + secret.toList().joinToString(", ") + ". Account name: " + s.optString("account_name") + "." })
                SecondaryButton("Copy the key") { copyProtected(context, secret); notice = "Key copied. Paste it into your authenticator app." }
                SecondaryButton("Open in my authenticator app") { if (!openLink(context, android.content.Intent(android.content.Intent.ACTION_VIEW, android.net.Uri.parse(s.optString("otpauth_uri"))))) error = "No authenticator app on this phone opens setup links; type the key instead." }
                if (s.optInt("expires_minutes") > 0) Text("This setup key works for ${s.optInt("expires_minutes")} minutes.")
                // 4.34.0: the website's order: the password first, the code last.
                Field("Your password", password, { password = it }, password = true, required = true, autofill = Fill.Password)
                Field("The 6-digit code it shows", code, { code = it.filter { c -> c.isDigit() }.take(6) }, keyboard = androidx.compose.ui.text.input.KeyboardType.NumberPassword, required = true)
                // The setup is kept until the code is accepted, so a mistyped code can be tried again with the same key.
                PrimaryButton("Turn on", busy = busy, missing = stillNeeded(missingNames("Your password" to password.isEmpty(), "the 6-digit code" to (code.length != 6)))) { act {
                    val m = try { api.call("totp_confirm", body = JSONObject().put("password", password).put("code", code)).optString("message").ifEmpty { "Authenticator app turned on." } }
                    catch (e: org.casemanagement.app.ApiException) {
                        // The setup ran out: start again from the button (a new key).
                        if ((e.message ?: "").startsWith("The authenticator setup had ended")) setup = null
                        throw e
                    }
                    setup = null; m
                } }
            }
        }
        "cal" -> {
            Field("Your password", password, { password = it }, password = true, required = true, autofill = Fill.Password)
            SecondaryButton("Show my calendar address") { act { val r = api.call("cal_feed_show", body = JSONObject().put("password", password)); calAddress = r.str("address"); r.optString("message").ifEmpty { if (calAddress == null) "You have no calendar address yet." else "Your calendar address is below." } } }
            // 4.34.0: replacing an address that exists is asked about first.
            val hasFeed = a.optBoolean("has_cal_feed")
            SecondaryButton(calendarButtonName(hasFeed)) {
                if (hasFeed) confirmReplace = true
                else act { val r = api.call("cal_feed_regen", body = JSONObject().put("password", password)); calAddress = r.str("address"); r.optString("message").ifEmpty { "Calendar address made. Add it as a subscribed calendar." } }
            }
            calAddress?.let { addr ->
                Text(addr)
                SecondaryButton("Copy the address") { copyProtected(context, addr); notice = "Address copied. Add it as a subscribed calendar." }
                // 4.45.0: one tap to subscribe in the phone's calendar app, as on the iPhone.
                webcalAddress(addr)?.let { link ->
                    SecondaryButton("Subscribe in Calendar") { error = if (openLink(context, android.content.Intent(android.content.Intent.ACTION_VIEW, android.net.Uri.parse(link)))) null else NO_CALENDAR_APP }
                }
            }
        }
        "everywhere" -> {
            api.unsentSignaturesWarning?.let { NoticeText(it) }
            Field("Your password", password, { password = it }, password = true, required = true, autofill = Fill.Password)
            PrimaryButton("Sign out everywhere", busy = busy) { confirmEverywhere = true }
        }
    }
    if (confirmReplace) Confirm("Replace the calendar address?", "The old address stops working everywhere it was added. Subscribe your calendar to the new one.", "Replace the address", {
        act { val r = api.call("cal_feed_regen", body = JSONObject().put("password", password)); calAddress = r.str("address"); r.optString("message").ifEmpty { "New calendar address made. The old one no longer works." } }
    }, { confirmReplace = false })
    if (confirmEverywhere) Confirm("Sign out of the app on every device?", listOfNotNull(api.unsentSignaturesWarning, "Every phone signed in to the app, this one too, has to sign in again. Website sessions are not affected.", recordingsGo).joinToString(" "), "Sign out everywhere", {
        act { val r = api.call("logout_all", body = JSONObject().put("password", password)); api.signOut(); api.sessionNotice = r.optString("message"); "" }
    }, { confirmEverywhere = false })
}

/** 4.49.0: said before [RecordingRules.signOutWarning] where a password change is what signs this phone out. */
const val PASSWORD_SIGNS_OUT = "Changing your password signs you out on this phone."

/**
 * 4.49.0: what signing out does to this phone's session recordings, for its confirmations (counted off the main
 * thread; a recording still running counts, with no note).
 */
@Composable
fun recordingsSignOutWarning(api: Api): String? {
    val counts by androidx.compose.runtime.produceState(0 to 0, api.userId) {
        val owner = api.userId; val server = api.base
        value = kotlinx.coroutines.withContext(kotlinx.coroutines.Dispatchers.IO) {
            val all = api.recordings.all(owner, server)
            all.size to all.count { !it.noteSaved }
        }
    }
    return org.casemanagement.app.RecordingRules.signOutWarning(counts.first, counts.second)
}
