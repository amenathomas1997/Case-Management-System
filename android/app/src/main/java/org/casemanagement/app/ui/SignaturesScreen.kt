package org.casemanagement.app.ui

import androidx.compose.foundation.focusable
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.ui.focus.focusRequester
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.unit.dp
import androidx.compose.ui.window.Dialog
import androidx.compose.ui.window.DialogProperties
import androidx.navigation.NavHostController
import kotlinx.coroutines.launch
import org.casemanagement.app.Api
import org.casemanagement.app.ApiException
import org.casemanagement.app.BodyBlock
import org.casemanagement.app.SIGN_WINDOW_MS
import org.casemanagement.app.SignatureItem
import org.casemanagement.app.parseReleaseChoices
import org.casemanagement.app.parseSignatureDoc
import org.casemanagement.app.parseSignatureReply
import org.casemanagement.app.parseSignatures
import org.casemanagement.app.retryKey
import org.casemanagement.app.retryKeyId
import org.casemanagement.app.signingStart
import org.casemanagement.app.stillSignable
import org.casemanagement.app.signatureBlocks
import org.casemanagement.app.objects
import org.casemanagement.app.str
import org.json.JSONArray
import org.json.JSONObject
import org.casemanagement.app.stillProcessing

fun removePreparedTitle(title: String): String = "Remove “$title” from this phone?"
const val REMOVE_PREPARED_TEXT = "It can then no longer be signed on this phone. It stays on the website, still waiting to be signed here, until it is withdrawn."
fun removeKeptTitle(title: String): String = "Remove the signature on “$title” from this phone?"
const val REMOVE_KEPT_TEXT = "The server did not accept this signature, and this phone holds the only copy. Once removed it cannot be brought back; the document would have to be signed again."

/**
 * A client's documents to sign (4.25.0): what was sent and its state, a new one emailed for
 * signing, or signed here and now on this phone, handed to the client. Since 4.26.0 a document
 * can be prepared while there is a signal and signed later with none (in a client's home): the
 * prepared copies and the signatures waiting to send are listed first, and show with no signal.
 */
@Composable
fun SignaturesScreen(api: Api, clientId: Int) = FormScreen("the document you were writing to sign") { SignaturesScreenForm(api, clientId) }

/** 4.45.0: inside FormScreen (above), so Back with a document's title or text typed and not yet sent asks before discarding it. */
@Composable
private fun SignaturesScreenForm(api: Api, clientId: Int) {
    val state = rememberLoaded(clientId) {
        val reply = api.call("signatures", mapOf("client_id" to clientId.toString()))
        val r = parseSignatures(reply)
        val c = try { api.call("client", mapOf("id" to clientId.toString())).optJSONObject("client") } catch (e: ApiException) { null }
        // Kept copies the server no longer has waiting (withdrawn, or signed elsewhere) are dropped.
        api.prunePrepared(clientId, r.items.filter { it.signedHere }.map { it.id }.toSet())
        // 4.45.0: each signer's email, for the row (as the iPhone app), kept beside the client under a key of the app's own.
        val emails = JSONObject().also { m -> reply.optJSONArray("signatures").objects().forEach { x -> x.str("signer_email")?.let { e -> m.put(x.optInt("id").toString(), e) } } }
        r to (c ?: JSONObject()).put(SIGNER_EMAILS_KEY, emails)
    }
    var notice by remember { mutableStateOf<String?>(null) }
    var error by remember { mutableStateOf<String?>(null) }
    // The form's own problems, shown next to its buttons (4.30.0).
    var formError by remember { mutableStateOf<String?>(null) }
    var formPresses by remember { mutableIntStateOf(0) }
    var busy by remember { mutableStateOf(false) }
    var chosen by remember { mutableStateOf<SignatureItem?>(null) }
    var chosenPrepared by remember { mutableStateOf<JSONObject?>(null) }
    var chosenKept by remember { mutableStateOf<JSONObject?>(null) }
    var removingPrepared by remember { mutableStateOf<JSONObject?>(null) }
    var removingKept by remember { mutableStateOf<JSONObject?>(null) }
    var withdrawing by remember { mutableStateOf<SignatureItem?>(null) }
    var kind by rememberSaveable { mutableStateOf("services") }
    var role by rememberSaveable { mutableStateOf("Client") }
    var signerName by rememberSaveable { mutableStateOf<String?>(null) }
    var signerEmail by rememberSaveable { mutableStateOf<String?>(null) }
    var loan by rememberSaveable { mutableStateOf("") }
    var title by rememberSaveable { mutableStateOf("") }
    var body by rememberSaveable { mutableStateOf("") }
    // 4.27.0: one key per document being started or sent, kept until the server answers, so a
    // retry after a lost reply is recognised rather than starting or emailing a second one.
    // A changed field gives a new key (see retryKey).
    var startKey by rememberSaveable { mutableStateOf("") }
    var sendKey by rememberSaveable { mutableStateOf("") }
    val scope = rememberCoroutineScope()
    // Only a document's own title and text count as typed here: once it is sent (the form is cleared) Back no longer asks.
    val edits = LocalFormEdits.current
    androidx.compose.runtime.LaunchedEffect(title, body, signerName, signerEmail, kind, role, loan) { edits?.dirty = title.isNotBlank() || body.isNotBlank() }
    val prepared = api.preparedSignatures.filter { it.optInt("client_id") == clientId }
    val kept = api.keptSignatures.filter { it.optInt("client_id") == clientId }

    Page {
        NoticeText(notice)
        ErrorText(error)
        // Kept on this phone: shown even when the list below cannot be read (no signal).
        if (kept.isNotEmpty()) {
            Heading("Signed here, waiting to send (${kept.size})")
            kept.forEach { k ->
                val refused = k.str("lastError")
                ListRow(listOfNotNull(k.optString("title"), "Signed by " + k.optString("typed_name") + " at " + isoWhen(k.optString("signed_at")),
                    refused?.let { "Not accepted: $it" } ?: "Kept on this phone, encrypted. It is sent automatically when there is a connection."),
                    action = "see what you can do", onClick = { chosenKept = k })
            }
            SecondaryButton("Send now") {
                if (busy) return@SecondaryButton
                error = null; notice = null
                busy = true
                scope.launch {
                    api.flushSignatures(retryRefused = true)
                    busy = false
                    val left = api.keptSignatures.count { it.optInt("client_id") == clientId }
                    notice = when {
                        left == 0 -> "Sent. The server has every signature taken here."
                        api.keptSignatures.any { it.optInt("client_id") == clientId && it.has("lastError") } -> null
                        else -> "Not sent yet: there may be no signal. They are still kept on this phone."
                    }
                    if (left < kept.size) state.reload()
                }
            }
        }
        if (prepared.isNotEmpty()) {
            Heading("Ready to sign here, even with no signal (${prepared.size})")
            val now = System.currentTimeMillis()
            prepared.forEach { p ->
                val at = p.optLong("prepared_at")
                ListRow(listOf(p.optString("title"), "For " + p.optString("signer_name"),
                    if (stillSignable(at, now)) signableUntilWords(at)
                    else "Prepared more than two days ago, so it can no longer be signed. Prepare it again."),
                    action = "see what you can do", onClick = { chosenPrepared = p })
            }
        }

        Show(state, "documents to sign") { (r, c) ->
            val list = r.items
            // Who signs starts as the client (or their guardian), as the website's form fills it.
            fun nameFor(rl: String) = (if (rl == "Guardian") c.str("guardian_name") else c.str("name")) ?: ""
            fun emailFor(rl: String) = (if (rl == "Guardian") c.str("guardian_email") else c.str("email")) ?: ""
            val name = signerName ?: nameFor(role)
            val email = signerEmail ?: emailFor(role)
            fun request(): JSONObject? {
                val b = JSONObject().put("client_id", clientId).put("kind", kind).put("signer_role", role).put("signer_name", name.trim()).put("signer_email", email.trim())
                // 4.30.0: every problem at once, next to the buttons that were pressed.
                val problems = listOfNotNull(
                    if (kind == "loan" && loan.isEmpty()) "Choose the device on loan." else null,
                    if (kind == "document" && title.isBlank()) "Give the document a title." else null,
                    if (kind == "document" && body.isBlank()) "Write what they agree to." else null,
                    if (name.isBlank()) "Enter the full name of the person who signs." else null,
                )
                formError = errorSummary(problems)
                formPresses++
                if (problems.isNotEmpty()) return null
                when (kind) {
                    "loan" -> b.put("loan_id", loan.toInt())
                    "document" -> b.put("title", title.trim()).put("body", body.trim())
                }
                return b
            }
            fun clearForm() { title = ""; body = ""; loan = "" }
            var askSend by remember { mutableStateOf(false) }
            /** What is being sent, for the question asked first: its title, or the kind of document chosen. */
            fun sendWhat(): String = "the document “" + (if (kind == "document") title.trim() else r.kinds.firstOrNull { it.first == kind }?.second ?: kind) + "”"
            /** Sends with the retry key for exactly this request; a new key once the server has answered either way (a lost reply keeps it). */
            suspend fun sendKeyed(action: String, b: JSONObject, saved: String, keep: (String) -> Unit): JSONObject {
                val k = retryKey(saved, action + b.toString())
                keep(k)
                return try {
                    api.call(action, body = b.put("idem_key", retryKeyId(k))).also { keep("") }
                } catch (e: ApiException) {
                    // 4.29.0: "still being processed" keeps the key too.
                    // 4.49.0: and a success status whose body could not be read (it may have been saved).
                    if (!e.network && !stillProcessing(e) && !org.casemanagement.app.unreadableSuccess(e)) keep("")
                    throw e
                }
            }
            Heading("Documents to sign (${list.size})")
            if (list.isEmpty()) Text("Nothing has been sent to sign yet.")
            list.forEach { s ->
                val waitingHere = kept.any { it.optInt("id") == s.id }
                // 4.45.0: the signer with their email, then when it was sent and when it was signed (both, as the iPhone app).
                ListRow(listOf(s.title,
                    listOfNotNull(if (waitingHere) "Signed here, waiting to send" else s.status, s.method.ifEmpty { null }).joinToString(", "),
                    signerLine(s.signerName, c.optJSONObject(SIGNER_EMAILS_KEY)?.str(s.id.toString()), s.sentAt, s.signedAt, s.signedName) +
                        (if (s.signedAt != null && s.hasDrawnSignature) ", with a drawn signature" else "")),
                    action = "see what you can do", onClick = if (s.open && !waitingHere) ({ chosen = s }) else null)
            }

            Heading("Prepare a document to sign")
            Choice("What to sign", kind, r.kinds) { kind = it; error = null; formError = null }
            if (kind == "loan") {
                if (r.openLoans.isEmpty()) Text("This client has no equipment on loan.")
                else Choice("Device on loan", loan, listOf("" to "Choose a device") + r.openLoans.map { it.id.toString() to (it.name + (it.serial?.let { s -> ", serial $s" } ?: "")) }, required = true) { loan = it }
            }
            if (kind == "document") {
                Field("Title", title, { title = it }, required = true)
                Field("What they agree to", body, { body = it }, hint = "a blank line starts a new paragraph", singleLine = false, minLines = 5, required = true)
            }
            Choice("Who signs", role, listOf("Client" to "The client", "Guardian" to "Their guardian")) { role = it; signerName = null; signerEmail = null }
            Field("Their full name", name, { signerName = it }, required = true)
            Field("Their email", email, { signerEmail = it }, hint = "needed to send by email", keyboard = KeyboardType.Email)
            // 4.30.0: what goes wrong with these buttons is said here, next to them, and takes focus.
            ErrorText(formError, focusKey = formPresses)
            PrimaryButton("Sign here now", busy = busy) {
                if (busy) return@PrimaryButton
                val b = request() ?: return@PrimaryButton
                scope.launchSave({ busy = it }, { formError = it; formPresses++ }) {
                    notice = null
                    val res = sendKeyed("start_signature", b, startKey) { startKey = it }
                    clearForm()
                    api.beginInPerson(clientId, res)
                }
            }
            SecondaryButton("Prepare to sign later, even with no signal") {
                if (busy) return@SecondaryButton
                val b = request() ?: return@SecondaryButton
                scope.launchSave({ busy = it }, { formError = it; formPresses++ }) {
                    notice = null
                    val doc = parseSignatureDoc(sendKeyed("start_signature", b, startKey) { startKey = it }) ?: throw ApiException("The server's answer could not be read. Nothing was kept on this phone.")
                    try { api.prepareToSign(clientId, c.str("name") ?: "", doc) } finally { state.reload() }
                    clearForm()
                    notice = "“${doc.title}” is ready to sign on this phone, even with no signal, for two days. It is listed above."
                }
            }
            SecondaryButton("Send by email") {
                if (busy) return@SecondaryButton
                if (email.isBlank()) { formError = "Enter their email address to send it by email, or choose Sign here now."; formPresses++; return@SecondaryButton }
                request() ?: return@SecondaryButton
                // 4.45.0 (3.3.6): an email cannot be unsent, so it asks first, naming the document, who signs and the address.
                askSend = true
            }
            if (askSend) Confirm(sendToSignTitle(sendWhat(), name.trim(), email.trim()), SEND_TO_SIGN_TEXT, "Send by email", {
                val b = request() ?: return@Confirm
                scope.launchSave({ busy = it }, { formError = it; formPresses++ }) {
                    notice = null
                    sendKeyed("send_signature", b, sendKey) { sendKey = it }
                    clearForm()
                    notice = "Sent to ${email.trim()} to sign. It is listed above as Awaiting signature."
                    state.reload()
                }
            }, { askSend = false }, no = "Do not send yet")
        }
    }

    chosen?.let { s ->
        val c = state.data?.second ?: JSONObject()
        AlertDialog(
            onDismissRequest = { chosen = null },
            title = { Text(s.title, modifier = Modifier.semantics { heading() }) },
            text = {
                Column {
                    Text(s.status + ".")
                    if (s.signedHere) {
                        TextButton(onClick = {
                            chosen = null; error = null
                            scope.launch {
                                try {
                                    val d = api.call("signature", mapOf("client_id" to clientId.toString(), "id" to s.id.toString())).optJSONObject("signature")
                                    // Its start is the list's sent_at (the signature action does not send it). Also kept
                                    // on this phone to sign later (4.27.0): handing it back unsigned keeps it, not withdraws it.
                                    if (d != null) api.beginInPerson(clientId, d, prepared = api.preparedSignatures.any { it.optInt("id") == s.id },
                                        startedAt = signingStart(s.sentAt, serverZoneId, System.currentTimeMillis()))
                                } catch (e: ApiException) { error = e.message }
                            }
                        }) { Text("Sign here now") }
                        if (prepared.none { it.optInt("id") == s.id }) TextButton(onClick = {
                            chosen = null; error = null; notice = null
                            scope.launch {
                                try {
                                    val d = parseSignatureReply(api.call("signature", mapOf("client_id" to clientId.toString(), "id" to s.id.toString())))
                                        ?: throw ApiException("The document could not be read. Nothing was kept on this phone.")
                                    // The two days the server allows run from when it was started, not from now.
                                    api.prepareToSign(clientId, c.str("name") ?: "", d, signingStart(s.sentAt, serverZoneId, System.currentTimeMillis()))
                                    notice = "“${d.title}” is ready to sign on this phone, even with no signal. It is listed above."
                                } catch (e: ApiException) { error = e.message }
                            }
                        }) { Text("Keep on this phone to sign with no signal") }
                    }
                    TextButton(onClick = { chosen = null; withdrawing = s }) { Text("Withdraw it") }
                }
            },
            confirmButton = { TextButton(onClick = { chosen = null }) { Text("Close") } },
        )
    }
    chosenPrepared?.let { p ->
        val id = p.optInt("id")
        val signable = stillSignable(p.optLong("prepared_at"), System.currentTimeMillis())
        AlertDialog(
            onDismissRequest = { chosenPrepared = null },
            title = { Text(p.optString("title"), modifier = Modifier.semantics { heading() }) },
            text = {
                Column {
                    Text(if (signable) "Ready to sign here, even with no signal. For ${p.optString("signer_name")}."
                        else "Prepared more than two days ago, so the server would not accept a signature now. Remove it, then prepare it again.")
                    if (signable) TextButton(onClick = {
                        chosenPrepared = null; error = null; notice = null
                        api.beginInPerson(clientId, JSONObject(p.toString()).apply { remove("owner"); remove("prepared_at"); remove("client_name") }, prepared = true, startedAt = p.optLong("prepared_at"))
                    }) { Text("Sign here now") }
                    // 4.45.0 (3.3.4): removing asks first, naming the document.
                    TextButton(onClick = { chosenPrepared = null; removingPrepared = p }) { Text("Remove from this phone") }
                }
            },
            confirmButton = { TextButton(onClick = { chosenPrepared = null }) { Text("Close") } },
        )
    }
    chosenKept?.let { k ->
        val refused = k.str("lastError")
        AlertDialog(
            onDismissRequest = { chosenKept = null },
            title = { Text(k.optString("title"), modifier = Modifier.semantics { heading() }) },
            text = {
                Column {
                    Text(refused?.let { "The server did not accept this signature: $it" }
                        ?: "Signed with no signal and kept on this phone, encrypted. It is sent automatically when there is a connection.")
                    // 4.45.0 (3.3.4): the only copy of a signature is not removed by one press.
                    if (refused != null) TextButton(onClick = { chosenKept = null; removingKept = k }) { Text("Remove it from this phone") }
                }
            },
            confirmButton = { TextButton(onClick = { chosenKept = null }) { Text("Close") } },
        )
    }
    removingPrepared?.let { p ->
        Confirm(removePreparedTitle(p.optString("title")), REMOVE_PREPARED_TEXT, "Remove", {
            scope.launch {
                try { api.removePrepared(p.optInt("id")) } catch (e: ApiException) { error = e.message; return@launch }
                notice = "“${p.optString("title")}” was removed from this phone. It is still waiting to be signed here on the website; withdraw it there or below if it is not needed."
            }
        }, { removingPrepared = null }, no = "Keep it")
    }
    removingKept?.let { k ->
        Confirm(removeKeptTitle(k.optString("title")), REMOVE_KEPT_TEXT, "Remove", {
            scope.launch {
                try { api.discardKeptSignature(k.optInt("id")) } catch (e: ApiException) { error = e.message; return@launch }
                notice = "The kept signature on “${k.optString("title")}” was removed from this phone."
            }
        }, { removingKept = null }, no = "Keep it")
    }
    withdrawing?.let { s ->
        Confirm("Withdraw “${s.title}”?", "It can no longer be signed. A link already emailed stops working.", "Withdraw", {
            scope.launch {
                try {
                    api.call("withdraw_signature", body = JSONObject().put("client_id", clientId).put("id", s.id))
                    api.removePrepared(s.id)
                    notice = s.title + " withdrawn."; state.reload()
                } catch (e: ApiException) { error = e.message }
            }
        }, { withdrawing = null })
    }
    // Back from signing in person (after staff unlocked the phone): read the list again.
    androidx.compose.runtime.LaunchedEffect(api.inPersonSigning == null) { if (api.inPersonSigning == null && state.data != null) state.reload() }
}

/**
 * 4.45.0 (2.2.6, 3.1.4): how long a document prepared on this phone can still be signed, said with
 * the document wherever it is listed (it was said only once, when it was prepared): two days from
 * when it was prepared, with the day and time in full words.
 */
fun signableUntilWords(preparedAt: Long, zone: java.util.TimeZone = java.util.TimeZone.getDefault()): String =
    "Can be signed for two days after it was prepared: until " + momentWords(preparedAt + SIGN_WINDOW_MS, zone)

/** 4.45.0: the question asked before a document is emailed for signing: what, who signs, and the address it goes to. */
fun sendToSignTitle(what: String, signer: String, email: String): String =
    "Email " + what.ifBlank { "this document" } + " to " + listOf(signer, email).filter { it.isNotBlank() }.joinToString(" at ") + " to sign?"
const val SEND_TO_SIGN_TEXT = "The email cannot be unsent. Until it is signed, the request can be withdrawn here, and the link in the email then stops working."

/** A time kept as ISO 8601 (2026-10-18T14:05:00-05:00), as people say it. */
private fun isoWhen(iso: String): String = try {
    val d = java.text.SimpleDateFormat("yyyy-MM-dd'T'HH:mm:ssXXX", java.util.Locale.US).parse(iso)
    if (d == null) iso else momentWords(d.time)
} catch (e: Exception) { iso }

/** The signing view's words, in English or Spanish as the document is. */
private class SignWords(private val es: Boolean, org: String, name: String) {
    val we = if (es) "En este documento, “nosotros” significa $org y “usted” significa la persona que firma." else "In this document, “we” means $org and “you” means the person who signs."
    val nameIs = if (es) "El nombre en este documento es $name." else "The name on this document is $name."
    val agree = if (es) "Al firmar, usted acepta lo siguiente:" else "When you sign, you agree to the following:"
    val typeLabel = if (es) "Escriba su nombre completo para firmar" else "Type your full name to sign"
    val typeHint = if (es) "No importa si las mayúsculas, los acentos o la puntuación son diferentes." else "Capital letters, accents and punctuation do not need to match."
    val draw = if (es) "Opcional: también puede firmar con el dedo abajo. Su nombre escrito es suficiente." else "Optional: you may also sign with a finger below. Your typed name is enough."
    val sign = if (es) "Firmar" else "Sign"
    /** Said when Sign is pressed with no name typed (4.30.0). */
    val needName = if (es) "Escriba su nombre completo primero." else "Type your full name first."
    /** The label's "(required)" (4.30.0, owner rule 4). */
    val required = if (es) "obligatorio" else "required"
    val thanks = if (es) "Gracias. Quedó firmado. Devuelva el teléfono, por favor." else "Thank you. It is signed. Please hand the phone back."
    val thanksOffline = if (es) "Gracias. Quedó firmado. No hay señal ahora, así que se enviará cuando el teléfono tenga conexión. Devuelva el teléfono, por favor."
        else "Thank you. It is signed. There is no signal now, so it will be sent when the phone has a connection. Please hand the phone back."
    val tooLate = if (es) "Este documento se preparó hace más de dos días, así que ya no se puede firmar. No se guardó nada. Devuelva el teléfono al personal, por favor."
        else "This document was started more than two days ago, so it can no longer be signed. Nothing was kept. Please hand the phone back to staff."
    val mismatch = if (es) "El nombre escrito no coincide con el nombre en este documento: $name. Escríbalo de nuevo."
        else "The name typed does not match the name on this document: $name. Type it again."
    val done = if (es) "Listo" else "Done"
    val handBack = if (es) "Devolver sin firmar" else "Hand back without signing"
    val wait = if (es) "Espere, por favor…" else "Please wait…"
    /** 4.45.0: asked before leaving unsigned, in the signer's language (the iPhone app's words). */
    fun stopQuestion(prepared: Boolean) = stopSigningQuestion(es, prepared)
    val stop = if (es) STOP_SIGNING_ES else STOP_SIGNING
    val keep = if (es) KEEP_SIGNING_ES else KEEP_SIGNING
}

/**
 * Signing in person (4.25.0), above everything in the app while [Api.inPersonSigning] is set: the
 * whole screen the client is handed, usable entirely with TalkBack (a typed name is all that is
 * needed; drawing is optional). Leaving it in any way (Back, hand back, done, the app restarted)
 * asks for the phone's own lock first, so the signer never reaches client records; a phone with
 * no screen lock can only sign staff out. Left unsigned, the request is withdrawn, unless it was
 * prepared to sign later (4.26.0), when it stays ready on the phone. With no signal (4.26.0) the
 * signature is kept on the phone, encrypted, and sent when the connection returns; the unlock is
 * the same either way, as it needs no connection.
 */
@Composable
fun InPersonSigningHost(api: Api) {
    val d = api.inPersonSigning ?: return
    val clientId = d.optInt("_client_id")
    val signed = d.optBoolean("_signed")
    val prepared = d.optBoolean("_prepared")
    var typed by rememberSaveable(d.optInt("id")) { mutableStateOf("") }
    // The Sign press runs in the app, not this screen (4.27.0): turning the phone keeps its answer.
    val busy = api.inPersonSending
    var error by remember { mutableStateOf<String?>(null) }
    // Asking for the staff member's unlock (true), shown instead of the document.
    var locked by rememberSaveable(d.optInt("id")) { mutableStateOf(false) }
    var lockError by remember { mutableStateOf<String?>(null) }
    var noLock by remember { mutableStateOf(false) }
    // Kept across rotation, a text-size change and the app being closed by the phone (4.28.0).
    val pad = rememberSignatureState(d.optInt("id"))
    val density = LocalDensity.current.density
    val context = androidx.compose.ui.platform.LocalContext.current
    val lang = d.str("lang")
    val w = SignWords(lang == "es", d.optString("org"), d.optString("signer_name"))

    fun finish() {
        val now = api.inPersonSigning
        val wasSigned = now?.optBoolean("_signed") == true
        val offline = now?.optBoolean("_offline") == true
        // A Sign was sent and its answer is not known (the app was closed meanwhile): the server is asked first.
        val unsure = now?.optBoolean("_sent") == true
        val title = d.optString("title")
        // 4.45.0 (W2-3): how the signing ended is said to staff once they have the phone back, together with anything
        // the app had to say to them meanwhile (a save that ended while the client held the phone): one message, said once.
        Flash.message = null
        if (!wasSigned && !prepared) {
            // What happened is said once the server has answered, so a failed withdrawal is never called withdrawn.
            api.scope.launch { Flash.say(api.withdrawUnsigned(clientId, d.optInt("id"), title, checkFirst = unsure)) }
        } else Flash.hold(title + when {
            wasSigned && offline -> " was signed in person with no signal. The signature is kept on this phone, encrypted, and sent automatically when there is a connection."
            wasSigned -> " was signed in person."
            else -> " was not signed. It stays ready to sign on this phone."
        })
        api.endInPerson()
    }
    val credential = androidx.activity.compose.rememberLauncherForActivityResult(androidx.activity.result.contract.ActivityResultContracts.StartActivityForResult()) { res ->
        if (res.resultCode == android.app.Activity.RESULT_OK) finish() else lockError = "Not unlocked. Staff: unlock to continue."
    }
    fun unlock() {
        lockError = null
        val activity = context.findActivity()
        val allowed = androidx.biometric.BiometricManager.Authenticators.BIOMETRIC_WEAK or androidx.biometric.BiometricManager.Authenticators.DEVICE_CREDENTIAL
        if (activity is androidx.fragment.app.FragmentActivity && androidx.biometric.BiometricManager.from(context).canAuthenticate(allowed) == androidx.biometric.BiometricManager.BIOMETRIC_SUCCESS) {
            val prompt = androidx.biometric.BiometricPrompt(activity, androidx.core.content.ContextCompat.getMainExecutor(context), object : androidx.biometric.BiometricPrompt.AuthenticationCallback() {
                override fun onAuthenticationSucceeded(result: androidx.biometric.BiometricPrompt.AuthenticationResult) { finish() }
                override fun onAuthenticationError(errorCode: Int, errString: CharSequence) { lockError = "Not unlocked: $errString. Staff: unlock to continue." }
            })
            prompt.authenticate(androidx.biometric.BiometricPrompt.PromptInfo.Builder().setTitle("Staff: unlock to continue")
                .setSubtitle("Use this phone's lock to return to the app.").setAllowedAuthenticators(allowed).build())
            return
        }
        val keyguard = context.getSystemService(android.content.Context.KEYGUARD_SERVICE) as android.app.KeyguardManager
        @Suppress("DEPRECATION")
        val intent = if (keyguard.isDeviceSecure) keyguard.createConfirmDeviceCredentialIntent("Staff: unlock to continue", "Use this phone's lock to return to the app.") else null
        if (intent != null) credential.launch(intent) else noLock = true
    }
    fun leave() { if (!busy) { locked = true; unlock() } }
    // 4.45.0: leaving unsigned asks first, in the signer's language ("Stop without signing?"), as the iPhone app.
    var askingStop by rememberSaveable(d.optInt("id")) { mutableStateOf(false) }
    fun leaveOrAsk() { if (busy) return; if (signed) leave() else askingStop = true }

    Dialog(onDismissRequest = {}, properties = DialogProperties(usePlatformDefaultWidth = false, dismissOnBackPress = false, dismissOnClickOutside = false)) {
        androidx.activity.compose.BackHandler { if (!locked) { if (askingStop) askingStop = false else leaveOrAsk() } }
        // 4.34.0: shows nothing while the app lock is up.
        Surface(Modifier.fillMaxSize().hiddenWhileLocked(), color = MaterialTheme.colorScheme.background) {
            // 4.45.0 (AN20, W2-1 to W2-3): this window's status line is at the foot of the window, under the part that scrolls
            // (so nothing moves when it speaks), is no stop for a screen reader while it has nothing to say, and shows only
            // what this screen itself says (the wait after Sign, the unlock prompt): what the app says to staff waits until
            // staff have unlocked the phone, so no client's name is ever on the screen a different person is holding.
            val statusLine = remember { Any() }
            SpokenWindow(statusLine, own = true)
            Column(Modifier.fillMaxSize()) {
            Column(Modifier.weight(1f).fillMaxWidth().verticalScroll(rememberScrollState()).padding(horizontal = 16.dp, vertical = 16.dp)) {
                if (noLock) {
                    Heading("Hand the phone back to staff", large = true)
                    // 4.49.0: signing out deletes this phone's session recordings, so that is said before the only button.
                    NoticeText(listOfNotNull("Staff: this phone has no screen lock, so the app cannot check it is you. Sign out to leave the signing screen; then sign in again.",
                        recordingsSignOutWarning(api)).joinToString(" "))
                    PrimaryButton("Sign out of the app") {
                        // Withdrawn first while the session still works, then signed out (which also ends the signing view).
                        val now = api.inPersonSigning
                        val wasSigned = now?.optBoolean("_signed") == true
                        api.scope.launch {
                            if (!wasSigned && !prepared) try { api.withdrawUnsigned(clientId, d.optInt("id"), d.optString("title"), checkFirst = now?.optBoolean("_sent") == true) } catch (e: Exception) { }
                            api.signOut()
                        }
                    }
                    return@Column
                }
                if (locked) {
                    Heading("Staff: unlock to continue", large = true)
                    Announce("Staff: unlock to continue.")
                    Text("Use this phone's lock (fingerprint, face, PIN, pattern or password) to return to the app.")
                    ErrorText(lockError)
                    PrimaryButton("Unlock") { unlock() }
                    return@Column
                }
                if (askingStop && !signed) {
                    // On the signing screen itself, not in a dialog, so the question and its buttons carry the document's language (3.1.2).
                    val ask = remember { androidx.compose.ui.focus.FocusRequester() }
                    val reader = rememberScreenReaderOn()
                    androidx.compose.runtime.LaunchedEffect(Unit) { kotlinx.coroutines.delay(150); try { if (reader) ask.requestFocus() } catch (e: IllegalStateException) { } }
                    Text(inLanguage(w.stopQuestion(prepared), lang), style = MaterialTheme.typography.headlineSmall,
                        modifier = Modifier.focusRequester(ask).focusRing().focusable(reader).semantics { heading() })
                    PrimaryButton(w.keep, lang = lang) { askingStop = false }
                    SecondaryButton(w.stop, lang = lang, modifier = Modifier.fillMaxWidth()) { askingStop = false; leave() }
                    return@Column
                }
                Text(inLanguage(d.optString("title"), lang), style = MaterialTheme.typography.headlineSmall, modifier = Modifier.semantics { heading() })
                if (signed) {
                    NoticeText(if (d.optBoolean("_offline")) w.thanksOffline else w.thanks, lang)
                    PrimaryButton(w.done, lang = lang) { leave() }
                    return@Column
                }
                Text(inLanguage(w.we, lang), modifier = Modifier.padding(top = 8.dp))
                Text(inLanguage(w.nameIs, lang), modifier = Modifier.padding(top = 8.dp))
                Text(inLanguage(w.agree, lang), modifier = Modifier.padding(vertical = 8.dp))
                signatureBlocks(d.optString("body")).forEach { b ->
                    when (b) {
                        is BodyBlock.Paragraph -> Text(inLanguage(b.text, lang), modifier = Modifier.padding(vertical = 6.dp))
                        is BodyBlock.Bullets -> b.items.forEach { Text(inLanguage("• $it", lang), modifier = Modifier.padding(start = 8.dp, top = 2.dp, bottom = 2.dp)) }
                    }
                }
                // 4.28.0: the label, buttons and messages carry the document's language too (WCAG 3.1.2).
                Field(w.typeLabel + " (" + w.required + ")", typed, { typed = it }, hint = w.typeHint, lang = lang)
                SignaturePad(pad, caption = w.draw, lang = lang)
                val shownError = error ?: api.inPersonError
                // The app's own words in the document's language; anything else (a connection problem) is English.
                ErrorText(shownError, lang.takeIf { shownError == w.mismatch || shownError == w.tooLate })
                PrimaryButton(w.sign, busy = busy, lang = lang, busyText = w.wait, missing = if (typed.isBlank()) w.needName else null) {
                    if (busy) return@PrimaryButton
                    // Checked as Sign is pressed: the server takes it only within two days of its start.
                    val started = d.optLong("_started")
                    if (started > 0 && !stillSignable(started, System.currentTimeMillis())) { error = w.tooLate; return@PrimaryButton }
                    error = null
                    api.signInPerson(typed.trim(), pad.png(density), w.mismatch)
                }
                SecondaryButton(w.handBack, lang = lang) { leaveOrAsk() }
            }
            SpokenLine(Modifier.padding(horizontal = 16.dp), statusLine, own = true)
            SpokenVoice(statusLine, Modifier.align(androidx.compose.ui.Alignment.End))
            }
        }
    }
}

/** The activity a Compose context belongs to (a dialog's context wraps it). */
internal tailrec fun android.content.Context.findActivity(): android.app.Activity? = when (this) {
    is android.app.Activity -> this
    is android.content.ContextWrapper -> baseContext.findActivity()
    else -> null
}

/** A release of information request (4.25.0), emailed to the client or guardian to sign. */
@Composable
fun ReleaseRequestScreen(api: Api, nav: NavHostController, clientId: Int) = FormScreen("this release request") { ReleaseRequestScreenForm(api, nav, clientId) }

/** 4.45.0: inside FormScreen (above), so Back with something typed or chosen asks before discarding it. */
@Composable
private fun ReleaseRequestScreenForm(api: Api, nav: NavHostController, clientId: Int) {
    val state = rememberLoaded(clientId) {
        val choices = parseReleaseChoices(api.call("release_choices"))
        val c = try { api.call("client", mapOf("id" to clientId.toString())).optJSONObject("client") } catch (e: ApiException) { null }
        choices to (c ?: JSONObject())
    }
    var role by rememberSaveable { mutableStateOf("Client") }
    var signerName by rememberSaveable { mutableStateOf<String?>(null) }
    var signerEmail by rememberSaveable { mutableStateOf<String?>(null) }
    var recipientType by rememberSaveable { mutableStateOf("") }
    var recipientName by rememberSaveable { mutableStateOf("") }
    var recipientEmail by rememberSaveable { mutableStateOf("") }
    var info by rememberSaveable { mutableStateOf(listOf<String>()) }
    var other by rememberSaveable { mutableStateOf("") }
    var purpose by rememberSaveable { mutableStateOf("") }
    // 4.37.0 (S15): emailed to sign, or a paper release already signed (its date).
    var method by rememberSaveable { mutableStateOf(RELEASE_METHOD_EMAIL) }
    var signedOn by rememberSaveable { mutableStateOf("") }
    val paper = method == RELEASE_METHOD_PAPER
    // 4.27.0: kept until the server answers, so a retry after a lost reply never emails it twice.
    var requestKey by rememberSaveable { mutableStateOf("") }
    var busy by remember { mutableStateOf(false) }
    var error by remember { mutableStateOf<String?>(null) }
    // 4.30.0: each problem on its own field, and all of them in the summary.
    var fieldErrors by remember { mutableStateOf<Map<String, String>>(emptyMap()) }
    val scope = rememberCoroutineScope()
    // 4.45.0: asked before the release is emailed, naming the address, as the iPhone app.
    var confirming by rememberSaveable { mutableStateOf(false) }
    Show(state, "the release form") { (ch, c) ->
        val name = signerName ?: ((if (role == "Guardian") c.str("guardian_name") else c.str("name")) ?: "")
        val email = signerEmail ?: ((if (role == "Guardian") c.str("guardian_email") else c.str("email")) ?: "")
        Page {
            // 4.30.0: no heading here, as the title bar already says "Release of information".
            val days = ch.validityDays
            if (days > 0 && !paper) Text("It is emailed to the person who signs, and lasts $days days once signed.")
            Choice("How", method, RELEASE_METHODS) { method = it; fieldErrors = emptyMap(); error = null }
            if (paper) DateField("Date signed", signedOn, { signedOn = it }, required = true, extra = "paper releases only", error = fieldErrors["signed_on"])
            Choice("Who signs", role, listOf("Client" to "The client", "Guardian" to "Their guardian")) { role = it; signerName = null; signerEmail = null }
            Field("Their full name", name, { signerName = it }, required = true, error = fieldErrors["name"])
            Field("Their email", email, { signerEmail = it }, keyboard = KeyboardType.Email, hint = if (paper) "optional" else null, required = !paper, error = fieldErrors["email"])
            Heading("Who receives the information")
            Choice("Kind of recipient", recipientType, listOf("" to "Choose one") + ch.recipientTypes.map { it to it }, error = fieldErrors["type"], required = true) { recipientType = it }
            Field("Recipient name", recipientName, { recipientName = it }, hint = "person or organisation", required = true, error = fieldErrors["recipient"])
            Field("Recipient email", recipientEmail, { recipientEmail = it }, hint = "optional", keyboard = KeyboardType.Email)
            Heading("Information to share (at least one)")
            ch.infoItems.forEach { item ->
                Tick(item, item in info) { on -> info = if (on) info + item else info - item }
            }
            Field("Other information", other, { other = it }, hint = "optional", error = fieldErrors["info"])
            Field("Why it is shared", purpose, { purpose = it }, required = true, error = fieldErrors["purpose"])
            ErrorText(error)
            fun sendRelease() {
            scope.launchSave({ busy = it }, { error = it }) {
                val base = JSONObject().put("client_id", clientId).put("signer_role", role).put("signer_name", name.trim()).put("signer_email", email.trim())
                    .put("recipient_type", recipientType).put("recipient_name", recipientName.trim()).put("purpose", purpose.trim()).put("info", JSONArray(info))
                // An emailed release is sent as before (no method), so a 4.36.0 server takes it unchanged.
                val b = if (paper) releaseBody(method, signedOn, base) else base
                if (recipientEmail.isNotBlank()) b.put("recipient_email", recipientEmail.trim())
                if (other.isNotBlank()) b.put("info_other", other.trim())
                // The same key only while every field is unchanged (retryKey).
                requestKey = retryKey(requestKey, b.toString())
                b.put("idem_key", retryKeyId(requestKey))
                val r = try { api.call("request_release", body = b).also { requestKey = "" } } catch (e: ApiException) {
                    if (!e.network && !stillProcessing(e) && !org.casemanagement.app.unreadableSuccess(e)) requestKey = ""
                    // The server's field errors (signed_on for a paper release) go on their fields.
                    replyErrors(e.reply).takeIf { it.isNotEmpty() }?.let { m -> fieldErrors = m.mapKeys { (k, _) -> releaseFieldFor(k) }; throw ApiException(errorSummary(fieldErrors.values) ?: e.message ?: "", e.status, reply = e.reply) }
                    throw e
                }
                if (paper) { Flash.pending = r.str("message") ?: "Paper release recorded for ${recipientName.trim()}."; nav.popBackStack(); return@launchSave }
                // 4.27.0: the email's outcome not known; the server says what to do.
                Flash.pending = if (r.optBoolean("unknown")) r.str("message") ?: "The release request was kept, but it is not known whether the email was sent. Check with the client before sending it again."
                    else "Release emailed to ${email.trim()} to sign."
                nav.popBackStack()
            }
            }
            PrimaryButton(if (paper) "Record paper release" else "Email the release to sign", busy = busy) {
                if (busy) return@PrimaryButton
                fieldErrors = listOfNotNull(
                    if (name.isBlank()) "name" to "Enter the full name of the person who signs." else null,
                    if (email.isBlank() && !paper) "email" to "Enter the email address of the person who signs." else null,
                    if (paper && signedOn.isBlank()) "signed_on" to "Enter the date the paper release was signed." else null,
                    if (recipientType.isEmpty()) "type" to "Choose the kind of recipient." else null,
                    if (recipientName.isBlank()) "recipient" to "Enter the recipient's name." else null,
                    if (info.isEmpty() && other.isBlank()) "info" to "Tick at least one kind of information, or describe it under Other information." else null,
                    if (purpose.isBlank()) "purpose" to "Say why the information is shared." else null,
                ).toMap()
                if (fieldErrors.isNotEmpty()) { error = errorSummary(fieldErrors.values); return@PrimaryButton }
                if (paper) sendRelease() else confirming = true
            }
            if (confirming) Confirm(releaseEmailQuestion(email), "", "Email release", { if (!busy) sendRelease() }, { confirming = false })
        }
    }
}
