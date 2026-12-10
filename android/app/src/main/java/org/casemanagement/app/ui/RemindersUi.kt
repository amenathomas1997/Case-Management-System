package org.casemanagement.app.ui

import android.Manifest
import android.content.Intent
import android.os.Build
import android.provider.Settings
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.platform.LocalContext
import org.casemanagement.app.ReminderRules
import org.casemanagement.app.ReminderSession
import org.casemanagement.app.Reminders
import org.casemanagement.app.SessionItem
import org.json.JSONObject
import java.text.SimpleDateFormat
import java.util.Locale
import java.util.TimeZone

/* 4.45.0: reminders on this phone, as the iPhone app's (Reminders.kt has the rules and the alarm). */

/** The schedule's sessions as the reminders need them: each start as a moment, read in the site's time zone. */
fun reminderSessions(sessions: List<SessionItem>, zone: String): List<ReminderSession> {
    val format = SimpleDateFormat("yyyy-MM-dd HH:mm:ss", Locale.US).apply { timeZone = TimeZone.getTimeZone(zone) }
    return sessions.map { s ->
        ReminderSession(s.id, s.startAt?.let { try { format.parse(it)?.time } catch (e: Exception) { null } }, s.status, s.overdue,
            if (s.raw.has("user_id") && !s.raw.isNull("user_id")) s.raw.optInt("user_id") else null)
    }
}

/** How many device follow-ups due are the account's own (or nobody's), never the whole organisation's. */
fun ownFollowupsDue(r: JSONObject, userId: Int): Int {
    val due = r.optJSONArray("due") ?: return 0
    return (0 until due.length()).mapNotNull { due.optJSONObject(it) }.count { !it.has("assigned_to") || it.isNull("assigned_to") || it.optInt("assigned_to") == userId }
}

/**
 * My account, Notifications: one tick, its help in its label. Turning it on is when the phone's
 * notification permission is asked for, after the app has said why. Refused: said once, with the
 * way to the phone's settings; the tick stays off and nothing asks again by itself.
 */
@Composable
fun RemindersSection() {
    val context = LocalContext.current
    var on by remember { mutableStateOf(Reminders.enabled(context)) }
    var refused by remember { mutableStateOf(false) }
    var explaining by rememberSaveable { mutableStateOf(false) }
    var notice by remember { mutableStateOf<String?>(null) }
    fun turnOn() {
        if (Reminders.systemAllows(context)) { Reminders.setEnabled(context, true); on = true; refused = false; notice = ReminderRules.ON }
        else { Reminders.setEnabled(context, false); on = false; notice = null; refused = true }
    }
    val permission = rememberLauncherForActivityResult(ActivityResultContracts.RequestPermission()) { turnOn() }
    Heading("Notifications")
    Tick(ReminderRules.TICK_LABEL, on) { want ->
        if (!want) { Reminders.setEnabled(context, false); on = false; refused = false; notice = ReminderRules.OFF; return@Tick }
        val mustAsk = Build.VERSION.SDK_INT >= 33 &&
            androidx.core.content.ContextCompat.checkSelfPermission(context, Manifest.permission.POST_NOTIFICATIONS) != android.content.pm.PackageManager.PERMISSION_GRANTED
        if (mustAsk) explaining = true else turnOn()
    }
    NoticeText(notice)
    if (refused) {
        ErrorText(ReminderRules.REFUSED)
        SecondaryButton(ReminderRules.OPEN_SETTINGS) {
            openLink(context, Intent(Settings.ACTION_APP_NOTIFICATION_SETTINGS).putExtra(Settings.EXTRA_APP_PACKAGE, context.packageName).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK))
        }
    }
    Text(ReminderRules.ABOUT)
    if (explaining) Confirm(ReminderRules.PERMISSION_TITLE, ReminderRules.PERMISSION_TEXT, "Continue",
        { if (Build.VERSION.SDK_INT >= 33) permission.launch(Manifest.permission.POST_NOTIFICATIONS) else turnOn() }, { explaining = false })
}
