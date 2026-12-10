package org.casemanagement.app

import android.app.AlarmManager
import android.app.PendingIntent
import android.appwidget.AppWidgetManager
import android.appwidget.AppWidgetProvider
import android.content.ComponentName
import android.content.Context
import android.content.Intent
import android.view.View
import android.widget.RemoteViews
import androidx.core.content.edit
import org.json.JSONArray
import org.json.JSONObject
import java.text.SimpleDateFormat
import java.util.Calendar
import java.util.Date
import java.util.Locale
import java.util.TimeZone

/*
 * 4.45.0: the home-screen widget and the "Today's sessions" answer, as the iPhone app has them
 * (ios/Widget, WidgetShared.swift, AppIntents.swift): how many sessions there are today, when the
 * next one starts, and whether it is checked in. Never a client's name, a place or a note: the home
 * screen is seen by anyone holding the phone. What is kept for it is times and check-in marks only,
 * written whenever the schedule loads from the server and removed at sign-out. Tapping the widget
 * only asks the app for the Schedule (AppDestinations), which opens once the app is signed in and unlocked.
 */

/** One of today's sessions as the widget may know it: when it starts and ends, and whether it is checked in. */
data class TodayEntry(val start: Long, val end: Long?, val checkedIn: Boolean)

/** The day's summary: [day] is the phone's own day the entries are for ("2026-10-15"); one from another day says nothing. */
data class TodaySnapshot(val day: String, val sessions: List<TodayEntry>, val savedAt: Long) {
    /** The next session still to come at [now]: the first that has not ended (its end, or its start when the end is unknown, is still ahead). */
    fun next(now: Long): TodayEntry? = sessions.sortedBy { it.start }.firstOrNull { (it.end ?: it.start) >= now }

    fun toJson(): String = JSONObject().put("day", day).put("savedAt", savedAt)
        .put("sessions", JSONArray(sessions.map { s -> JSONObject().put("start", s.start).put("checkedIn", s.checkedIn).also { o -> s.end?.let { o.put("end", it) } } })).toString()

    companion object {
        fun fromJson(text: String?): TodaySnapshot? = try {
            val o = JSONObject(text ?: "")
            val list = o.getJSONArray("sessions")
            TodaySnapshot(o.getString("day"), List(list.length()) { list.getJSONObject(it) }.map { s ->
                TodayEntry(s.getLong("start"), if (s.has("end") && !s.isNull("end")) s.getLong("end") else null, s.optBoolean("checkedIn"))
            }, o.optLong("savedAt"))
        } catch (e: Exception) { null }
    }
}

object TodayRules {
    const val WIDGET_NAME = "Today's sessions"
    const val NOT_LOADED = "Open the app to see today's sessions"

    /** The day as the summary records it, on the phone's own calendar. */
    fun dayString(now: Long, zone: TimeZone = TimeZone.getDefault()): String =
        SimpleDateFormat("yyyy-MM-dd", Locale.US).apply { timeZone = zone }.format(Date(now))

    /**
     * Today's summary from the schedule as the server sent it: the account's own sessions (or with
     * no instructor named) that start today on the phone's calendar. The server's times are in
     * [serverZone]. Nothing but times and check-in marks is taken.
     */
    fun fromSchedule(sessions: List<SessionItem>, userId: Int, serverZone: String, now: Long, phoneZone: TimeZone = TimeZone.getDefault()): TodaySnapshot {
        val format = SimpleDateFormat("yyyy-MM-dd HH:mm:ss", Locale.US).apply { timeZone = TimeZone.getTimeZone(serverZone) }
        fun time(s: String?): Long? = s?.let { try { format.parse(it)?.time } catch (e: Exception) { null } }
        val today = dayString(now, phoneZone)
        val entries = sessions.filter { s -> !s.raw.has("user_id") || s.raw.isNull("user_id") || s.raw.optInt("user_id") == userId }.mapNotNull { s ->
            val start = time(s.startAt) ?: return@mapNotNull null
            if (dayString(start, phoneZone) != today) return@mapNotNull null
            TodayEntry(start, time(s.endAt), s.checkedInAt != null)
        }
        return TodaySnapshot(today, entries.sortedBy { it.start }, now)
    }

    /** [snapshot] when it is for the day of [now], else null. */
    fun current(snapshot: TodaySnapshot?, now: Long, zone: TimeZone = TimeZone.getDefault()): TodaySnapshot? = snapshot?.takeIf { it.day == dayString(now, zone) }

    /** "3 sessions today" / "No sessions today". */
    fun countText(snapshot: TodaySnapshot?): String = when {
        snapshot == null -> NOT_LOADED
        snapshot.sessions.isEmpty() -> "No sessions today"
        snapshot.sessions.size == 1 -> "1 session today"
        else -> "${snapshot.sessions.size} sessions today"
    }

    /** "Next at 2:00 PM" / "Started at 2:00 PM" / "All sessions have ended". */
    fun nextText(snapshot: TodaySnapshot?, now: Long, time: (Long) -> String): String? {
        if (snapshot == null || snapshot.sessions.isEmpty()) return null
        val next = snapshot.next(now) ?: return "All sessions have ended"
        return if (next.start <= now) "Started at ${time(next.start)}" else "Next at ${time(next.start)}"
    }

    /** "Checked in" / "Not checked in", for the next session; null when there is none. */
    fun checkedInText(snapshot: TodaySnapshot?, now: Long): String? = snapshot?.next(now)?.let { if (it.checkedIn) "Checked in" else "Not checked in" }

    /** Everything the widget shows, as one sentence for TalkBack. */
    fun spoken(snapshot: TodaySnapshot?, now: Long, time: (Long) -> String): String =
        listOfNotNull(countText(snapshot), nextText(snapshot, now, time), checkedInText(snapshot, now)).joinToString(". ")

    /** The "Today's sessions" answer, in the iPhone app's words; null when today's schedule has not been loaded yet (the Schedule then loads it). */
    fun summary(snapshot: TodaySnapshot?, now: Long, time: (Long) -> String): String? {
        if (snapshot == null) return null
        val count = snapshot.sessions.size
        if (count == 0) return "No sessions are scheduled today."
        val sessions = if (count == 1) "1 session is" else "$count sessions are"
        val next = snapshot.next(now) ?: return "$sessions scheduled today, and the last one has ended."
        val at = if (next.start <= now) "The current one started at ${time(next.start)}" else "The next one starts at ${time(next.start)}"
        return "$sessions scheduled today. $at${if (next.checkedIn) ", and it is checked in" else ""}."
    }

    /** When what the widget says next changes: a session starting or ending, or midnight (the summary is for one day). */
    fun nextChange(snapshot: TodaySnapshot?, now: Long, zone: TimeZone = TimeZone.getDefault()): Long {
        val midnight = Calendar.getInstance(zone).apply {
            timeInMillis = now; add(Calendar.DAY_OF_YEAR, 1)
            set(Calendar.HOUR_OF_DAY, 0); set(Calendar.MINUTE, 0); set(Calendar.SECOND, 0); set(Calendar.MILLISECOND, 0)
        }.timeInMillis
        val times = (current(snapshot, now, zone)?.sessions ?: emptyList()).flatMap { listOfNotNull(it.start, it.end) }.filter { it > now }
        return (times + midnight).min()
    }

    /**
     * At large text sizes the "Today" heading goes, and (4.45.0) the next start and the check-in
     * share one line ([nextAndChecked]) in a layout whose lines fit their text to the widget, so
     * "Checked in" is not pushed below the widget's edge.
     */
    fun cramped(fontScale: Float): Boolean = fontScale >= 1.3f

    /** "Next at 2:00 PM. Checked in": the next start and its check-in as one line; null when there is nothing to say of either. */
    fun nextAndChecked(snapshot: TodaySnapshot?, now: Long, time: (Long) -> String): String? =
        listOfNotNull(nextText(snapshot, now, time), checkedInText(snapshot, now)).joinToString(". ").ifEmpty { null }
}

/** The summary kept on this phone, and the widgets that show it. */
object TodayWidget {
    private const val FILE = "today_widget"
    private const val KEY = "snapshot"
    const val ACTION_REFRESH = "org.casemanagement.app.widget.REFRESH"

    private fun prefs(context: Context) = context.applicationContext.getSharedPreferences(FILE, Context.MODE_PRIVATE)

    fun load(context: Context): TodaySnapshot? = TodaySnapshot.fromJson(prefs(context).getString(KEY, null))

    fun save(context: Context, snapshot: TodaySnapshot) {
        prefs(context).edit { putString(KEY, snapshot.toJson()) }
        refresh(context)
    }

    /** Signing out, another account, a wipe: nothing of the day is kept, and the widget says to open the app. */
    fun clear(context: Context) {
        prefs(context).edit { remove(KEY) }
        refresh(context)
    }

    fun timeText(context: Context): (Long) -> String = { at -> android.text.format.DateFormat.getTimeFormat(context).format(Date(at)) }

    /** The "Today's sessions" answer from the summary as last saved. */
    fun answer(context: Context, now: Long = System.currentTimeMillis()): String? =
        TodayRules.summary(TodayRules.current(load(context), now), now, timeText(context))

    private fun refreshIntent(context: Context): PendingIntent = PendingIntent.getBroadcast(context, 0,
        Intent(context, TodayWidgetProvider::class.java).setAction(ACTION_REFRESH), PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE)

    /** Draws every widget again, and sets when to draw them next (not an exact alarm: no special permission). */
    fun refresh(context: Context) {
        val app = context.applicationContext
        try {
            val manager = AppWidgetManager.getInstance(app) ?: return
            val ids = manager.getAppWidgetIds(ComponentName(app, TodayWidgetProvider::class.java))
            val alarms = app.getSystemService(AlarmManager::class.java)
            if (ids.isEmpty()) { alarms?.cancel(refreshIntent(app)); return }
            render(app, manager, ids)
            alarms?.set(AlarmManager.RTC, TodayRules.nextChange(load(app), System.currentTimeMillis()) + 1000L, refreshIntent(app))
        } catch (e: Exception) { /* no launcher with widgets, or the phone is starting: drawn at the next update */ }
    }

    fun render(context: Context, manager: AppWidgetManager, ids: IntArray) {
        val now = System.currentTimeMillis()
        val snapshot = TodayRules.current(load(context), now)
        val time = timeText(context)
        val next = TodayRules.nextText(snapshot, now, time)
        val checked = snapshot?.next(now)?.checkedIn
        // 4.45.0 (1.4.4): at a large text size, a layout of two lines that fit their text to the widget (nothing cut off).
        val cramped = TodayRules.cramped(context.resources.configuration.fontScale)
        val views = RemoteViews(context.packageName, if (cramped) R.layout.widget_today_large else R.layout.widget_today)
        views.setTextViewText(R.id.widget_count, TodayRules.countText(snapshot))
        if (cramped) {
            val line = TodayRules.nextAndChecked(snapshot, now, time)
            views.setTextViewText(R.id.widget_next, line ?: "")
            views.setViewVisibility(R.id.widget_next, if (line == null) View.GONE else View.VISIBLE)
        } else {
            views.setTextViewText(R.id.widget_next, next ?: "")
            views.setViewVisibility(R.id.widget_next, if (next == null) View.GONE else View.VISIBLE)
            // Two lines in the layout, each in its own colour (light and dark), so the launcher draws the right one.
            views.setViewVisibility(R.id.widget_checked, if (checked == true) View.VISIBLE else View.GONE)
            views.setViewVisibility(R.id.widget_not_checked, if (checked == false) View.VISIBLE else View.GONE)
        }
        // One stop for TalkBack: the widget's name, then everything it shows.
        views.setContentDescription(R.id.widget_root, TodayRules.WIDGET_NAME + ". " + TodayRules.spoken(snapshot, now, time))
        // Only asks the app for the Schedule: it opens once the app is signed in and unlocked.
        views.setOnClickPendingIntent(R.id.widget_root, PendingIntent.getActivity(context, 7, AppDestinations.intent(context, AppDestinations.TODAY),
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE))
        manager.updateAppWidget(ids, views)
    }
}

/** The home-screen widget. Open to no other app; the launcher reaches it through the system. */
class TodayWidgetProvider : AppWidgetProvider() {
    override fun onUpdate(context: Context, manager: AppWidgetManager, ids: IntArray) = TodayWidget.refresh(context)

    override fun onReceive(context: Context, intent: Intent) {
        super.onReceive(context, intent)
        when (intent.action) {
            TodayWidget.ACTION_REFRESH, Intent.ACTION_TIME_CHANGED, Intent.ACTION_TIMEZONE_CHANGED, Intent.ACTION_MY_PACKAGE_REPLACED -> TodayWidget.refresh(context)
        }
    }

    override fun onDisabled(context: Context) = TodayWidget.refresh(context)
}
