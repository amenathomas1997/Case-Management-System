package org.casemanagement.app.ui

import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.navigation.NavHostController
import kotlinx.coroutines.launch
import org.casemanagement.app.Api
import org.casemanagement.app.ApiException
import org.casemanagement.app.objects
import org.casemanagement.app.str
import org.json.JSONObject

/** One referral in full, with what can be done with it, as on the website and the iPhone app. */
fun closeReferralTitle(name: String): String = "Close the referral for $name?"

/** 4.45.0: what the confirming button of a referral question is called: the action the question names, never a bare "Yes". */
fun referralYes(title: String): String = when {
    title.startsWith("Assign") -> "Assign"
    title.startsWith("Unassign") -> "Unassign"
    title.startsWith("Make") -> "Make a client"
    title.startsWith("Add") -> "Add to the record"
    title.startsWith("Close") -> "Close the referral"
    else -> "Yes"
}
fun closeReferralText(reason: String): String = "Reason: $reason. The referrer may be emailed that it was closed, and that email cannot be unsent. The referral itself can be reopened."

@Composable
fun ReferralScreen(api: Api, nav: NavHostController, id: Int) {
    val state = rememberLoaded(id) {
        val r = api.call("referral", mapOf("id" to id.toString()))
        val staff = try { api.call("staff").optJSONArray("staff").objects().filter { it.optBoolean("can_referrals", true) } } catch (e: ApiException) { emptyList() }
        r to staff
    }
    var notice by remember { mutableStateOf<String?>(null) }
    var error by remember { mutableStateOf<String?>(null) }
    var ask by remember { mutableStateOf<Triple<String, String, suspend () -> String>?>(null) }
    var closeReason by remember { mutableStateOf("") }
    var closeNote by remember { mutableStateOf("") }
    var confirmCounselor by remember { mutableStateOf(false) }
    val scope = rememberCoroutineScope()

    fun run(block: suspend () -> String) {
        error = null
        scope.launch { try { notice = block(); state.reload() } catch (e: ApiException) { error = e.message } }
    }

    Show(state, "the referral") { (r, staff) ->
        val ref = r.optJSONObject("referral") ?: return@Show
        val status = ref.optString("status")
        val open = status == "New" || status == "Reviewed"
        ScreenTitle(ref.str("client_name")?.let { "Referral: $it" })
        Page {
            Heading(ref.optString("client_name"), large = true)
            NoticeText(notice)
            ErrorText(error)
            // 4.45.0: the referral in full, in the iPhone app's sections (who might already be this person first).
            val dupes = r.optJSONArray("possible_duplicates")?.let { a -> List(a.length()) { a.optString(it) } }
            referralSections(ref, dupes).forEach { (heading, rows) ->
                Heading(heading)
                rows.forEach { ListRow(listOf(it)) }
                if (heading == "Referral") {
                    ref.str("subject")?.let { Text(it, fontWeight = androidx.compose.ui.text.font.FontWeight.SemiBold) }
                    Text(ref.optString("body"))
                }
            }

            Heading("What you can do")
            if (status == "New") SecondaryButton("Mark as reviewed") { run { api.call("review_referral", body = JSONObject().put("id", id)).optString("message").ifEmpty { "Marked as reviewed." } } }
            if (open && staff.isNotEmpty()) {
                Choice("Assigned to", (if (ref.isNull("assigned_to")) 0 else ref.optInt("assigned_to")).toString(),
                    listOf("0" to "Unassigned") + staff.map { it.optInt("id").toString() to it.optString("name") }) { v ->
                    val who = staff.firstOrNull { it.optInt("id").toString() == v }?.optString("name")
                    ask = Triple(if (who != null) "Assign this referral to $who?" else "Unassign this referral?",
                        if (api.scoped && v.toInt() != api.userId) "It leaves your list, and you won't be able to open it again." else "",
                    ) { api.call("assign_referral", body = JSONObject().put("id", id).put("user_id", v.toInt())); if (who != null) "Assigned to $who." else "Unassigned." }
                }
            }
            if (open && api.can("clients")) {
                if (ref.optString("referral_source") == "counselor" && !ref.str("counselor_email").isNullOrEmpty()) {
                    Tick("I confirmed the counselor's email address", confirmCounselor) { confirmCounselor = it }
                }
                SecondaryButton("Make this person a client") {
                    ask = Triple("Make ${ref.optString("client_name")} a client?", "A new client record is made from this referral.") {
                        val b = JSONObject().put("id", id)
                        if (confirmCounselor) b.put("confirm_counselor_email", 1)
                        val res = api.call("convert_referral", body = b)
                        // 4.45.0: what was held back from the new record is said on it (the iPhone's warnings).
                        val said = convertedMessage(res)
                        if (res.optInt("client_id") > 0) { Flash.pending = said; nav.navigate("client/${res.optInt("client_id")}") }
                        said
                    }
                }
                r.optJSONArray("duplicate_clients").objects().forEach { c ->
                    SecondaryButton("Add to the existing client ${c.optString("name")} (${c.optString("status")})") {
                        ask = Triple("Add this referral to ${c.optString("name")}?", if (c.optString("status").startsWith("Closed")) "A closed record is reopened to Pending Assessment." else "") {
                            val res = api.call("attach_referral", body = JSONObject().put("id", id).put("client_id", c.optInt("id")))
                            "Added to ${c.optString("name")}" + if (res.optBoolean("reopened")) ", whose record was reopened." else "."
                        }
                    }
                }
            }
            if (open) {
                val reasons = r.optJSONArray("close_reasons").let { a -> List(a?.length() ?: 0) { a!!.optString(it) } }
                Choice("Why it is closed", closeReason, listOf("" to "Choose a reason") + reasons.map { it to it }) { closeReason = it }
                Field("Note", closeNote, { closeNote = it }, hint = if (closeReason == "Other") "required for Other" else "optional")
                SecondaryButton("Close the referral") {
                    if (closeReason.isEmpty()) { error = "Choose why the referral is closed."; return@SecondaryButton }
                    // 4.45.0 (3.3.6): closing can email the referrer, and an email cannot be unsent, so it asks first.
                    ask = Triple(closeReferralTitle(ref.optString("client_name")), closeReferralText(closeReason)) {
                        val res = api.call("close_referral", body = JSONObject().put("id", id).put("reason", closeReason).put("note", closeNote.trim()))
                        "Referral closed." + if (res.optBoolean("emailed")) " The referrer was emailed." else ""
                    }
                }
            }
            if (status == "Closed") SecondaryButton("Reopen the referral") { run { api.call("reopen_referral", body = JSONObject().put("id", id)); "Referral reopened." } }
        }
    }
    ask?.let { (title, text, block) ->
        // 4.45.0: the button that confirms says what it does, as everywhere else in the app (it was a bare "Yes").
        Confirm(title, text, referralYes(title), { run(block) }, { ask = null })
    }
}
