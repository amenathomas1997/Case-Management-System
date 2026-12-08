# Release 4.43.0 — December 8, 2026

Web 4.43.0 (version number and release notes only), iPhone app 4.43.0 (build 74), Mac app 4.43.0 (build 74), Android app 4.43.0 (version code 27). No database change: the database stays at 4.42.0.

**Not deployed with deploy.sh.** It is published as the GitHub release v4.43.0, and an administrator installs it with Administration, Software update. The phone apps and the Mac app are built from this tag.

**Why.** On 2026-12-08 the owner reported that the date pickers and time pickers did not work well with VoiceOver. They chose typed text boxes in place of the pickers, in the iPhone, Mac and Android apps. The website is unchanged.

**What changed in the apps**
- Every date and time picker is now a plain text box, which works the same with VoiceOver and TalkBack: the calendar and wheel pickers, the Android date and time dialogs, and the "set a date" toggles.
  - Each box's name gives its format: "Session date (required, month/day/year)", "Return date (month/day/year, leave empty for none)" or "Start time (for example 2:30 PM)". Hints stay inside the name, so there is no extra stop.
  - A date with a time is two boxes. An optional date is one box that can be left empty.
  - After leaving a box, the date is rewritten as 12/08/2026 and the time as 2:30 PM.
- **What a date box reads**
  - Slashes, dashes, dots, commas or spaces; 12/8/2026, 12/8/26, 12/8 (this year), 2026-12-08, Dec 8 2026, December 8, 2026.
  - today, yesterday and tomorrow, counted in the site's time zone (as the apps already use for the site's day), not the device's.
  - A two-digit year means 20yy, unless that date is after the box's latest allowed date; then it means 19yy (for a date of birth, 1/2/85 is 1985).
  - Years outside 1900 to 2100 are not read.
- **What a time box reads**
  - 2:30 PM, 2:30pm, 230p, 2 p.m., noon and midnight.
  - 24-hour times only where they can't be mistaken: hours 0 and 13 to 23 (14:30, 0015).
  - A time that could be morning or afternoon (9:00, 12, 0930) is never guessed. The box asks for AM or PM.
  - A time that doesn't exist on the day the clocks go forward is refused.
- **Errors**
  - Each error is tied to its box and said once, and one summary at the top takes focus. Examples: "Session date: enter a date such as 12/08/2026.", "must be today or earlier", "must be from 01/01/2026 to 12/31/2026", "add AM or PM, for example 2:30 PM."
  - A form will not save while any of its date or time boxes can't be read, even a box scrolled out of view. On iOS and the Mac this is the `TypedEntries` list kept for each form. On Android it is `TypedEntries` with `LocalTypedEntries` and `TypedScope`, and `PrimaryButton` and `FormDialog` refuse to save.
- The booking form's "Dates, one per line" takes typed dates, each with an optional time. "12/8 2030" is December 8 at 8:30 PM: a year is read only when it is written the same way as the month and day. A line that can't be read is named in the error.
- **Field names are the same on both platforms:** "Session date" and "Session time"; "First choice date" and "First choice time" (and Second, Third); "Booking date" and "Booking time".

**Code**
- iOS and Mac:
  - `ios/Sources/TypedDates.swift` is new: `TypedDateRules`, `TypedDateField`, `TypedTimeField`, `TypedDateTimeFields`, `TypedEntries` and `Binding.typedDay`.
  - About 25 views now use it. `OptionalDayField` is removed.
- Android:
  - `ui/TypedDates.kt` is new: the parsing rules, labels, and `typedDateLines`.
  - `ui/TypedFields.kt` is new: `DateField`, `TimeField`, `TypedEntries` and `TypedScope`.
  - `Common.kt` `Field` gains `spoken` and `imeAction`.
  - Dialogs still go through `LockAware.kt`.
- **One case table for both platforms:** `tests/typed_dates_cases.json` has 113 cases.
  - The Swift test (`tests/ios_api_regression.py`) compiles the real `TypedDates.swift` and runs every case.
  - The Android unit test (`TypedDatesTest.kt`, `everySharedCasePasses`) reads the same file.

**Review.** A review of each platform, then fixes, then a check that both platforms read every date and time the same way. What was caught and fixed:
- **iOS:** a box scrolled out of view in a long form stopped blocking Save. Its entry now lasts as long as the box does.
- **iOS:** changing the date rewrote a time box that held unreadable text. It now rewrites only a time it can read.
- **Both:** some required boxes were not marked required. Bounds of "today" used the device's day, not the site's.
- **Android:** amendment rows blocked each other's saving. Each section now has its own scope.
- **Android:** "12/8 2030" was read as the year 2030. The iOS one-per-line rule matched.
- Notes dropped from four labels (Last date, Date signed, Expected return date, Return date) were put back inside them. Old "choose a valid date" wording is gone. Utilization checks its boxes before Refresh and moves focus to the error.

**Tests.** Full run (scratchpad fullrun.sh): PHP suites, `tests/ios_api_regression.py`, the iPhone and Mac builds, Android unit tests and lint, the app kit build, and brand_guard.

**Not tested on devices.** The boxes have not been tried with VoiceOver on a real iPhone or Mac, or with TalkBack on a real Android phone. The owner should try a session date and time, an optional return date, and the booking dates on each.

**Rollback.** The website change is only the version number and release notes, so it can stay. To go back, reinstall the 4.42.0 apps from the v4.42.0 tag. No database change.

**Published (not deployed), 2026-12-08:** GitHub release v4.43.0 (https://github.com/amenathomas1997/Case-Management-System/releases/tag/v4.43.0) with cms-update-4.43.0.zip, its signature (verified) and cms_dist-4.43.0.tar.gz. CI passed (the iOS job was rerun after it was cancelled for lack of a runner). The packages hold no private files and no brand text. Rehearsed over 4.42.0: 3 files replaced, the database stays at 4.42.0, and the sign-in page loads. The owner installs it with Software update.
