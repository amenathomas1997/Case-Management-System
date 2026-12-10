package org.casemanagement.app

import android.Manifest
import android.app.AlarmManager
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.os.Build
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.core.app.NotificationCompat
import androidx.core.app.NotificationManagerCompat
import androidx.core.content.ContextCompat
import androidx.core.content.edit
import androidx.core.content.pm.ShortcutInfoCompat
import androidx.core.content.pm.ShortcutManagerCompat
import androidx.core.graphics.drawable.IconCompat
import org.json.JSONArray
import org.json.JSONObject
import java.util.Calendar
import java.util.TimeZone

/*
 * 4.45.0: reminders on this phone and the launcher's shortcuts, as the iPhone app has them
 * (LocalNotifications.swift, AppIntents.swift).
 *
 * Reminders are local (no push, no server change): a session that starts in 30 minutes, from the
 * schedule as last loaded, and at 8:00 how many device follow-ups are due today, from the
 * follow-ups as last loaded. Off until turned on in My account, where the phone's notification
 * permission is asked for, after the app has said why. The text never names a client or anything
 * about one, so it can show on the lock screen. What is kept to do this is session numbers and
 * times only. No exact-alarm permission: the phone may show a reminder a few minutes late, and
 * the words then say how long is really left.
 *
 * A shortcut or a tapped reminder only asks for a screen (AppDestinations): the app goes there
 * once it is signed in and unlocked, and only if the account may open it.
 */

/** One session's reminder: when to show it and when the session starts (no name, no place). */
data class SessionReminder(val id: Int, val fireAt: Long, val startAt: Long)

/** A session as the reminders need it. */
data class ReminderSession(val id: Int, val startAt: Long?, val status: String, val overdue: Boolean, val userId: Int?)

object ReminderRules {
    const val LEAD_MS = 30 * 60_000L
    /** As the iPhone app: the soonest 40 sessions. */
    const val MAX_SESSIONS = 40
    const val SESSION_TITLE = "Session reminder"
    const val SESSION_TEXT = "A session starts in 30 minutes."
    const val FOLLOWUPS_TITLE = "Device follow-ups"
    const val TICK_LABEL = "Reminders on this phone (a session starting in 30 minutes, and at 8:00 how many device follow-ups are due today)"
    const val ABOUT = "Reminders never name a client, so they are safe on the lock screen. They come from the schedule and follow-ups the app last loaded: open those screens now and then to keep them current."
    const val ON = "Reminders on. They are scheduled the next time the schedule and follow-ups load."
    const val OFF = "Reminders off. Scheduled reminders were removed."
    const val REFUSED = "Android is not allowing notifications from this app. Turn on notifications for this app in the phone's Settings, then turn this on again."
    const val OPEN_SETTINGS = "Open this app's notification settings"
    const val PERMISSION_TITLE = "Allow notifications for reminders?"
    const val PERMISSION_TEXT = "The phone will ask to let this app show notifications. A reminder says only that a session starts in 30 minutes, or how many device follow-ups are due today. It never names a client."

    fun followupsText(due: Int): String = "$due device follow-up${if (due == 1) " is" else "s are"} due today."

    /** The reminder's words when it is shown: the iPhone's when on time, the real time left when the phone showed it late; null once the session has started. */
    fun sessionText(now: Long, startAt: Long): String? {
        val minutes = Math.round((startAt - now) / 60_000.0).toInt()
        return when {
            startAt <= now -> null
            minutes in 27..33 -> SESSION_TEXT
            minutes <= 1 -> "A session starts in a minute."
            else -> "A session starts in about $minutes minutes."
        }
    }

    /**
     * The reminders for [sessions]: the account's own (or with no instructor named), still Scheduled,
     * not waiting for an outcome, 30 minutes before each that is more than 30 minutes away; the soonest 40.
     */
    fun plan(sessions: List<ReminderSession>, userId: Int, now: Long): List<SessionReminder> = sessions
        .filter { (it.userId == null || it.userId == userId) && !it.overdue && (it.status == "Scheduled" || it.status.isEmpty()) }
        .mapNotNull { s -> s.startAt?.let { SessionReminder(s.id, it - LEAD_MS, it) }?.takeIf { it.fireAt > now } }
        .sortedBy { it.fireAt }.take(MAX_SESSIONS)

    /** The next 8:00 on the phone's clock after [now]. */
    fun nextEight(now: Long, zone: TimeZone = TimeZone.getDefault()): Long {
        val c = Calendar.getInstance(zone).apply { timeInMillis = now; set(Calendar.HOUR_OF_DAY, 8); set(Calendar.MINUTE, 0); set(Calendar.SECOND, 0); set(Calendar.MILLISECOND, 0) }
        if (c.timeInMillis <= now) c.add(Calendar.DAY_OF_YEAR, 1)
        return c.timeInMillis
    }

    fun toJson(list: List<SessionReminder>): String = JSONArray(list.map { JSONObject().put("id", it.id).put("fire", it.fireAt).put("start", it.startAt) }).toString()
    fun fromJson(text: String?): List<SessionReminder> = try {
        JSONArray(text ?: "[]").let { a -> List(a.length()) { a.getJSONObject(it) }.map { SessionReminder(it.getInt("id"), it.getLong("fire"), it.getLong("start")) } }
    } catch (e: Exception) { emptyList() }

    /** When the phone should next be woken: the soonest reminder still to show, or null. */
    fun nextAlarm(sessions: List<SessionReminder>, followupsAt: Long): Long? =
        (sessions.map { it.fireAt } + listOfNotNull(followupsAt.takeIf { it > 0 })).minOrNull()
}

object Reminders {
    private const val FILE = "reminders"
    private const val CHANNEL = "reminders"
    const val ACTION_FIRE = "org.casemanagement.app.reminders.FIRE"

    private fun prefs(context: Context) = context.applicationContext.getSharedPreferences(FILE, Context.MODE_PRIVATE)

    /** The setting (off until turned on in My account). */
    fun enabled(context: Context): Boolean = prefs(context).getBoolean("on", false)

    /** Whether the phone lets this app show notifications now (it may have been turned off in Settings). */
    fun systemAllows(context: Context): Boolean = NotificationManagerCompat.from(context).areNotificationsEnabled() &&
        (Build.VERSION.SDK_INT < 33 || ContextCompat.checkSelfPermission(context, Manifest.permission.POST_NOTIFICATIONS) == PackageManager.PERMISSION_GRANTED)

    fun setEnabled(context: Context, on: Boolean) {
        prefs(context).edit { putBoolean("on", on) }
        if (!on) clearScheduled(context)
    }

    /** Replaces the session reminders, from the schedule as just loaded from the server. */
    fun scheduleSessions(context: Context, sessions: List<ReminderSession>, userId: Int) {
        val plan = if (enabled(context)) ReminderRules.plan(sessions, userId, System.currentTimeMillis()) else emptyList()
        prefs(context).edit { putString("sessions", ReminderRules.toJson(plan)) }
        arm(context)
    }

    /** Replaces the morning summary: at the next 8:00, how many device follow-ups are due (none when nothing is). */
    fun scheduleFollowups(context: Context, dueCount: Int) {
        val on = enabled(context) && dueCount > 0
        prefs(context).edit { putLong("followupsAt", if (on) ReminderRules.nextEight(System.currentTimeMillis()) else 0L); putInt("followupsCount", if (on) dueCount else 0) }
        arm(context)
    }

    /** Turning the setting off, signing out, a wipe: nothing scheduled or shown is kept. */
    fun clearScheduled(context: Context) {
        prefs(context).edit { remove("sessions"); remove("followupsAt"); remove("followupsCount") }
        arm(context)
        try { NotificationManagerCompat.from(context).let { m -> m.activeNotifications.filter { it.tag == "session" || it.tag == "followups" }.forEach { m.cancel(it.tag, it.id) } } } catch (e: Exception) { }
    }

    private fun alarmIntent(context: Context): PendingIntent = PendingIntent.getBroadcast(context, 0,
        Intent(context, ReminderReceiver::class.java).setAction(ACTION_FIRE), PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE)

    /** One alarm for the soonest reminder (not an exact one: no special permission); it sets the next when it goes off. Also after a restart of the phone. */
    fun arm(context: Context) {
        val app = context.applicationContext
        val alarms = app.getSystemService(AlarmManager::class.java) ?: return
        val p = prefs(app)
        val next = if (enabled(app)) ReminderRules.nextAlarm(ReminderRules.fromJson(p.getString("sessions", null)), p.getLong("followupsAt", 0L)) else null
        try {
            if (next == null) alarms.cancel(alarmIntent(app))
            else alarms.setAndAllowWhileIdle(AlarmManager.RTC_WAKEUP, next, alarmIntent(app))
        } catch (e: Exception) { }
    }

    /** Shows what is due now, forgets it, and sets the alarm for the next. */
    fun fire(context: Context, now: Long = System.currentTimeMillis()) {
        val app = context.applicationContext
        val p = prefs(app)
        val sessions = ReminderRules.fromJson(p.getString("sessions", null))
        val (due, later) = sessions.partition { it.fireAt <= now }
        val followupsAt = p.getLong("followupsAt", 0L)
        val count = p.getInt("followupsCount", 0)
        val followupsDue = followupsAt in 1..now
        p.edit {
            putString("sessions", ReminderRules.toJson(later))
            if (followupsDue) { remove("followupsAt"); remove("followupsCount") }
        }
        if (enabled(app) && systemAllows(app)) {
            due.forEach { s -> ReminderRules.sessionText(now, s.startAt)?.let { show(app, "session", s.id, ReminderRules.SESSION_TITLE, it, AppDestinations.SCHEDULE) } }
            // A summary more than half a day late (the phone was off) is no longer about today.
            if (followupsDue && count > 0 && now - followupsAt < 12 * 3_600_000L) show(app, "followups", 1, ReminderRules.FOLLOWUPS_TITLE, ReminderRules.followupsText(count), AppDestinations.FOLLOWUPS)
        }
        arm(app)
    }

    private fun show(context: Context, tag: String, id: Int, title: String, text: String, destination: String) {
        val manager = context.getSystemService(NotificationManager::class.java) ?: return
        if (manager.getNotificationChannel(CHANNEL) == null) {
            manager.createNotificationChannel(NotificationChannel(CHANNEL, "Reminders", NotificationManager.IMPORTANCE_DEFAULT).apply {
                description = "A session starting in 30 minutes, and how many device follow-ups are due today. Never a client's name."
            })
        }
        val open = PendingIntent.getActivity(context, destination.hashCode(), AppDestinations.intent(context, destination), PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE)
        // Nothing private is in it (no name, no place), so the same words may show on the lock screen, as on the iPhone.
        val n = NotificationCompat.Builder(context, CHANNEL).setSmallIcon(R.drawable.ic_stat_reminder)
            .setContentTitle(title).setContentText(text).setAutoCancel(true).setContentIntent(open)
            .setCategory(NotificationCompat.CATEGORY_REMINDER).setVisibility(NotificationCompat.VISIBILITY_PUBLIC).build()
        try { manager.notify(tag, id, n) } catch (e: SecurityException) { }
    }
}

/** The alarm going off, and the phone restarting (alarms do not survive a restart, so they are set again). Open to no other app. */
class ReminderReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent?) {
        when (intent?.action) {
            Reminders.ACTION_FIRE, Intent.ACTION_BOOT_COMPLETED, Intent.ACTION_MY_PACKAGE_REPLACED, Intent.ACTION_TIME_CHANGED, Intent.ACTION_TIMEZONE_CHANGED -> Reminders.fire(context)
        }
    }
}

/** Where a shortcut or a tapped reminder lands: [route], whether it is a tab, and one sentence said there. */
data class Landing(val route: String, val tab: Boolean, val say: String? = null)

/**
 * Somewhere the app was asked to go by a launcher shortcut or a tapped reminder. Nothing is shown
 * for it until the app is signed in and unlocked; then the screen opens if the account may open it.
 */
object AppDestinations {
    const val ACTION_OPEN = "org.casemanagement.app.OPEN"
    const val EXTRA = "open"
    const val SCHEDULE = "schedule"
    const val FOLLOWUPS = "followups"
    const val LOG_HOURS = "logHours"
    const val ADD_NOTE = "addNote"
    const val VOICE = "voice"
    const val TODAY = "today"
    const val NOT_ALLOWED = "That is not available for this account."
    /** 4.45.0: the server has not said yet what this account may use (the app was just started, or there is no connection). */
    const val NOT_ANSWERED = "That could not be opened yet: the server has not answered. Check the connection and try again."
    const val ACCOUNT_WAIT_MS = 10_000L

    /**
     * Whether [destination] waits for the server's answer about the account: the voice assistant is
     * offered only to an account whose AI features include it, and those are not kept on the phone,
     * so right after the app starts they are not known yet ([meAnswered] false).
     */
    fun waitsForAccount(destination: String, meAnswered: Boolean): Boolean = destination == VOICE && !meAnswered
    val ALL = setOf(SCHEDULE, FOLLOWUPS, LOG_HOURS, ADD_NOTE, VOICE, TODAY)

    var pending by mutableStateOf<String?>(null)
        private set

    fun request(destination: String?) { if (destination in ALL) pending = destination }
    fun take(): String? = pending.also { pending = null }

    /** Opens the app's one screen (never a second copy of it) with the destination asked for. */
    fun intent(context: Context, destination: String): Intent = Intent(context, MainActivity::class.java).setAction(ACTION_OPEN).putExtra(EXTRA, destination)
        .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TOP or Intent.FLAG_ACTIVITY_SINGLE_TOP)

    /**
     * Where [destination] lands, with the iPhone app's permissions for each; null when the account
     * may not open it. A note and hours belong to one client, so those two open Clients and say what to choose.
     */
    fun landing(destination: String, can: (String) -> Boolean, voice: Boolean): Landing? = when (destination) {
        SCHEDULE, TODAY -> if (can("schedule")) Landing("schedule", true) else null
        FOLLOWUPS -> if (can("clients")) Landing("followups", false) else null
        LOG_HOURS -> if (can("clients")) Landing("clients", true, "To log hours, choose the client, then the training track, then Log hours.") else null
        ADD_NOTE -> if (can("clients")) Landing("clients", true, "To add a note, choose the client, then Add a case note.") else null
        VOICE -> if (voice && can("clients")) Landing("voice/0/-", false) else null
        else -> null
    }

    /** The launcher's shortcuts (long-press the app's icon): the iPhone app's four, in its order and words. */
    val SHORTCUTS = listOf(
        Triple(LOG_HOURS, "Log hours", "Log hours"),
        Triple(ADD_NOTE, "Add a note", "Add a case note"),
        Triple(VOICE, "Voice assistant", "Open the voice assistant"),
        Triple(TODAY, "Today's sessions", "Today's sessions"),
    )

    fun shortcutIcon(destination: String): Int = when (destination) {
        LOG_HOURS -> R.drawable.ic_shortcut_hours
        ADD_NOTE -> R.drawable.ic_shortcut_note
        VOICE -> R.drawable.ic_shortcut_voice
        else -> R.drawable.ic_shortcut_today
    }

    /** Tells the launcher a shortcut was used (it orders them by use); a reminder's destination is not one. */
    fun used(context: Context, destination: String) {
        if (SHORTCUTS.any { it.first == destination }) try { ShortcutManagerCompat.reportShortcutUsed(context, "open-$destination") } catch (e: Exception) { }
    }

    fun publishShortcuts(context: Context) {
        try {
            ShortcutManagerCompat.setDynamicShortcuts(context, SHORTCUTS.mapIndexed { i, (destination, short, long) ->
                ShortcutInfoCompat.Builder(context, "open-$destination").setShortLabel(short).setLongLabel(long).setRank(i)
                    .setIcon(IconCompat.createWithResource(context, shortcutIcon(destination))).setIntent(intent(context, destination)).build()
            })
        } catch (e: Exception) { }
    }
}
