package org.casemanagement.app.ui

import java.time.LocalDate

/*
 * 4.43.0: dates and times typed in a text box, the same rules as the iPhone and Mac apps (both
 * suites run the shared table tests/typed_dates_cases.json). Shown as MM/DD/YYYY and "2:30 PM";
 * sent to the server as before (YYYY-MM-DD, and 24-hour "14:30"). Pure Kotlin, so the unit tests
 * (TypedDatesTest) run every accepted and refused form.
 */

private val MONTHS = listOf("january", "february", "march", "april", "may", "june", "july", "august", "september", "october", "november", "december")

/** The years any date box takes; outside them a date is unreadable ("enter a date such as …"). */
val YEARS_READ = 1900..2100

/** A month typed as a name ("dec", "December", "sept"): 1 to 12, or null. Three letters at least. */
private fun monthNamed(word: String): Int? {
    val w = word.lowercase()
    if (w.length < 3 || !w.all { it.isLetter() }) return null
    val i = MONTHS.indexOfFirst { it.startsWith(w) }
    return if (i >= 0) i + 1 else null
}

private fun day(y: Int?, m: Int?, d: Int?): LocalDate? =
    if (y == null || m == null || d == null) null else try { LocalDate.of(y, m, d) } catch (e: Exception) { null }

/**
 * Month [m] and day [d] in the year typed as [yearText] (null: this year). Two digits are 20yy,
 * unless that is after [latest] (the box's latest allowed date): then 19yy. With no [latest], 20yy.
 */
private fun dated(yearText: String?, m: Int, d: Int, now: LocalDate, latest: LocalDate?): LocalDate? = when {
    yearText == null -> day(now.year, m, d)
    Regex("^\\d{4}$").matches(yearText) -> day(yearText.toInt(), m, d)
    Regex("^\\d{2}$").matches(yearText) -> {
        val modern = day(2000 + yearText.toInt(), m, d)
        if (modern != null && latest != null && modern > latest) day(1900 + yearText.toInt(), m, d) else modern
    }
    else -> null
}

/**
 * A date as typed (trimmed, any case), or null when it cannot be read: month, day and an optional
 * year split by / - . , or spaces (12/8/2026, 12,8,2026, "12/8, 2026", 12 8 2026, 12/8/26, 12/8);
 * 2026-12-08; a month by name, either order ("Dec 8 2026", "December 8, 2026", "8-Dec-2026",
 * "Dec/8"); today, yesterday and tomorrow. Month before day (US). [todayIso]: today in the site's
 * time zone; [latest]: the box's latest allowed date (for two-digit years).
 */
fun parseTypedDate(text: String, todayIso: String = today(), latest: LocalDate? = null): LocalDate? {
    val t = text.trim().lowercase()
    if (t.isEmpty()) return null
    val now = try { LocalDate.parse(todayIso) } catch (e: Exception) { LocalDate.now() }
    when (t) {
        "today" -> return now
        "yesterday" -> return now.minusDays(1)
        "tomorrow" -> return now.plusDays(1)
    }
    Regex("^(\\d{4})-(\\d{1,2})-(\\d{1,2})$").matchEntire(t)?.let { m ->
        return day(m.groupValues[1].toInt(), m.groupValues[2].toInt(), m.groupValues[3].toInt())
    }
    val sep = "\\s*[/.,\\- ]\\s*"
    Regex("^(\\d{1,2})$sep(\\d{1,2})(?:$sep(\\d+))?$").matchEntire(t)?.let { m ->
        return dated(m.groups[3]?.value, m.groupValues[1].toInt(), m.groupValues[2].toInt(), now, latest)
    }
    // A month by name: "Dec 8 2026", "December 8, 2026", "8-Dec-2026", "8.Dec.2026", "Dec/8".
    val words = t.split(Regex("[\\s/.,\\-]+")).filter { it.isNotEmpty() }
    if (words.size !in 2..3) return null
    val num = Regex("^\\d{1,2}$")
    val year = words.getOrNull(2)
    monthNamed(words[0])?.let { mo -> return if (num.matches(words[1])) dated(year, mo, words[1].toInt(), now, latest) else null }
    if (num.matches(words[0])) monthNamed(words[1])?.let { mo -> return dated(year, mo, words[0].toInt(), now, latest) }
    return null
}

/** "2026-12-08" as "12/08/2026"; anything else (not a server date) as it is. */
fun showDate(iso: String): String {
    val t = iso.trim()
    val d = Regex("^(\\d{4})-(\\d{2})-(\\d{2})").find(t)?.let { m -> day(m.groupValues[1].toInt(), m.groupValues[2].toInt(), m.groupValues[3].toInt()) }
    return d?.let { showDate(it) } ?: t
}

fun showDate(d: LocalDate): String = "%02d/%02d/%04d".format(d.monthValue, d.dayOfMonth, d.year)

/** The dates a box takes, from [min] to [max] (either may be open); any date from 1900 to 2100 with neither. */
data class DateRange(val min: LocalDate? = null, val max: LocalDate? = null) {
    companion object {
        /** A box with no rule of its own. */
        fun any(): DateRange = DateRange()
        /** From [fromYear] to [toYear] (the old four-digit year rule: 2000 to five years ahead). */
        fun years(fromYear: Int, toYear: Int): DateRange = DateRange(LocalDate.of(fromYear, 1, 1), LocalDate.of(toYear, 12, 31))
        /** Today or earlier, in the site's time zone; [from] adds an earliest date. */
        fun notFuture(todayIso: String = today(), from: String? = null): DateRange =
            DateRange(from?.let { LocalDate.parse(it) }, LocalDate.parse(todayIso))
        /** Today or later, in the site's time zone. */
        fun notPast(todayIso: String = today()): DateRange = DateRange(min = LocalDate.parse(todayIso))
    }
}

/** The shared table's codes for a refused date or time. */
const val UNREADABLE = "unreadable"
const val NEEDS_AM_PM = "needs_ampm"
const val TOO_EARLY = "too_early"
const val TOO_LATE = "too_late"

/** A date as the shared table writes it: the ISO date, or [UNREADABLE], [TOO_EARLY] or [TOO_LATE]. */
fun typedDateCode(text: String, range: DateRange, todayIso: String): String {
    val d = parseTypedDate(text, todayIso, range.max)?.takeIf { it.year in YEARS_READ } ?: return UNREADABLE
    return when {
        range.min != null && d < range.min -> TOO_EARLY
        range.max != null && d > range.max -> TOO_LATE
        else -> d.toString()
    }
}

/** What a date box holds: [iso] when it is read and in range ("" when empty), else [error]. */
data class DateCheck(val iso: String?, val error: String?)

/**
 * The date box's rule for [text]. Empty is fine here (the form's own required rule says so).
 * [name]: the field's name for the error: "Assessment date: enter a date such as 12/08/2026.",
 * "Incident date: must be today or earlier.", "Due date: must be from 01/01/2000 to 12/31/2031."
 */
fun checkTypedDate(name: String, text: String, range: DateRange = DateRange.any(), todayIso: String = today()): DateCheck {
    if (text.isBlank()) return DateCheck("", null)
    val code = typedDateCode(text, range, todayIso)
    if (code == UNREADABLE) return DateCheck(null, "$name: enter a date such as ${showDate(todayIso)}.")
    if (code != TOO_EARLY && code != TOO_LATE) return DateCheck(code, null)
    val today = LocalDate.parse(todayIso)
    fun bound(d: LocalDate) = if (d == today) "today" else showDate(d)
    val (lo, hi) = range.min to range.max
    return DateCheck(null, "$name: " + when {
        lo != null && hi != null -> "must be from ${showDate(lo)} to ${showDate(hi)}."
        hi != null -> "must be ${bound(hi)} or earlier."
        else -> "must be ${bound(lo!!)} or later."
    })
}

/** What a time box holds: [hhmm] (24-hour "14:30") when read ("" when empty), else [error]. */
data class TimeCheck(val hhmm: String?, val error: String?)

/**
 * A time as typed, as 24-hour "14:30"; [NEEDS_AM_PM] for a 12-hour time without AM or PM (never
 * guessed); null when unreadable. Spaces and dots inside are ignored ("2 : 30 p.m." is 14:30).
 */
fun parseTypedTime(text: String): String? {
    val t = text.lowercase().replace(".", "").replace(Regex("\\s+"), "")
    when (t) {
        "noon" -> return "12:00"
        "midnight" -> return "00:00"
    }
    val m = Regex("^(\\d{1,2})(?::?(\\d{2}))?(am|pm|a|p)?$").matchEntire(t) ?: return null
    var h = m.groupValues[1].toInt()
    val min = m.groupValues[2].ifEmpty { "00" }.toInt()
    if (min > 59) return null
    val half = m.groupValues[3]
    if (half.isNotEmpty()) {
        if (h !in 1..12) return null
        if (half.startsWith("p") && h != 12) h += 12
        if (half.startsWith("a") && h == 12) h = 0
    } else {
        // 24-hour only when it cannot be a 12-hour time ("09:00" and "0930" can).
        if (h in 1..12) return NEEDS_AM_PM
        if (h > 23) return null
    }
    return "%02d:%02d".format(h, min)
}

/** A time as the shared table writes it: "HH:MM", [UNREADABLE] or [NEEDS_AM_PM]. */
fun typedTimeCode(text: String): String = parseTypedTime(text) ?: UNREADABLE

fun checkTypedTime(name: String, text: String): TimeCheck {
    if (text.isBlank()) return TimeCheck("", null)
    return when (val v = parseTypedTime(text)) {
        null -> TimeCheck(null, "$name: enter a time such as 2:30 PM.")
        NEEDS_AM_PM -> TimeCheck(null, "$name: add AM or PM, for example 2:30 PM.")
        else -> TimeCheck(v, null)
    }
}

/** 24-hour "14:30" (or "14:30:00") as "2:30 PM"; anything else as it is. */
fun showTime(hhmm: String): String {
    val m = Regex("^(\\d{1,2}):(\\d{2})(?::\\d{2})?$").matchEntire(hhmm.trim()) ?: return hhmm.trim()
    val h = m.groupValues[1].toInt(); val min = m.groupValues[2]
    if (h > 23 || min.toInt() > 59) return hhmm.trim()
    val h12 = if (h % 12 == 0) 12 else h % 12
    return "$h12:$min " + if (h < 12) "AM" else "PM"
}

/**
 * A date box's label, the hint inside it: "Assessment date (month/day/year)",
 * "Assessment date (required, month/day/year)", "Due date (month/day/year, leave empty for none)".
 */
fun dateLabel(name: String, required: Boolean = false, extra: String? = null): String =
    name + " (" + listOfNotNull(if (required) "required" else null, "month/day/year", extra?.takeIf { it.isNotBlank() }).joinToString(", ") + ")"

/** A time box's label: "Start time (for example 2:30 PM)", "Start time (required, for example 2:30 PM)". */
fun timeLabel(name: String, required: Boolean = false, extra: String? = null): String =
    name + " (" + listOfNotNull(if (required) "required" else null, "for example 2:30 PM", extra?.takeIf { it.isNotBlank() }).joinToString(", ") + ")"

/** The extra words of an optional date: "leave empty for none". */
const val EMPTY_FOR_NONE = "leave empty for none"

/** The field the booking form's dates are in, as its errors name it. */
const val PLAN_DATES_NAME = "Dates, one per line"

/**
 * One date per line, as typed ("12/8/2026", "12/8/2026 2:30 PM", "12/8 2030"), in the server's
 * form ("2026-12-08" or "2026-12-08 14:30"), or null with the refusal of the first line that
 * cannot be read, naming it. A year is read only when it is written with the date (12/8/2026,
 * 12 8 2026, Dec 8 2026) and is followed by the end of the line or a time; "12/8 2030" is
 * December 8 at 8:30 PM, and "12/8 1430" at 2:30 PM. Each date is from 1900 to 2100.
 */
fun typedDateLines(text: String, todayIso: String = today()): Pair<List<String>?, String?> {
    val out = mutableListOf<String>()
    for (raw in text.trim().lines().map { it.trim() }) {
        // A blank line stays, so the server's "Line 3 of the dates" is the line typed.
        if (raw.isEmpty()) { out += ""; continue }
        val parts = raw.split(Regex("\\s+"))
        var sent: String? = null
        var ampm = false
        for (n in parts.size downTo 1) {
            val datePart = parts.take(n).joinToString(" ")
            // A year after a space, behind a month and day written with / - . or a comma, is a time.
            if (n >= 2 && Regex("^\\d{1,2}[/.,\\-]\\d{1,2}$").matches(parts[n - 2]) && Regex("^\\d+$").matches(parts[n - 1])) continue
            val d = parseTypedDate(datePart, todayIso)?.takeIf { it.year in YEARS_READ } ?: continue
            val rest = parts.drop(n).joinToString(" ")
            if (rest.isEmpty()) { sent = d.toString(); break }
            when (val tm = parseTypedTime(rest)) {
                null -> continue
                NEEDS_AM_PM -> { ampm = true; break }
                else -> { sent = "$d $tm"; break }
            }
        }
        if (sent == null) return null to planDatesError(raw, ampm)
        out += sent
    }
    return out to null
}

/** The booking form's refusal of a line of its dates ([line] as typed). */
fun planDatesError(line: String, needsAmPm: Boolean = false): String =
    if (needsAmPm) "$PLAN_DATES_NAME: \"$line\": add AM or PM, for example 11/03/2026 2:30 PM."
    else "$PLAN_DATES_NAME: \"$line\" could not be read. Write each date as 11/03/2026, or with a time as 11/03/2026 2:30 PM."
