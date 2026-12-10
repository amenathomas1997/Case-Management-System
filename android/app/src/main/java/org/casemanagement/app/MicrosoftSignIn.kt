package org.casemanagement.app

import android.os.Bundle
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import kotlinx.coroutines.launch
import org.json.JSONObject
import java.net.URI
import java.net.URISyntaxException
import java.net.URLDecoder
import java.net.URLEncoder
import java.security.MessageDigest
import java.security.SecureRandom
import java.util.Base64

/**
 * 4.39.0: Sign in with Microsoft (RFC 8252). The phone's browser opens the website's sso.php with a
 * PKCE challenge; the website sends back a one-time code to this app's own scheme, and only this
 * sign-in's verifier can redeem it (api.php sso_exchange). Nothing is kept in preferences: the
 * sign-in waiting is in memory and in the activity's saved state only (see [save], [restore]).
 */
object MicrosoftSignIn {
    /** One sign-in started from the Sign in screen; [server] is the address typed then ("" with a built-in or kept one). */
    /**
     * [proof] (4.45.0): this sign-in confirms identity for an administration change (admin_proof), for the
     * account already signed in: its code is handed to the dialog that asked, and never signs anyone in.
     */
    data class Pending(val verifier: String, val state: String, val server: String, val proof: Boolean = false)

    @Volatile var pending: Pending? = null
    /** Set once the app went to the browser, so coming back without a callback is a cancel. */
    @Volatile var leftApp = false
    /** A cancel: the Sign in screen moves focus to the Microsoft button once and sets this back. */
    var focusButton by mutableStateOf(false)
    /** While the one-time code is being exchanged (the Sign in screen shows it busy). */
    var exchanging by mutableStateOf(false)
    /** "Signing in…" to say once; the Sign in screen says it and sets this back. */
    var announceStart by mutableStateOf(false)
    /** Why the exchange did not sign in, for the Sign in screen's error summary (taken once). */
    var failure by mutableStateOf<String?>(null)

    /**
     * 4.45.0: the answer to a sign-in made as proof of identity: the one-time code and its verifier, in
     * memory only, taken once by the administration dialog that started it.
     */
    var proofAnswer by mutableStateOf<Pair<String, String>?>(null)
    /** The browser was closed without an answer while confirming identity (said nothing of; the dialog stays). */
    var proofCancelled by mutableStateOf(false)

    private const val VERIFIER_CHARS = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~"
    private const val SAVED_KEY = "cms.microsoftSignIn"

    /** 64 characters of RFC 7636's unreserved set. */
    fun newVerifier(random: SecureRandom = SecureRandom()): String =
        String(CharArray(64) { VERIFIER_CHARS[random.nextInt(VERIFIER_CHARS.length)] })

    /** base64url(SHA-256(verifier)) without padding: 43 characters. */
    fun challenge(verifier: String): String =
        Base64.getUrlEncoder().withoutPadding().encodeToString(MessageDigest.getInstance("SHA-256").digest(verifier.toByteArray(Charsets.US_ASCII)))

    /** 32 hex characters. */
    fun newState(random: SecureRandom = SecureRandom()): String =
        ByteArray(16).also { random.nextBytes(it) }.joinToString("") { "%02x".format(it) }

    /** The website's sso.php start address for this app, or null when [apiUrl] is not a site address. */
    fun startUrl(apiUrl: String, appId: String, challenge: String, state: String): String? =
        sitePage(apiUrl, "sso.php")?.let {
            "$it?start=1&app=${URLEncoder.encode(appId.lowercase(), "UTF-8")}&app_challenge=$challenge&app_state=$state"
        }

    /**
     * The one-time code in [url] when it is the answer to [pending]: this app's [scheme], host "sso"
     * and the same state. Anything else (another scheme or host, an old or made-up state, no sign-in
     * waiting) is null and is ignored without a word.
     */
    fun callbackCode(url: String, scheme: String, pending: Pending?): String? {
        if (pending == null) return null
        val u = try { URI(url) } catch (e: URISyntaxException) { return null }
        if (u.scheme == null || u.scheme != scheme.lowercase() || u.host != "sso") return null
        val q = (u.rawQuery ?: "").split('&').mapNotNull { part ->
            val i = part.indexOf('=')
            if (i <= 0) null else try {
                URLDecoder.decode(part.substring(0, i), "UTF-8") to URLDecoder.decode(part.substring(i + 1), "UTF-8")
            } catch (e: IllegalArgumentException) { null }
        }.toMap()
        if (q["state"] != pending.state) return null
        return q["code"]?.takeIf { Regex("^[a-f0-9]{64}$").matches(it) }
    }

    /** Forgets the sign-in waiting (used once, cancelled, or failed to open). */
    fun clear() { pending = null; leftApp = false }

    /** The app came back from the browser with no answer: a cancel, said nothing of. */
    fun cameBackWithoutAnswer() {
        val p = pending
        if (p == null || !leftApp) return
        clear()
        if (p.proof) proofCancelled = true else focusButton = true
    }

    /**
     * A callback the activity received. Only this sign-in's answer is used, once; it is exchanged in
     * the app's scope (not the screen's), so turning the phone cannot lose it.
     */
    fun received(api: Api, url: String) {
        val p = pending
        val code = callbackCode(url, BuildConfig.SSO_SCHEME, p) ?: return
        clear()
        // 4.45.0: a sign-in made as proof of identity is not a sign-in to the app: no session is asked for.
        if (p != null && p.proof) { proofAnswer = code to p.verifier; return }
        if (p != null) exchange(api, p, code)
    }

    private fun exchange(api: Api, p: Pending, code: String) {
        exchanging = true; failure = null; announceStart = true
        api.scope.launch {
            var signedIn = false
            try {
                if (p.server.isNotEmpty()) api.tryServer(p.server)
                val r = api.call("sso_exchange", body = JSONObject().put("code", code).put("code_verifier", p.verifier)
                    .put("device_name", Api.deviceName))
                if (p.server.isNotEmpty()) api.commitServer(p.server)
                // The reply names no email: the one kept stays only for the same person (offered when signing back in).
                val userId = r.optInt("user_id")
                val kept = r.optString("email").ifEmpty { if (userId == api.userId) api.lastEmail else "" }
                api.finishSignIn(r.optString("token"), userId, r.optString("name"), kept)
                signedIn = true
            } catch (e: ApiException) {
                failure = e.message
            } finally {
                // Any failure or cancellation: the typed address is not kept in use.
                if (!signedIn && p.server.isNotEmpty()) api.clearTrialServer()
                exchanging = false
            }
        }
    }

    /** Kept across the app being stopped while the browser is open (the system keeps it, not backups). */
    fun save(out: Bundle) {
        // 4.45.0: a proof of identity's verifier is in memory only (never in saved state): if the app is stopped, it is asked again.
        pending?.takeIf { !it.proof }?.let { out.putStringArray(SAVED_KEY, arrayOf(it.verifier, it.state, it.server)) }
    }

    fun restore(saved: Bundle?) {
        if (pending != null) return
        val a = saved?.getStringArray(SAVED_KEY) ?: return
        if (a.size == 3) { pending = Pending(a[0], a[1], a[2]); leftApp = true }
    }
}
