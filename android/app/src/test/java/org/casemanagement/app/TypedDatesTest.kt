package org.casemanagement.app

import org.casemanagement.app.ui.*
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.io.File
import java.time.LocalDate

/**
 * 4.43.0: the typed date and time boxes. The parse tables are the plan's, the same as the iPhone
 * and Mac apps' checks. Today is fixed (12/08/2026), so nothing here reads the phone's clock.
 */
class TypedDatesTest {

    private val today = "2026-12-08"
    private fun d(text: String) = parseTypedDate(text, today)?.toString()

    /* ---------------- Dates ---------------- */

    @Test fun acceptedDates() {
        val table = listOf(
            "12/8/2026" to "2026-12-08", "12/08/2026" to "2026-12-08", "12-8-2026" to "2026-12-08", "12.8.2026" to "2026-12-08",
            "12 8 2026" to "2026-12-08", " 12/08/2026 " to "2026-12-08",
            // Two-digit years are 20xx.
            "12/8/26" to "2026-12-08", "1/2/99" to "2099-01-02", "3-14-07" to "2007-03-14",
            // Month and day only: this year in the site's time zone.
            "12/8" to "2026-12-08", "3/14" to "2026-03-14", "3-14" to "2026-03-14",
            // ISO.
            "2026-12-08" to "2026-12-08", "2026-1-5" to "2026-01-05",
            // Month names, short or long, either order.
            "Dec 8 2026" to "2026-12-08", "December 8, 2026" to "2026-12-08", "8 Dec 2026" to "2026-12-08", "Dec 8" to "2026-12-08",
            "dec 8, 26" to "2026-12-08", "DECEMBER 8 2026" to "2026-12-08", "Sept 3 2026" to "2026-09-03", "Dec. 8 2026" to "2026-12-08",
            "8 March" to "2026-03-08",
            // Words, in the site's time zone; any case.
            "today" to "2026-12-08", "Yesterday" to "2026-12-07", "TOMORROW" to "2026-12-09",
            // A real leap day.
            "2/29/2028" to "2028-02-29",
        )
        table.forEach { (typed, iso) -> assertEquals("typed \"$typed\"", iso, d(typed)) }
        assertEquals("2027-01-01", parseTypedDate("tomorrow", "2026-12-31").toString())
    }

    @Test fun refusedDates() {
        listOf("2/30/2026", "13/1/2026", "0/5/2026", "12/32/2026", "2/29/2027", "2026-02-30", "12/8/202", "12/8/20266",
            "12//8", "8/12/2026x", "hello", "", "  ", "Smarch 8 2026", "De 8 2026", "12/8/2026 3pm", "Dec", "Dec 2026 8 9", "8th Dec")
            .forEach { assertNull("typed \"$it\"", d(it)) }
    }

    @Test fun rangesAndErrorsNameTheField() {
        assertEquals(DateCheck("2026-12-08", null), checkTypedDate("Assessment date", "12/8/2026", todayIso = today))
        assertEquals(DateCheck("", null), checkTypedDate("Due date", "  ", todayIso = today))
        assertEquals("Assessment date: enter a date such as 12/08/2026.", checkTypedDate("Assessment date", "2/30/2026", todayIso = today).error)
        assertEquals("Incident date: must be today or earlier.", checkTypedDate("Incident date", "12/9/2026", DateRange.notFuture(today), today).error)
        assertNull(checkTypedDate("Incident date", "today", DateRange.notFuture(today), today).error)
        assertEquals("Return due: must be today or later.", checkTypedDate("Return due", "yesterday", DateRange.notPast(today), today).error)
        // One bound that is not today: the date; two bounds: from and to.
        assertEquals("Due date: must be 01/31/2027 or earlier.", checkTypedDate("Due date", "2/1/2027", DateRange(max = LocalDate.of(2027, 1, 31)), today).error)
        assertEquals("Due date: must be 01/31/2027 or later.", checkTypedDate("Due date", "1/30/2027", DateRange(min = LocalDate.of(2027, 1, 31)), today).error)
        val years = DateRange.years(2000, 2031)
        assertEquals("Due date: must be from 01/01/2000 to 12/31/2031.", checkTypedDate("Due date", "12/31/1999", years, today).error)
        assertEquals("Due date: must be from 01/01/2000 to 12/31/2031.", checkTypedDate("Due date", "1/1/2032", years, today).error)
        // A year outside 1900 to 2100 is not a date at all, whatever the box takes.
        assertEquals("Due date: enter a date such as 12/08/2026.", checkTypedDate("Due date", "1/1/1800", todayIso = today).error)
        assertEquals("Due date: enter a date such as 12/08/2026.", checkTypedDate("Due date", "1/1/2101", years, today).error)
        assertEquals("2031-12-31", checkTypedDate("Due date", "12/31/2031", years, today).iso)
        // A refused date hands the form nothing.
        assertNull(checkTypedDate("Due date", "1/1/2032", years, today).iso)
    }

    @Test fun twoDigitYearsFallBackToThe1900sOnlyAfterTheLatestAllowedDate() {
        val birth = DateRange.notFuture(today)
        // Date of birth (today or earlier): 85 is 1985; 26 stays 2026 while that is not after today.
        assertEquals("1985-01-05", checkTypedDate("Date of birth", "1/5/85", birth, today).iso)
        assertEquals("2026-01-05", checkTypedDate("Date of birth", "1/5/26", birth, today).iso)
        assertEquals("2026-12-08", checkTypedDate("Date of birth", "12/8/26", birth, today).iso)
        assertEquals("1926-12-09", checkTypedDate("Date of birth", "12/9/26", birth, today).iso)
        assertEquals("1985-01-05", checkTypedDate("Date of birth", "Jan 5 85", birth, today).iso)
        assertEquals("1985-01-05", checkTypedDate("Date of birth", "5 January 85", birth, today).iso)
        // Four digits are never moved.
        assertEquals("Date of birth: must be today or earlier.", checkTypedDate("Date of birth", "1/5/2085", birth, today).error)
        // No latest bound: always 20yy.
        assertEquals("2085-01-05", parseTypedDate("1/5/85", today)?.toString())
        assertEquals("2085-01-05", checkTypedDate("Due date", "1/5/85", DateRange(), today).iso)
        assertEquals("2085-01-05", checkTypedDate("Due date", "1/5/85", todayIso = today).iso)
        // The 1900s date still has to be in range: a box from 2000 to today refuses 1985.
        assertEquals("Assessment date: must be from 01/01/2000 to 12/08/2026.", checkTypedDate("Assessment date", "1/5/85", DateRange.notFuture(today, "2000-01-01"), today).error)
    }

    @Test fun datesAreShownAsMonthDayYear() {
        assertEquals("12/08/2026", showDate("2026-12-08"))
        assertEquals("01/05/2026", showDate("2026-01-05 09:30:00"))
        assertEquals("", showDate(""))
        // Something that is not a server date is left as it is (the box then reports it).
        assertEquals("next week", showDate("next week"))
    }

    /* ---------------- Times ---------------- */

    @Test fun acceptedTimes() {
        val table = listOf(
            "2:30 PM" to "14:30", "2:30pm" to "14:30", "2:30 p" to "14:30", "230p" to "14:30", "2 pm" to "14:00", "2pm" to "14:00",
            "2:30 P.M." to "14:30", "9:05 a.m." to "09:05", "12:15 am" to "00:15", "12 pm" to "12:00", "12:00 AM" to "00:00",
            "noon" to "12:00", "Midnight" to "00:00",
            // 24-hour: 13 to 23, or 0.
            "14:30" to "14:30", "1430" to "14:30", "00:15" to "00:15", "13" to "13:00", "0" to "00:00", "23:59" to "23:59", "0015" to "00:15",
        )
        table.forEach { (typed, hhmm) -> assertEquals("typed \"$typed\"", hhmm, parseTypedTime(typed)) }
    }

    @Test fun twelveHourTimesWithoutAmOrPmAreNeverGuessed() {
        listOf("2:30", "9", "12:30", "230", "09:00", "12").forEach { assertEquals("typed \"$it\"", NEEDS_AM_PM, parseTypedTime(it)) }
        assertEquals("Start time: add AM or PM, for example 2:30 PM.", checkTypedTime("Start time", "2:30").error)
        assertNull(checkTypedTime("Start time", "2:30").hhmm)
    }

    @Test fun refusedTimes() {
        listOf("25:00", "24:00", "2:61 pm", "13 pm", "0 am", "abc", "2:3", "2:30 xm", "14:300").forEach { assertNull("typed \"$it\"", parseTypedTime(it)) }
        assertEquals("Start time: enter a time such as 2:30 PM.", checkTypedTime("Start time", "25:00").error)
        assertEquals(TimeCheck("", null), checkTypedTime("Time", ""))
    }

    @Test fun timesAreShownWithAmOrPm() {
        assertEquals("2:30 PM", showTime("14:30")); assertEquals("12:15 AM", showTime("00:15")); assertEquals("12:00 PM", showTime("12:00"))
        assertEquals("9:05 AM", showTime("09:05:00")); assertEquals("", showTime(""))
        // What is shown reads back as the same time.
        listOf("00:00", "09:05", "12:00", "14:30", "23:59").forEach { assertEquals(it, parseTypedTime(showTime(it))) }
    }

    /* ---------------- Labels: the hint is inside the label ---------------- */

    @Test fun labelsCarryTheFormat() {
        assertEquals("Assessment date (month/day/year)", dateLabel("Assessment date"))
        assertEquals("Assessment date (required, month/day/year)", dateLabel("Assessment date", required = true))
        assertEquals("Due date (month/day/year, leave empty for none)", dateLabel("Due date", extra = EMPTY_FOR_NONE))
        assertEquals("Start time (for example 2:30 PM)", timeLabel("Start time"))
        assertEquals("Start time (required, for example 2:30 PM)", timeLabel("Start time", required = true))
    }

    /* ---------------- One date per line (booking several sessions) ---------------- */

    @Test fun datesOnePerLineAreSentAsTheServerReadsThem() {
        assertEquals(listOf("2026-11-03", "", "2026-11-04 14:30", "2026-12-09 09:00") to null,
            typedDateLines("11/3/2026\n\n11/4/2026 2:30 PM\ntomorrow 9am", today))
        assertEquals(null to planDatesError("soon"), typedDateLines("11/3/2026\nsoon", today))
        assertTrue(planDatesError("soon").startsWith("Dates, one per line: \"soon\" could not be read."))
        // A year is read only when written with the date and followed by the end of the line or a time.
        assertEquals(listOf("2026-12-08 20:30") to null, typedDateLines("12/8 2030", today))
        assertEquals(listOf("2026-12-08 14:30") to null, typedDateLines("12/8 1430", today))
        assertEquals(listOf("2030-12-08") to null, typedDateLines("12/8/2030", today))
        assertEquals(listOf("2026-12-08", "2026-12-08 14:00", "2026-12-08 14:00", "2026-12-08") to null,
            typedDateLines("12 8 2026\n12 8 2026 2pm\nDec 8 2026 2 pm\n12/8, 2026", today))
        // A 12-hour time without AM or PM is refused, naming the line.
        assertEquals(null to "Dates, one per line: \"12/8/2026 9\": add AM or PM, for example 11/03/2026 2:30 PM.", typedDateLines("12/8/2026 9", today))
        assertEquals(null to planDatesError("11/3/2026 2:30", true), typedDateLines("11/3/2026 2:30", today))
        // Each line from 1900 to 2100.
        assertEquals(null to planDatesError("1/1/1850"), typedDateLines("1/1/1850", today))
        assertEquals(null to planDatesError("1/1/2101 2pm"), typedDateLines("12/8/2026\n1/1/2101 2pm", today))
    }

    /* ---------------- The shared table (tests/typed_dates_cases.json), as the iPhone and Mac apps ---------------- */

    @Test fun everySharedCasePasses() {
        val table = org.json.JSONObject(File("../../tests/typed_dates_cases.json").readText()).getJSONArray("cases")
        assertTrue(table.length() >= 100)
        val failed = (0 until table.length()).map { table.getJSONObject(it) }.mapNotNull { c ->
            val input = c.getString("input")
            val got = if (c.getString("kind") == "time") typedTimeCode(input) else typedDateCode(input,
                DateRange(c.optString("earliest").takeIf { it.isNotEmpty() }?.let { LocalDate.parse(it) },
                    c.optString("latest").takeIf { it.isNotEmpty() }?.let { LocalDate.parse(it) }), c.getString("today"))
            if (got == c.getString("expect")) null else "\"$input\" (${c.getString("kind")}, today ${c.getString("today")}): expected ${c.getString("expect")}, got $got"
        }
        assertTrue(failed.joinToString("\n"), failed.isEmpty())
    }

    @Test fun anOfferedTimeIsADateAndATime() {
        assertEquals("2026-11-20" to "14:30", offerParts("2026-11-20 14:30"))
        assertEquals("" to "14:30", offerParts(offerJoin("", "14:30")))
        assertEquals("2026-11-20" to "", offerParts(offerJoin("2026-11-20", "")))
        assertEquals("", offerJoin("", ""))
        assertEquals("2026-11-20 14:30", offerTimeText(offerJoin("2026-11-20", "14:30")))
        // Half of it is not a time to offer.
        assertNull(offerTimeText(offerJoin("2026-11-20", ""))); assertNull(offerTimeText(offerJoin("", "14:30")))
    }

    /* ---------------- Saving safety ---------------- */

    @Test fun eachAmendmentRowIsBlockedOnlyByItsOwnBox() {
        // The request section and each awaiting reply have their own boxes (TypedScope).
        val request = TypedEntries(); val reply1 = TypedEntries(); val reply2 = TypedEntries()
        reply1.report(reply1.newKey(), dateBoxProblem("Date of the reply", "12/40/2026", "2026-12-08", DateRange.notFuture(today), today))
        assertEquals("Date of the reply: enter a date such as 12/08/2026.", reply1.blocking())
        assertNull(reply2.blocking()); assertNull(request.blocking())
        request.report(request.newKey(), dateBoxProblem("Date sent", "12/9/2026", "2026-12-08", DateRange.notFuture(today), today))
        assertEquals("Date sent: must be today or earlier.", request.blocking())
        assertNull(reply2.blocking())
        val s = source("V437Screens.kt")
        assertTrue(s.contains("TypedScope { RecordAmendmentSection("))
        assertTrue(s.contains("androidx.compose.runtime.key(h.id) { TypedScope { AmendmentReplyForm("))
        // The AI assessment date blocks only its own Save, not Ask the AI.
        val ai = source("AiScreens.kt")
        assertTrue(ai.indexOf("TypedScope {") in 0 until ai.indexOf("DateField(\"Assessment date\""))
        assertTrue(ai.indexOf("PrimaryButton(\"Ask the AI\"") < ai.indexOf("TypedScope {"))
    }

    @Test fun unreadableDateBlocksSaving() {
        val form = TypedEntries()
        val box = form.newKey()
        assertNull(form.blocking())
        form.report(box, dateBoxProblem("Assessment date", "2/30/2026", "", todayIso = today))
        assertEquals("Assessment date: enter a date such as 12/08/2026.", form.blocking())
        // With what the form still needs: one summary, the box first.
        assertEquals("2 things to fix: Assessment date: enter a date such as 12/08/2026. Still needed: Client.", form.blocking("Still needed: Client."))
        // Partial text blocks too, and fixing it lets the form save.
        form.report(box, dateBoxProblem("Assessment date", "12/", "", todayIso = today))
        assertTrue(form.blocking() != null)
        form.report(box, dateBoxProblem("Assessment date", "12/8/2026", "2026-12-08", todayIso = today))
        assertNull(form.blocking())
    }

    @Test fun unreadableTimeBlocksSaving() {
        val form = TypedEntries()
        val box = form.newKey()
        form.report(box, timeBoxProblem("Start time", "2:30", "10:00"))
        assertEquals("Start time: add AM or PM, for example 2:30 PM.", form.blocking())
        form.report(box, timeBoxProblem("Start time", "2:30 PM", "14:30"))
        assertNull(form.blocking())
    }

    @Test fun unreadableDateOrTimeOfOneMomentBlocksSaving() {
        // An offered time (or a moved session): a date box and a time box on one form.
        val form = TypedEntries()
        val date = form.newKey(); val time = form.newKey()
        form.report(date, dateBoxProblem("First offer date", "11/31/2026", "", todayIso = today))
        form.report(time, timeBoxProblem("First offer time", "9", ""))
        assertEquals("2 things to fix: First offer date: enter a date such as 12/08/2026. First offer time: add AM or PM, for example 2:30 PM.", form.blocking())
        form.report(date, null)
        assertEquals("First offer time: add AM or PM, for example 2:30 PM.", form.blocking())
        form.report(time, null)
        assertNull(form.blocking())
    }

    @Test fun aLoadedValueIsLeftToTheFormsOwnRule() {
        // A return date already saved in the past is shown as it is and does not stop Save;
        // the same date typed anew is out of range.
        val laterOnly = DateRange.notPast(today)
        assertNull(dateBoxProblem("Expected return date", "01/05/2026", "2026-01-05", laterOnly, today))
        assertEquals("Expected return date: must be today or later.", dateBoxProblem("Expected return date", "1/4/2026", "2026-01-05", laterOnly, today))
        assertNull(timeBoxProblem("Start time", "10:00 AM", "10:00"))
    }

    /* ---------------- Structure ---------------- */

    private val ui = File("src/main/java/org/casemanagement/app/ui")
    private fun source(name: String) = File(ui, name).readText()
    private fun allMain() = File("src/main/java").walkTopDown().filter { it.isFile && it.name.endsWith(".kt") }

    @Test fun noFieldAsksForYearMonthDay() {
        allMain().forEach { f ->
            val text = f.readText()
            assertFalse("${f.name} asks for (YYYY-MM-DD)", text.contains("(YYYY-MM-DD)"))
            text.lines().filter { it.contains("hint = ") }.forEach { line ->
                assertFalse("${f.name}: $line", line.contains("year-month-day") || line.contains("hour:minute") || line.contains("such as 2:30 PM"))
            }
        }
    }

    @Test fun everySaveConsultsTheBoxes() {
        // The shared Save button and form dialog refuse while a box holds text it could not read.
        assertTrue(source("Common.kt").contains("val blocked = entries.blocking(missing)"))
        assertTrue(source("ProgramsScreens.kt").contains("val blocked = entries.blocking(missing)"))
        // Every app dialog has its own boxes, so a dialog never blocks the screen behind it.
        assertTrue(source("LockAware.kt").contains("LocalTypedEntries provides entries"))
        // Each app dialog holding a date or time box asks the boxes in its own Save (confirm) button.
        var dialogsWithBoxes = 0
        ui.listFiles()!!.filter { it.name.endsWith(".kt") && it.name != "LockAware.kt" }.forEach { f ->
            val text = f.readText()
            Regex("(?<![.\\w])AlertDialog\\(").findAll(text).forEach { m ->
                // The whole call, to its closing parenthesis.
                var depth = 0; var end = m.range.last
                while (end < text.length) { when (text[end]) { '(' -> depth++; ')' -> depth-- }; if (depth == 0) break; end++ }
                val dialog = text.substring(m.range.first, minOf(end + 1, text.length))
                if (listOf("DateField(", "TimeField(", "OfferBoxes(").any { dialog.contains(it) }) {
                    dialogsWithBoxes++
                    val save = dialog.substringAfter("confirmButton", "")
                    assertTrue("${f.name}: the dialog at offset ${m.range.first} saves without asking its boxes",
                        save.contains("dates.summary()") || save.contains("dates.blocking("))
                }
            }
        }
        assertEquals(7, dialogsWithBoxes)
        // Utilization's Run report (a button of its own) asks too.
        assertTrue(source("MoreTools.kt").contains("runError = dates.summary()"))
        // The date and time of a moved session (one form with both).
        assertTrue(source("NewSessionScreen.kt").contains("send(warnings.isNotEmpty(), dates.summary())"))
        // The box reports to the form it is in.
        assertTrue(source("TypedFields.kt").contains("SideEffect { entries.report(key, problem) }"))
    }

    @Test fun boxesSpeakTheirFormatAndUseAPlainKeyboard() {
        val s = source("TypedFields.kt")
        assertTrue(s.contains("dateLabel(name, required, extra)")); assertTrue(s.contains("timeLabel(name, required, extra)"))
        assertTrue(s.contains("keyboard = KeyboardType.Text, autoCorrect = false, spoken = spoken, imeAction = androidx.compose.ui.text.input.ImeAction.Done"))
        // The error is said once, when the box is left with it.
        assertTrue(s.contains("view.announceForAccessibility(e)"))
    }
}
